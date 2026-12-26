<?php

namespace Tests\Feature;

use App\Exceptions\CategoryEntryIntegrityException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Exceptions\ScheduleGenerationException;
use App\Exceptions\ScheduleMutationConflictException;
use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\Championship;
use App\Models\GameMatch;
use App\Models\Player;
use App\Models\Round;
use App\Services\GenerateCupService;
use App\Services\GenerateLeagueScheduleService;
use App\Services\MatchRescheduleRequestService;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use App\Services\OfficializeLeagueResultService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\AncestorConcurrencyPdo;
use Tests\Support\AncestorRaceTestCase;

/** D07 real races: distinct PHP/PDO processes, InnoDB waits, outcomes and final state. */
class LeagueProtectedMutationConcurrencyTest extends AncestorRaceTestCase
{
    public function test_two_league_generations_of_one_championship_serialize_full_replacements(): void
    {
        $f = $this->leagueFixture();
        $championship = $f['category']->championship_id;
        $d07 = ['operation' => 'league', 'category' => $f['category']->id];
        [$first, $second, $before, $after] = $this->race($d07, $d07, 'categories', 'championships', $championship);
        foreach ([$first, $second] as $result) {
            $this->assertSame('ok', $result['status'], json_encode($result['chain'] ?? []));
            $this->assertSame([1, 1, 0], [$result['begins'], $result['commits'], $result['rollbacks']]);
            $this->assertSame([6, 3], $this->deletes($result));
            $this->assertCount(6, $this->inserts($result, 'game_matches'));
        }
        $firstCommit = end($first['snapshots']);
        foreach (['rounds', 'game_matches'] as $table) {
            $old = array_column($before[$table], 'id');
            $firstNew = array_column($firstCommit[$table], 'id');
            $this->assertSame([], array_intersect($old, $firstNew));
            $this->assertSame([], array_intersect($firstNew, array_column($after[$table], 'id')), 'The second D07 replaced the first commit');
        }
        $this->assertCount(6, $after['game_matches']);
        $this->assertSame($before['category_entries'], $after['category_entries']);
        $this->assertSame(end($second['snapshots']), $after);
    }

    public static function withdrawalOrders(): array
    {
        return [
            'withdraw-D07-initial' => [true, false],
            'D07-withdraw-initial' => [false, false],
            'withdraw-D07-regenerate' => [true, true],
            'D07-withdraw-regenerate' => [false, true],
        ];
    }

    #[DataProvider('withdrawalOrders')]
    public function test_league_and_withdrawal_confirmation_follow_the_locked_state(bool $withdrawalFirst, bool $calendar): void
    {
        $f = $calendar ? $this->leagueFixture() : $this->writerFixture(withMatch: false);
        $payload = $this->withdrawalPayload($f);
        $withdraw = ['operation' => 'withdraw', 'withdrawal' => $payload];
        $d07 = ['operation' => 'league', 'category' => $f['category']->id];
        [$first, $second, $before, $after] = $this->race($withdrawalFirst ? $withdraw : $d07,
            $withdrawalFirst ? $d07 : $withdraw, 'categories', 'categories', $f['category']->id);
        [$confirmed, $generated] = $withdrawalFirst ? [$first, $second] : [$second, $first];
        if ($withdrawalFirst) {
            $this->assertSame('ok', $confirmed['status'], json_encode($confirmed['chain'] ?? []));
            $this->assertCount(1, $after['category_entry_withdrawals']);
            $this->assertDatabaseHas('category_entries', ['id' => $payload['entryId'], 'status' => 'withdrawn']);
            if ($calendar) {
                // Causal evidence on fixtures keeps its existing sports message.
                $this->assertSame(InvalidArgumentException::class, $generated['class']);
                $this->assertSame('La evidencia de retirada del partido debe conservarse sin cambios.', $generated['chain'][0]['message']);
                $this->assertSame([0, 1], [$generated['commits'], $generated['rollbacks']]);
                $this->assertNoDml($generated);
                $this->assertSame(end($confirmed['snapshots']), $after);
            } else {
                $this->assertSame('ok', $generated['status'], json_encode($generated['chain'] ?? []));
                $this->assertCount(3, $after['game_matches']);
                $this->assertSame([], array_filter($after['game_matches'], fn ($m) => in_array($payload['entryId'], [$m['home_entry_id'], $m['away_entry_id']], true)));
                $this->assertSame(end($generated['snapshots']), $after);
            }
        } else {
            $this->assertSame('ok', $generated['status'], json_encode($generated['chain'] ?? []));
            $this->assertSame(CategoryEntryIntegrityException::class, $confirmed['class']);
            $this->assertStringContainsString('previsualización ha caducado', $confirmed['chain'][0]['message']);
            $this->assertSame([], $after['category_entry_withdrawals']);
            $this->assertCount(6, $after['game_matches']);
            $this->assertSame(end($generated['snapshots']), $after);
        }
    }

    public static function matchWriters(): array
    {
        $cases = [];
        foreach (['report', 'admin', 'reset', 'validate', 'conflict', 'request', 'confirm'] as $writer) {
            foreach ([true, false] as $writerFirst) {
                $cases[$writerFirst ? "$writer-D07" : "D07-$writer"] = [$writer, $writerFirst];
            }
        }

        return $cases;
    }

    #[DataProvider('matchWriters')]
    public function test_real_match_writers_and_league_replacement_serialize_without_lost_history(string $writerOperation, bool $writerFirst): void
    {
        $f = $this->leagueFixture();
        $match = GameMatch::orderBy('id')->firstOrFail();
        $home = $match->homeEntry->player->user;
        $away = $match->awayEntry->player->user;
        if ($writerOperation === 'reset') {
            app(MatchResultService::class)->updateFromAdmin($match, $f['category']->id, CarbonImmutable::parse($match->scheduled_date),
                $match->venue_id, 'validated', 10, 0, $f['admin'], AdministrativeMatchPrecondition::for($match));
        } elseif ($writerOperation === 'validate') {
            $match->update(['status' => 'submitted', 'home_score' => 10, 'away_score' => 0, 'submitted_by' => $home->id]);
        } elseif ($writerOperation === 'conflict') {
            app(MatchResultReportService::class)->submitReport($match, $home, 10, 0, confirmed: true);
            app(MatchResultReportService::class)->disputeResult($match->fresh(), $away, 0, 10);
        } elseif ($writerOperation === 'confirm') {
            app(MatchRescheduleRequestService::class)->submitRequest($match, $home, '2027-07-03', '18:00', $f['venue']->id);
        }
        $match->refresh();
        $writer = ['operation' => $writerOperation, 'match' => $match->id, 'category' => $f['category']->id,
            'user' => match ($writerOperation) {
                'report', 'request' => $home->id, 'confirm' => $away->id, default => $f['admin']->id,
            }, 'venue' => $f['venue']->id, 'write_precondition' => AdministrativeMatchPrecondition::for($match)];
        $d07 = ['operation' => 'league', 'category' => $f['category']->id];
        [$first, $second, $before, $after] = $this->race($writerFirst ? $writer : $d07,
            $writerFirst ? $d07 : $writer, 'categories', 'categories', $f['category']->id);
        [$written, $generated] = $writerFirst ? [$first, $second] : [$second, $first];
        $initialHistory = in_array($writerOperation, ['reset', 'validate', 'conflict', 'confirm'], true);
        if ($writerFirst || $initialHistory) {
            $this->assertSame('ok', $written['status'], json_encode($written['chain'] ?? []));
            $this->assertSame($writerOperation === 'reset' && $writerFirst
                ? ScheduleMutationConflictException::class : ScheduleGenerationException::class, $generated['class'], json_encode($generated['chain']));
            $this->assertSame([1, 0, 1], [$generated['begins'], $generated['commits'], $generated['rollbacks']]);
            $this->assertNoDml($generated);
            $this->assertSame(end($written['snapshots']), $after);
        } else {
            $this->assertSame('ok', $generated['status'], json_encode($generated['chain'] ?? []));
            $this->assertWriterLostReplacedRound($written, $match, $f['category']->id, $after);
            $this->assertSame($before['game_match_result_revisions'], $after['game_match_result_revisions']);
            $this->assertSame([], $after['match_result_reports']);
            $this->assertSame(end($generated['snapshots']), $after);
        }
    }

    public static function officialWriters(): array
    {
        $cases = [];
        foreach (['officialize', 'reopen-league'] as $writer) {
            foreach ([true, false] as $writerFirst) {
                $cases[$writerFirst ? "$writer-D07" : "D07-$writer"] = [$writer, $writerFirst];
            }
        }

        return $cases;
    }

    #[DataProvider('officialWriters')]
    public function test_officialization_and_reopening_keep_league_sources(string $writerOperation, bool $writerFirst): void
    {
        $f = $this->createReadySinglesLeague(4, instrumented: true);
        $category = $f['category'];
        $category->update(['age_group' => 'open', 'gender' => 'female', 'level' => 2]);
        $category->championship->update(['start_date' => '2027-07-02', 'end_date' => '2027-09-10']);
        $admin = $this->createActiveAdmin();
        if ($writerOperation === 'reopen-league') {
            app(OfficializeLeagueResultService::class)->officialize($category->id, $admin);
        }
        $writer = ['operation' => $writerOperation, 'category' => $category->id, 'user' => $admin->id];
        $d07 = ['operation' => 'league', 'category' => $category->id];
        [$first, $second, $before, $after] = $this->race($writerFirst ? $writer : $d07,
            $writerFirst ? $d07 : $writer, 'categories', 'categories', $category->id);
        [$written, $generated] = $writerFirst ? [$first, $second] : [$second, $first];
        $this->assertSame('ok', $written['status'], json_encode($written['chain'] ?? []));
        $blockedByCurrent = $writerOperation === 'officialize' ? $writerFirst : ! $writerFirst;
        $this->assertSame($blockedByCurrent ? OfficialResultMutationBlockedException::class : ScheduleGenerationException::class, $generated['class']);
        $this->assertSame([0, 1], [$generated['commits'], $generated['rollbacks']]);
        $this->assertNoDml($generated);
        $this->assertSame($before['game_matches'], $after['game_matches']);
        $this->assertSame($before['rounds'], $after['rounds']);
        $this->assertNotSame([], $after['category_official_result_match_snapshots']);
        $this->assertSame(end($written['snapshots']), $after);
    }

    public static function participantWriters(): array
    {
        $cases = [];
        foreach (['ensure', 'register', 'team'] as $writer) {
            foreach ([true, false] as $writerFirst) {
                $cases[$writerFirst ? "$writer-D07" : "D07-$writer"] = [$writer, $writerFirst];
            }
        }

        return $cases;
    }

    #[DataProvider('participantWriters')]
    public function test_league_and_participant_additions_keep_both_serialized_successes(string $operation, bool $writerFirst): void
    {
        $f = $this->leagueFixture($operation === 'team' ? 'doubles' : 'singles');
        $writer = ['operation' => $operation, 'category' => $f['category']->id];
        if ($operation === 'register') {
            $player = Player::factory()->create();
            $this->withApprovedChampionshipRequest($f['category'], $player);
            $writer['player'] = $player->id;
        } else {
            $writer['player'] = $this->registeredPlayer($f['category'])->id;
            if ($operation === 'team') {
                $writer['partner'] = $this->registeredPlayer($f['category'])->id;
            }
        }
        $d07 = ['operation' => 'league', 'category' => $f['category']->id];
        [$first, $second, $before, $after] = $this->race($writerFirst ? $writer : $d07,
            $writerFirst ? $d07 : $writer, 'categories', 'championships', $f['category']->championship_id);
        $this->assertSame('ok', $first['status'], json_encode($first['chain'] ?? []));
        $this->assertSame('ok', $second['status'], json_encode($second['chain'] ?? []));
        $this->assertGreaterThan(count($before['category_entries']), count($after['category_entries']));
        $approved = count(array_filter($after['category_entries'], fn ($e) => $e['status'] === 'approved'));
        $this->assertCount(intdiv($approved * ($approved - 1), 2), $after['game_matches']);
        $lastManifest = end($after['league_generation_manifests']);
        $this->assertSame(3, $lastManifest['generation_sequence']);
        $this->assertSame($approved, count(json_decode($lastManifest['manifest_payload'], true)['cohort']));
        $this->assertSame([], array_intersect(array_column($before['game_matches'], 'id'), array_column($after['game_matches'], 'id')));
        $this->assertSame($before['game_match_result_revisions'], $after['game_match_result_revisions']);
        $this->assertSame(end($second['snapshots']), $after);
    }

    #[DataProvider('orders')]
    public function test_direct_category_deletion_and_league_serialize_on_the_remaining_categories(bool $deleteFirst): void
    {
        $f = $this->leagueFixture();
        $sibling = $this->writerFixture(withMatch: false);
        $second = $sibling['category'];
        $second->update(['championship_id' => $f['category']->championship_id]);
        $delete = ['operation' => 'delete', 'kind' => 'category', 'root' => $second->id, 'admin' => $f['admin']->id, 'http' => 'api'];
        $d07 = ['operation' => 'league', 'category' => $f['category']->id];
        [$first, $later, $before, $after, $locks] = $this->race($deleteFirst ? $delete : $d07, $deleteFirst ? $d07 : $delete, 'categories');
        [$deleted, $generated] = $deleteFirst ? [$first, $later] : [$later, $first];
        $this->assertContains($locks[0]['lock_table'], ['`galotxas_testing`.`championships`', '`galotxas_testing`.`categories`']);
        $this->assertResolvedAfterWait($first, $later, $locks[0]);
        $this->assertDelete($deleted, $deleteFirst, 'api');
        $this->assertSame('ok', $generated['status'], json_encode($generated['chain'] ?? []));
        $this->assertSame([1, 1, 0], [$generated['begins'], $generated['commits'], $generated['rollbacks']]);
        $this->assertSame([6, 3], $this->deletes($generated));
        $categoryIds = $deleteFirst ? [$f['category']->id] : [$f['category']->id, $second->id];
        $this->assertSame($categoryIds, array_column($after['categories'], 'id'));
        $this->assertSame($categoryIds, array_values(array_unique(array_column($after['rounds'], 'category_id'))));
        $this->assertCount($deleteFirst ? 6 : 12, $after['game_matches']);
        $this->assertSame(end($generated['snapshots']), $after);
    }

    public function test_blade_league_after_its_last_category_disappears_is_a_visible_sports_error_not_a_404(): void
    {
        $f = $this->writerFixture();
        $delete = ['operation' => 'delete', 'kind' => 'category', 'root' => $f['category']->id, 'admin' => $f['admin']->id, 'http' => 'api'];
        $writer = ['operation' => 'writer-http', 'admin' => $f['admin']->id,
            'route' => '/admin/championships/'.$f['category']->championship_id.'/generate-league'];
        [$deleted, $generated, $before, $after, $locks] = $this->race($delete, $writer, 'categories');
        $this->assertResolvedAfterWait($deleted, $generated, $locks[0]);
        $this->assertDelete($deleted, true, 'api');
        $this->assertSame(302, $generated['http']);
        $this->assertSame('El campeonato no tiene categorías para generar la liga.', $generated['flash']['error']);
        $this->assertArrayNotHasKey('success', $generated['flash']);
        $this->assertSame(200, $generated['error_page_status']);
        $this->assertTrue($generated['visible_error']);
        $this->assertSame([1, 0, 1], [$generated['begins'], $generated['commits'], $generated['rollbacks']]);
        $this->assertNoDml($generated);
        $this->assertContains($f['category']->championship_id, array_column($after['championships'], 'id'));
        $this->assertSame([], $after['categories']);
    }

    public static function cupOrders(): array
    {
        return [
            'D08-D07' => ['cup-regenerate-preparatory', true],
            'D07-D08' => ['cup-regenerate-preparatory', false],
            'D09-D07' => ['cup-delete', true],
            'D07-D09' => ['cup-delete', false],
        ];
    }

    #[DataProvider('cupOrders')]
    public function test_cup_generation_or_deletion_and_league_serialize_on_the_championship(string $cupOperation, bool $cupFirst): void
    {
        $f = $this->leagueFixture();
        $category = $f['category'];
        if ($cupOperation === 'cup-delete') {
            app(GenerateCupService::class)->generateSemifinals($category);
        }
        $cup = ['operation' => $cupOperation, 'category' => $category->id];
        $d07 = ['operation' => 'league', 'category' => $category->id];
        [$first, $second, $before, $after] = $this->race($cupFirst ? $cup : $d07, $cupFirst ? $d07 : $cup,
            'categories', 'championships', $category->championship_id);
        [$cupResult, $generated] = $cupFirst ? [$first, $second] : [$second, $first];
        $this->assertSame('ok', $cupResult['status'], json_encode($cupResult['chain'] ?? []));
        $leagueAllowed = $cupOperation === 'cup-delete' ? $cupFirst : ! $cupFirst;
        if ($leagueAllowed) {
            $this->assertSame('ok', $generated['status'], json_encode($generated['chain'] ?? []));
            $this->assertSame([6, 3], $this->deletes($generated));
        } else {
            $this->assertSame(ScheduleGenerationException::class, $generated['class']);
            $this->assertSame('No se puede regenerar la liga: existe Copa u otra estructura dependiente. Revisa el campeonato.', $generated['chain'][0]['message']);
            $this->assertSame([0, 1], [$generated['commits'], $generated['rollbacks']]);
            $this->assertNoDml($generated);
        }
        $types = array_count_values(array_column($after['rounds'], 'type'));
        $this->assertSame(3, $types['league']);
        $this->assertSame($cupOperation === 'cup-delete' ? 0 : 1, $types['cup'] ?? 0);
        $this->assertCount($cupOperation === 'cup-delete' ? 6 : 8, $after['game_matches']);
        $lastCommit = $second['commits'] === 1 ? $second['snapshots'] : $first['snapshots'];
        $this->assertSame(end($lastCommit), $after);
    }

    #[DataProvider('orders')]
    public function test_league_and_confirmation_in_another_championship_serialize_on_the_released_venue(bool $confirmationFirst): void
    {
        $f = $this->writerFixture(withMatch: false);
        $rival = $this->writerFixture();
        $this->assertNotSame($f['category']->championship_id, $rival['category']->championship_id);
        // The rival fixture occupies the first canonical league slot of this championship.
        $slot = '2027-07-02 17:00:00';
        $this->assertSame($slot, (string) $rival['match']->scheduled_date);
        app(MatchRescheduleRequestService::class)->submitRequest($rival['match'], $rival['players'][0]->user, '2027-07-03', '18:00', $rival['venue']->id);
        $confirm = $this->writerPayload($rival, 'confirm');
        $d07 = ['operation' => 'league', 'category' => $f['category']->id];
        [$first, $second, $before, $after, $locks] = $this->race($confirmationFirst ? $confirm : $d07,
            $confirmationFirst ? $d07 : $confirm, 'venues');
        $this->assertResolvedAfterWait($first, $second, $locks[0]);
        [$confirmed, $generated] = $confirmationFirst ? [$first, $second] : [$second, $first];
        $this->assertSame('ok', $confirmed['status'], json_encode($confirmed['chain'] ?? []));
        $this->assertSame('ok', $generated['status'], json_encode($generated['chain'] ?? []));
        $this->assertDatabaseHas('game_matches', ['id' => $rival['match']->id, 'scheduled_date' => '2027-07-03 18:00:00']);
        $week1 = array_values(array_filter($after['game_matches'], fn ($m) => $m['id'] !== $rival['match']->id
            && str_starts_with((string) $m['scheduled_date'], '2027-07-02')));
        $this->assertSame($confirmationFirst ? ['2027-07-02 17:00:00', '2027-07-02 18:00:00'] : ['2027-07-02 18:00:00', '2027-07-02 19:00:00'],
            array_values(array_map('strval', array_column($week1, 'scheduled_date'))));
        $keys = array_map(fn ($m) => $m['venue_id'].'|'.$m['scheduled_date'], $after['game_matches']);
        $this->assertSame(count($keys), count(array_unique($keys)));
        $this->assertSame($before['game_match_result_revisions'], $after['game_match_result_revisions']);
        $this->assertSame(end($second['snapshots']), $after);
    }

    public static function slugOrders(): array
    {
        return [
            'D07-first' => [true, false],
            'slug-first' => [false, false],
            'slug-first-D07-victim' => [false, true],
        ];
    }

    #[DataProvider('slugOrders')]
    public function test_league_and_real_slug_update_resolve_the_championship_and_category_locks(bool $leagueFirst, bool $leagueVictim): void
    {
        $f = $this->leagueFixture();
        $category = $f['category'];
        $category->update(['slug' => 'legacy-league']);
        $rename = ['operation' => 'category-update', 'category' => $category->id,
            'attributes' => [...$category->only(['status', 'gender', 'age_group', 'level', 'is_public']), 'name' => 'Liga renombrada']];
        if ($leagueVictim) {
            $other = Championship::factory()->create();
            $weights = Category::factory()->count(12)->create(['championship_id' => $other->id])->modelKeys();
            $rename['barriers'] = [['contains' => 'from `categories`', 'weight_categories' => $weights]];
        }
        $d07 = ['operation' => 'league', 'category' => $category->id];
        [$first, $second, $before, $after, $wait] = $this->race($leagueFirst ? $d07 : $rename, $leagueFirst ? $rename : $d07,
            'categories', 'categories', $leagueFirst ? $category->id : null);
        [$generated, $renamed] = $leagueFirst ? [$first, $second] : [$second, $first];
        $this->assertWaitedRecord($wait[0], 'categories', $category->id);
        $this->assertSame(1, $generated['begins'], 'D07 does not replay a failed destructive root');
        $renameDeadlocks = array_filter($renamed['sql'], static fn ($row) => ($row['error']['errno'] ?? null) === 1213);
        $leagueDeadlocks = array_filter($generated['sql'], static fn ($row) => ($row['error']['errno'] ?? null) === 1213);
        $this->assertCount($leagueFirst ? 0 : 1, [...$renameDeadlocks, ...$leagueDeadlocks]);
        if ($leagueVictim) {
            $this->assertCount(1, $leagueDeadlocks);
            $this->assertSame(1, $renamed['begins']);
        }
        if (! $leagueFirst) {
            $status = $this->observer()->query('SHOW ENGINE INNODB STATUS')->fetch(PDO::FETCH_ASSOC)['Status'];
            $deadlock = explode('TRANSACTIONS', explode('LATEST DETECTED DEADLOCK', $status, 2)[1] ?? '', 2)[0];
            foreach ([$generated, $renamed] as $participant) {
                $this->assertMatchesRegularExpression('/MariaDB thread id '.$participant['connection'].',/', $deadlock);
            }
            $this->assertStringContainsString('`galotxas_testing`.`championships`', $deadlock);
            $this->assertStringContainsString('`galotxas_testing`.`categories`', $deadlock);
            $this->evidence['innodb_deadlock_status'] = $deadlock;
        }
        $this->assertSame('ok', $renamed['status'], json_encode($renamed['chain'] ?? []));
        $this->assertSame(1, $renamed['commits']);
        $this->assertSame('liga-renombrada', $after['categories'][0]['slug']);
        if ($leagueDeadlocks !== []) {
            $this->assertSame(CompetitionTransactionFailureException::class, $generated['class']);
            $this->assertSame('rolled_back', $generated['outcome']);
            $this->assertSame(1213, $generated['errno']);
            $this->assertSame([0, 1], [$generated['commits'], $generated['rollbacks']]);
            $this->assertNoDml($generated);
            $this->assertSame($before['rounds'], $after['rounds']);
            $this->assertSame($before['game_matches'], $after['game_matches']);
        } else {
            $this->assertSame('ok', $generated['status'], json_encode($generated['chain'] ?? []));
            $this->assertSame(1, $generated['commits']);
            $this->assertSame(end($generated['snapshots'])['game_matches'], $after['game_matches']);
        }
    }

    public function test_real_league_lock_timeout_rolls_back_without_replay(): void
    {
        $f = $this->leagueFixture();
        $category = $f['category'];
        $player = $this->registeredPlayer($category)->id;
        $observer = $this->observer();
        $identity = AncestorConcurrencyPdo::identity($observer);
        $this->assertDatabaseIdentity($identity, 'root');
        $before = $this->snapshot($observer);
        $this->evidence += ['observer' => $identity, 'initial' => $before];
        [$a, $ad, $aid] = $this->start(['operation' => 'ensure', 'category' => $category->id,
            'player' => $player, 'barriers' => [['contains' => 'from `categories`']]]);
        $this->release($ad, 'start');
        $this->held($ad);
        [$b, $bd, $bid] = $this->start(['operation' => 'league', 'category' => $category->id, 'lock_timeout' => 2]);
        $this->release($bd, 'start');
        $locks = $this->waiting($observer, $bid, $aid, $bd, 'championships');
        $this->assertWaitedRecord($locks[0], 'championships', $category->championship_id);
        $this->assertNotContains((int) $identity['connection'], [$aid, $bid]);
        $this->assertSame('READ COMMITTED', $locks[0]['requester_isolation']);
        $lost = $this->outcome($b, $bd);
        $this->assertSame($bid, $lost['connection']);
        $this->assertSame(CompetitionTransactionFailureException::class, $lost['class']);
        $this->assertSame('rolled_back', $lost['outcome']);
        $this->assertSame(1205, $lost['errno']);
        $this->assertSame([1, 0, 1], [$lost['begins'], $lost['commits'], $lost['rollbacks']]);
        $this->assertSame('rollback_ack', end($lost['events'])['event']);
        $errors = array_values(array_filter($lost['sql'], static fn ($row) => ($row['error']['errno'] ?? null) === 1205));
        $this->assertCount(1, $errors);
        $this->assertTrue($errors[0]['error']['physical_on_statement_error']);
        $this->assertNoDml($lost);
        $this->assertSame($before, $this->snapshot($observer));
        $this->release($ad, 'release0');
        $winner = $this->outcome($a, $ad);
        $this->assertSame($aid, $winner['connection']);
        $this->assertNotSame($winner['pid'], $lost['pid']);
        $this->assertSame('ok', $winner['status']);
        $this->assertSame(1, $winner['commits']);
        $final = $this->snapshot($observer);
        $this->assertCount(10, $final['game_matches']);
        $this->assertSame(end($winner['snapshots']), $final);
        $this->evidence += ['first' => $winner, 'second' => $lost, 'final' => $this->snapshot($observer)];
    }

    public static function orders(): array
    {
        return [[true], [false]];
    }

    private function leagueFixture(string $type = 'singles', bool $secondCategory = false): array
    {
        $f = $this->writerFixture($type, false);
        if ($secondCategory) {
            $second = Category::factory()->create([
                'championship_id' => $f['category']->championship_id, 'age_group' => 'open', 'gender' => 'female', 'level' => 3,
            ]);
            for ($i = 0; $i < 4; $i++) {
                CategoryEntry::factory()->playerEntry()->create([
                    'category_id' => $second->id, 'status' => 'approved', 'player_id' => $this->registeredPlayer($second)->id,
                ]);
            }
        }
        app(GenerateLeagueScheduleService::class)->generate($f['category']->championship()->firstOrFail());

        return $f;
    }

    private function assertNoDml(array $result): void
    {
        $this->assertSame([], array_values(array_filter($result['sql'], static fn ($row) => preg_match('/^(delete|insert|update) /i', $row['sql']))));
    }

    private function deletes(array $result): array
    {
        return array_map(static fn ($row) => $row['affected'],
            array_values(array_filter($result['sql'], static fn ($row) => str_starts_with($row['sql'], 'delete from '))));
    }

    private function inserts(array $result, string $table): array
    {
        return array_values(array_filter($result['sql'], static fn ($row) => str_starts_with($row['sql'], 'insert into `'.$table.'`')));
    }

    /** Same ordering proof as race() for a wait on an arbitrary record. */
    private function assertResolvedAfterWait(array $first, array $second, array $lock): void
    {
        $this->assertNotSame($lock['requesting_trx'], $lock['blocking_trx']);
        $this->assertSame('PRIMARY', $lock['lock_index']);
        $this->assertSame('RECORD', $lock['lock_type']);
        $this->assertStringStartsWith('X', $lock['blocking_mode']);
        $this->assertSame($lock['lock_data'], $lock['blocking_data']);
        $observed = $this->evidence['wait_observed_ns'];
        $resolved = array_values(array_filter($first['events'], static fn ($event) => in_array($event['event'], ['commit_ack', 'rollback_ack'], true)));
        $this->assertCount(1, $resolved);
        $this->assertFalse($resolved[0]['physical']);
        $this->assertGreaterThan($observed, $resolved[0]['sent_ns']);
        $table = explode('`', $lock['lock_table'])[3];
        $request = array_values(array_filter($second['sql'], static fn ($row) => isset($row['sent_ns'], $row['ack_ns'])
            && $row['sent_ns'] <= $observed && $row['ack_ns'] >= $resolved[0]['sent_ns']));
        $this->assertCount(1, $request);
        $this->assertStringContainsString('from `'.$table.'`', $request[0]['sql']);
        $this->assertStringContainsString('for update', $request[0]['sql']);
    }

    private function assertWriterLostReplacedRound(array $result, GameMatch $match, int $category, array $after): void
    {
        $this->assertSame(ModelNotFoundException::class, $result['class']);
        // These writers lock the previously read round before locking the match.
        $this->assertSame(Round::class, $result['missing_model']);
        $this->assertSame([], $result['missing_ids']);
        $roundLocks = array_values(array_filter($result['sql'],
            static fn ($row) => str_contains($row['sql'], 'from `rounds`') && str_contains($row['sql'], 'for update')));
        $this->assertCount(1, $roundLocks);
        $this->assertSame([$match->round_id, $category], array_values($roundLocks[0]['params']));
        $this->assertNotContains($match->round_id, array_column($after['rounds'], 'id'));
        $this->assertNotContains($match->id, array_column($after['game_matches'], 'id'));
        $this->assertSame([1, 0, 1], [$result['begins'], $result['commits'], $result['rollbacks']]);
        $this->assertSame([], array_filter($result['sql'], static fn ($row) => preg_match('/^(delete|insert|update) /i', $row['sql'])));
    }
}
