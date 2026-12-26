<?php

namespace Tests\Feature;

use App\Exceptions\CategoryEntryIntegrityException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Exceptions\ScheduleGenerationException;
use App\Exceptions\ScheduleMutationConflictException;
use App\Models\Category;
use App\Models\Championship;
use App\Models\GameMatch;
use App\Models\Player;
use App\Models\Round;
use App\Services\GenerateCupService;
use App\Services\MatchRescheduleRequestService;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use App\Services\MatchScoreRulesService;
use App\Services\OfficializeCupResultService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\AncestorConcurrencyPdo;
use Tests\Support\AncestorRaceTestCase;

class CupProtectedMutationConcurrencyTest extends AncestorRaceTestCase
{
    public static function cupOperations(): array
    {
        return [
            'D08' => ['cup-regenerate-preparatory'],
            'D09' => ['cup-delete'],
            'D10' => ['cup-finals'],
        ];
    }

    public function test_finals_recheck_semifinals_created_by_the_blocking_generation(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $category = $f['category'];
        [$semifinals, $finals, $before, $after] = $this->race(
            ['operation' => 'cup-regenerate-preparatory', 'category' => $category->id],
            ['operation' => 'cup-finals', 'category' => $category->id],
            'categories', 'championships', $category->championship_id,
        );
        $this->assertSame([], $before['rounds']);
        $this->assertSame([], $before['game_matches']);
        $this->assertSame('ok', $semifinals['status']);
        $this->assertSame(1, $semifinals['commits']);
        $this->assertSame(0, $semifinals['rollbacks']);
        $this->assertSame(ScheduleGenerationException::class, $finals['class']);
        $this->assertSame('Las semifinales deben estar validadas antes de generar la final.', $finals['chain'][0]['message']);
        $this->assertSame(0, $finals['commits']);
        $this->assertSame(1, $finals['rollbacks']);
        $this->assertSame([], $finals['snapshots']);
        $this->assertSame(['semifinal'], array_column($after['rounds'], 'stage'));
        $this->assertCount(2, $after['game_matches']);
        $this->assertSame($before['category_entries'], $after['category_entries']);
        $this->assertSame(end($semifinals['snapshots']), $after);
    }

    public static function finalsPairs(): array
    {
        return [
            'D10-D08' => ['cup-regenerate-preparatory', false],
            'D10-D10' => ['cup-finals', true],
        ];
    }

    #[DataProvider('finalsPairs')]
    public function test_finals_then_cup_mutation_preserves_semifinals_and_replaces_only_intact_finals(string $operation, bool $replaced): void
    {
        $f = $this->writerFixture(withMatch: false);
        $cup = app(GenerateCupService::class);
        $cup->generateSemifinals($f['category']);
        $this->validateSemifinals($f);
        $category = $f['category'];
        [$first, $second, $before, $after] = $this->race(
            ['operation' => 'cup-finals', 'category' => $category->id],
            ['operation' => $operation, 'category' => $category->id],
            'categories', 'championships', $category->championship_id,
        );
        $this->assertSame('ok', $first['status']);
        $this->assertSame(1, $first['commits']);
        $this->assertSame(0, $first['rollbacks']);
        $this->assertSame((int) $replaced, $second['commits']);
        $this->assertSame((int) ! $replaced, $second['rollbacks']);
        $firstCommit = end($first['snapshots']);
        if ($replaced) {
            $this->assertSame('ok', $second['status']);
            foreach (['game_matches', 'rounds'] as $table) {
                $firstNew = array_diff(array_column($firstCommit[$table], 'id'), array_column($before[$table], 'id'));
                $this->assertCount(2, $firstNew);
                $this->assertSame([], array_intersect($firstNew, array_column($after[$table], 'id')));
            }
            $this->assertSame(end($second['snapshots']), $after);
        } else {
            $this->assertSame(ScheduleGenerationException::class, $second['class']);
            $this->assertSame([], $second['snapshots']);
            $this->assertSame($firstCommit, $after);
        }
        $this->assertSame(['semifinal', 'final', 'third_place'], array_column($after['rounds'], 'stage'));
        $this->assertCount(4, $after['game_matches']);
        foreach (['game_matches', 'rounds', 'game_match_result_revisions'] as $table) {
            $this->assertSame($before[$table], array_values(array_filter($after[$table],
                static fn ($row) => in_array($row['id'], array_column($before[$table], 'id'), true))));
        }
        $this->assertCount(2, $before['game_match_result_revisions']);
    }

    public static function withdrawalOrders(): array
    {
        return [
            'withdraw-D08' => ['cup-regenerate-preparatory', true],
            'D08-withdraw' => ['cup-regenerate-preparatory', false],
            'withdraw-D09' => ['cup-delete', true],
            'D09-withdraw' => ['cup-delete', false],
            'withdraw-D09-empty' => ['cup-delete', true, true],
            'withdraw-D10' => ['cup-finals', true],
            'D10-withdraw' => ['cup-finals', false],
            'withdraw-D10-empty' => ['cup-finals', true, true],
            'D10-empty-withdraw' => ['cup-finals', false, true],
        ];
    }

    #[DataProvider('withdrawalOrders')]
    public function test_cup_and_withdrawal_confirmation_follow_the_locked_state(string $operation, bool $withdrawalFirst, bool $emptyCup = false): void
    {
        $deleting = $operation === 'cup-delete';
        $finals = $operation === 'cup-finals';
        $f = $this->writerFixture(withMatch: $deleting);
        $category = $f['category'];
        $payload = $this->withdrawalPayload($f);
        $cup = app(GenerateCupService::class);
        if (($deleting || $finals) && ! $emptyCup) {
            $cup->generateSemifinals($category);
        }
        if ($finals && ! $emptyCup) {
            $this->validateSemifinals($f);
        }
        $withdraw = ['operation' => 'withdraw', 'withdrawal' => $payload];
        $mutation = ['operation' => $operation, 'category' => $category->id];
        if (! $deleting && ! $finals && ! $withdrawalFirst) {
            $mutation['barriers'] = [['contains' => 'insert into `game_matches`', 'for_update' => false]];
        }
        [$first, $second, $before, $after] = $this->race(
            $withdrawalFirst ? $withdraw : $mutation, $withdrawalFirst ? $mutation : $withdraw,
            'categories', 'categories', $category->id,
        );
        [$confirmed, $mutated] = $withdrawalFirst ? [$first, $second] : [$second, $first];
        $canWithdraw = match (true) {
            $emptyCup => true,
            $finals => false,
            $deleting => ! $withdrawalFirst,
            default => $withdrawalFirst,
        };
        $canMutate = $finals ? ! $emptyCup : $deleting || ! $withdrawalFirst;
        $this->assertSame((int) $canWithdraw, $confirmed['commits']);
        $this->assertSame((int) ! $canWithdraw, $confirmed['rollbacks']);
        $this->assertSame((int) $canMutate, $mutated['commits']);
        $this->assertSame((int) ! $canMutate, $mutated['rollbacks']);
        if ($canWithdraw) {
            $this->assertSame('ok', $confirmed['status']);
            $this->assertCount(1, $after['category_entry_withdrawals']);
            $this->assertTrue(hash_equals($payload['expectedDigest'], $after['category_entry_withdrawals'][0]['confirmed_digest']));
            $this->assertDatabaseHas('category_entries', ['id' => $payload['entryId'], 'status' => 'withdrawn']);
        } else {
            $this->assertSame(CategoryEntryIntegrityException::class, $confirmed['class']);
            $this->assertSame('No se puede retirar una entrada cuando existe una ronda de Copa.', $confirmed['chain'][0]['message']);
            $this->assertSame($before['category_entries'], $after['category_entries']);
            $this->assertSame([], $after['category_entry_withdrawals']);
        }
        if ($canMutate) {
            $this->assertSame('ok', $mutated['status']);
        } elseif ($finals) {
            $this->assertSame(ScheduleGenerationException::class, $mutated['class']);
            $this->assertSame('No existen semifinales.', $mutated['chain'][0]['message']);
        } else {
            $this->assertSame(InvalidArgumentException::class, $mutated['class']);
            $this->assertStringContainsString('retirada', $mutated['chain'][0]['message']);
        }
        $this->assertSame(match (true) {
            $deleting => ['matchday'],
            $finals && $canMutate => ['semifinal', 'final', 'third_place'],
            $canMutate => ['semifinal'],
            default => [],
        }, array_column($after['rounds'], 'stage'));
        $this->assertCount(match (true) {
            $deleting => 1,
            ! $canMutate => 0,
            $finals => 4,
            default => 2,
        }, $after['game_matches']);
        if ($deleting && $canWithdraw) {
            $this->assertCount(1, $after['category_entry_withdrawal_matches']);
            $this->assertSame($f['match']->id, $after['category_entry_withdrawal_matches'][0]['game_match_id']);
            $this->assertSame(['withdrawal_not_played'], array_column($after['game_match_result_revisions'], 'event_kind'));
        } else {
            $this->assertSame([], $after['category_entry_withdrawal_matches']);
            $this->assertSame($before['game_match_result_revisions'], $after['game_match_result_revisions']);
        }
        $lastCommit = $second['commits'] === 1 ? $second['snapshots'] : $first['snapshots'];
        $this->assertSame(end($lastCommit), $after);
    }

    private function validateSemifinals(array $fixture): void
    {
        $winningScore = app(MatchScoreRulesService::class)->targetScore($fixture['category']->championship->type);
        foreach (GameMatch::whereIn('round_id', $fixture['category']->rounds()->where('stage', 'semifinal')->select('id'))->get() as $match) {
            app(MatchResultService::class)->updateFromAdmin($match, $fixture['category']->id, CarbonImmutable::parse($match->scheduled_date),
                $match->venue_id, 'validated', $winningScore, 0, $fixture['admin'], AdministrativeMatchPrecondition::for($match));
        }
    }

    public static function slugOrders(): array
    {
        $cases = [];
        foreach (self::cupOperations() as $code => [$operation]) {
            $cases[$code.'-first'] = [$operation, true];
            $cases['slug-first-'.$code] = [$operation, false];
            $cases['slug-first-'.$code.'-cup-victim'] = [$operation, false, true];
        }

        return $cases;
    }

    public static function venueReleaseOrders(): array
    {
        return [
            'confirm-D08' => ['cup-regenerate-preparatory', true],
            'D08-confirm' => ['cup-regenerate-preparatory', false],
            'confirm-D10' => ['cup-finals', true],
            'D10-confirm' => ['cup-finals', false],
        ];
    }

    #[DataProvider('venueReleaseOrders')]
    public function test_cup_and_confirmation_in_another_championship_serialize_on_the_released_venue(string $operation, bool $confirmationFirst): void
    {
        $f = $this->writerFixture(withMatch: false);
        $rival = $this->writerFixture();
        $category = $f['category'];
        $this->assertNotSame($category->championship_id, $rival['category']->championship_id);
        $finals = $operation === 'cup-finals';
        if ($finals) {
            app(GenerateCupService::class)->generateSemifinals($category);
            $this->validateSemifinals($f);
        }
        // The last two Fridays in this fixture are 3 and 10 September.
        // The only venue is court 2 and the open women's final is at 19:00.
        $slot = $finals ? '2027-09-10 19:00:00' : '2027-09-03 17:00:00';
        $venue = $f['venue']->id;
        $match = $rival['match'];
        $match->update(['venue_id' => $venue, 'scheduled_date' => $slot]);
        $newDay = CarbonImmutable::parse($slot)->addDay()->toDateString();
        app(MatchRescheduleRequestService::class)->submitRequest($match, $rival['players'][0]->user, $newDay, '18:00', $venue);

        $confirm = $this->writerPayload($rival, 'confirm');
        $generate = ['operation' => $operation, 'category' => $category->id];
        // A generator scanning entries can meet the confirming writer's
        // participant lock before it reaches the venue batch.
        [$first, $second, $before, $after] = $this->race(
            $confirmationFirst ? $confirm : $generate, $confirmationFirst ? $generate : $confirm,
            'venues', $confirmationFirst ? 'category_entries' : 'venues',
            $confirmationFirst ? $rival['entries'][0]->id : $venue,
        );
        [$confirmed, $generated] = $confirmationFirst ? [$first, $second] : [$second, $first];
        $this->assertSame('ok', $confirmed['status']);
        $this->assertSame(1, $confirmed['commits']);
        $this->assertSame(['validated', 'validated'], array_column($after['match_reschedule_requests'], 'status'));
        $this->assertDatabaseHas('game_matches', ['id' => $match->id, 'venue_id' => $venue, 'scheduled_date' => $newDay.' 18:00:00']);
        $this->assertSame($before['game_match_result_revisions'], $after['game_match_result_revisions']);
        if ($finals && ! $confirmationFirst) {
            $this->assertSame(ScheduleGenerationException::class, $generated['class']);
            $this->assertStringContainsString('No hay pistas permitidas libres para Final', $generated['chain'][0]['message']);
            $this->assertSame(0, $generated['commits']);
            $this->assertSame(1, $generated['rollbacks']);
            $this->assertSame($before['rounds'], $after['rounds']);
        } else {
            $this->assertSame('ok', $generated['status']);
            $this->assertSame(1, $generated['commits']);
            $this->assertCount($finals ? 5 : 3, $after['game_matches']);
        }
        $atOriginalSlot = array_filter($after['game_matches'], static fn ($row) => $row['venue_id'] === $venue && $row['scheduled_date'] === $slot);
        $this->assertCount($confirmationFirst ? 1 : 0, $atOriginalSlot);
        $this->assertSame(end($second['snapshots']), $after);
    }

    #[DataProvider('slugOrders')]
    public function test_cup_and_real_slug_update_resolve_the_category_and_championship_locks(string $operation, bool $cupFirst, bool $cupVictim = false): void
    {
        $f = $this->writerFixture(withMatch: false);
        $cup = app(GenerateCupService::class);
        $category = $f['category'];
        $category->update(['slug' => 'legacy-cup']);
        $cup->generateSemifinals($category);
        if ($operation === 'cup-finals') {
            $this->validateSemifinals($f);
            $cup->generateFinals($category);
        }
        $rename = ['operation' => 'category-update', 'category' => $category->id,
            'attributes' => [...$category->only(['status', 'gender', 'age_group', 'level', 'is_public']), 'name' => 'Copa renombrada']];
        if ($cupVictim) {
            $otherChampionship = Championship::factory()->create();
            $weights = Category::factory()->count(12)->create(['championship_id' => $otherChampionship->id])->modelKeys();
            $rename['barriers'] = [['contains' => 'from `categories`', 'weight_categories' => $weights]];
        }
        $fixture = ['operation' => $operation, 'category' => $category->id];
        [$first, $second, $before, $after, $wait] = $this->race(
            $cupFirst ? $fixture : $rename, $cupFirst ? $rename : $fixture,
            'categories', 'categories', $cupFirst ? $category->id : null,
        );
        [$generated, $renamed] = $cupFirst ? [$first, $second] : [$second, $first];
        $this->assertWaitedRecord($wait[0], 'categories', $category->id);
        $this->assertSame(1, $generated['begins'], 'Copa does not replay a failed destructive root');
        $renameDeadlocks = array_filter($renamed['sql'], static fn ($row) => ($row['error']['errno'] ?? null) === 1213);
        $cupDeadlocks = array_filter($generated['sql'], static fn ($row) => ($row['error']['errno'] ?? null) === 1213);
        $this->assertCount($cupFirst ? 0 : 1, [...$renameDeadlocks, ...$cupDeadlocks]);
        if ($cupVictim) {
            $this->assertCount(1, $cupDeadlocks);
            $this->assertSame(1, $renamed['begins']);
            $this->assertSame($weights, array_column(array_filter($after['categories'],
                static fn ($row) => $row['description'] === 'Test transaction weight'), 'id'));
        }
        if (! $cupFirst) {
            $status = $this->observer()->query('SHOW ENGINE INNODB STATUS')->fetch(PDO::FETCH_ASSOC)['Status'];
            $deadlock = explode('TRANSACTIONS', explode('LATEST DETECTED DEADLOCK', $status, 2)[1] ?? '', 2)[0];
            foreach ([$generated, $renamed] as $participant) {
                $this->assertMatchesRegularExpression('/MariaDB thread id '.$participant['connection'].',/', $deadlock);
            }
            $this->assertStringContainsString('`galotxas_testing`.`championships`', $deadlock);
            $this->assertStringContainsString('`galotxas_testing`.`categories`', $deadlock);
            $this->evidence['innodb_deadlock_status'] = $deadlock;
        }
        $this->assertSame('ok', $renamed['status']);
        $this->assertSame(1, $renamed['commits']);
        $this->assertSame('copa-renombrada', $after['categories'][0]['slug']);
        $this->assertSame($before['game_match_result_revisions'], $after['game_match_result_revisions']);
        if ($cupDeadlocks !== []) {
            $this->assertSame(CompetitionTransactionFailureException::class, $generated['class']);
            $this->assertSame('rolled_back', $generated['outcome']);
            $this->assertSame(1213, $generated['errno']);
            $this->assertSame(0, $generated['commits']);
            $this->assertSame($before['rounds'], $after['rounds']);
            $this->assertSame($before['game_matches'], $after['game_matches']);
        } else {
            $this->assertSame('ok', $generated['status']);
            $this->assertSame(1, $generated['commits']);
            $this->assertSame(end($generated['snapshots'])['rounds'], $after['rounds']);
            $this->assertSame(end($generated['snapshots'])['game_matches'], $after['game_matches']);
        }
    }

    #[DataProvider('cupOperations')]
    public function test_real_cup_lock_timeout_rolls_back_without_replay(string $operation): void
    {
        $f = $this->writerFixture(withMatch: false);
        $category = $f['category'];
        $cup = app(GenerateCupService::class);
        $cup->generateSemifinals($category);
        if ($operation === 'cup-finals') {
            $this->validateSemifinals($f);
            $cup->generateFinals($category);
        }
        $observer = $this->observer();
        $identity = AncestorConcurrencyPdo::identity($observer);
        $this->assertDatabaseIdentity($identity, 'root');
        $before = $this->snapshot($observer);
        $this->evidence += ['observer' => $identity, 'initial' => $before];
        [$a, $ad, $aid] = $this->start(['operation' => 'category-update', 'category' => $category->id,
            'attributes' => ['name' => 'Edición concurrente de Copa'] + $category->only(['status', 'gender', 'age_group', 'is_public', 'level']),
            'barriers' => [['contains' => 'from `categories`']]]);
        $this->release($ad, 'start');
        $this->held($ad);
        [$b, $bd, $bid] = $this->start(['operation' => $operation, 'category' => $category->id, 'lock_timeout' => 2]);
        $this->release($bd, 'start');
        $locks = $this->waiting($observer, $bid, $aid, $bd, 'categories');
        $this->assertWaitedRecord($locks[0], 'categories', $category->id);
        $this->assertNotContains((int) $identity['connection'], [$aid, $bid]);
        $this->assertSame('READ COMMITTED', $locks[0]['requester_isolation']);
        $lost = $this->outcome($b, $bd);
        $this->assertSame($bid, $lost['connection']);
        $this->assertSame(CompetitionTransactionFailureException::class, $lost['class']);
        $this->assertSame('rolled_back', $lost['outcome']);
        $this->assertSame(1205, $lost['errno']);
        $this->assertSame(1, $lost['begins']);
        $this->assertSame(0, $lost['commits']);
        $this->assertSame(1, $lost['rollbacks']);
        $this->assertSame('rollback_ack', end($lost['events'])['event']);
        $errors = array_values(array_filter($lost['sql'], static fn ($row) => ($row['error']['errno'] ?? null) === 1205));
        $this->assertCount(1, $errors);
        $this->assertTrue($errors[0]['error']['physical_on_statement_error']);
        $this->assertSame($before, $this->snapshot($observer));
        $this->release($ad, 'release0');
        $winner = $this->outcome($a, $ad);
        $this->assertSame($aid, $winner['connection']);
        $this->assertNotSame($winner['pid'], $lost['pid']);
        $this->assertSame('ok', $winner['status']);
        $this->assertSame(1, $winner['commits']);
        $after = $this->snapshot($observer);
        $this->assertSame('Edición concurrente de Copa', $after['categories'][0]['name']);
        $this->assertSame(array_diff_key($before, ['categories' => true]), array_diff_key($after, ['categories' => true]));
        $this->evidence += ['first' => $winner, 'second' => $lost, 'final' => $after];
    }

    public static function cupPairs(): array
    {
        return [
            ['cup-regenerate-preparatory', 'cup-regenerate-preparatory', 2],
            ['cup-regenerate-preparatory', 'cup-delete', 0],
            ['cup-delete', 'cup-regenerate-preparatory', 2],
            ['cup-delete', 'cup-delete', 0],
        ];
    }

    #[DataProvider('cupPairs')]
    public function test_unused_cup_mutations_serialize_without_partial_replacement(string $firstOperation, string $secondOperation, int $matches): void
    {
        $f = $this->writerFixture(withMatch: false);
        app(GenerateCupService::class)->generateSemifinals($f['category']);
        [$first, $second, $before, $after] = $this->race(
            ['operation' => $firstOperation, 'category' => $f['category']->id],
            ['operation' => $secondOperation, 'category' => $f['category']->id], 'categories', 'championships', $f['category']->championship_id,
        );
        foreach ([$first, $second] as $result) {
            $this->assertSame('ok', $result['status'], json_encode($result['chain'] ?? []));
            $this->assertSame(1, $result['begins']);
            $this->assertSame(1, $result['commits']);
            $this->assertSame(0, $result['rollbacks']);
            $this->assertFalse($result['physical_active_on_exit']);
            $this->assertSame(0, $result['pending_records']);
            $this->assertSame(0, $result['committed_records']);
        }
        $this->assertSame($matches, count($after['game_matches']));
        $this->assertSame($before['category_entries'], $after['category_entries']);
        $this->assertSame(end($second['snapshots']), $after);
    }

    public static function matchWriters(): array
    {
        $cases = [];
        foreach (self::cupOperations() as $code => [$cup]) {
            foreach (['report', 'admin', 'reset', 'validate', 'conflict', 'request', 'confirm'] as $writer) {
                foreach ([true, false] as $writerFirst) {
                    $cases[$writerFirst ? "$writer-$code" : "$code-$writer"] = [$cup, $writer, $writerFirst];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('matchWriters')]
    public function test_real_match_writers_and_each_cup_scope_serialize_without_lost_history(string $operation, string $writerOperation, bool $writerFirst): void
    {
        $f = $this->writerFixture(withMatch: false);
        $cup = app(GenerateCupService::class);
        $cup->generateSemifinals($f['category']);
        if ($operation === 'cup-finals') {
            $this->validateSemifinals($f);
            $cup->generateFinals($f['category']);
        }
        $match = GameMatch::whereHas('round', fn ($query) => $query->where('stage', $operation === 'cup-finals' ? 'final' : 'semifinal'))->orderBy('id')->firstOrFail();
        $home = $match->homeEntry->player->user;
        $away = $match->awayEntry->player->user;
        if ($writerOperation === 'reset') {
            app(MatchResultService::class)->updateFromAdmin($match, $f['category']->id, CarbonImmutable::parse($match->scheduled_date),
                $match->venue_id, 'validated', 10, 0, $f['admin'], AdministrativeMatchPrecondition::for($match));
        } elseif ($writerOperation === 'validate') {
            // Valid legacy result awaiting validation, without inventing a report.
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
        $generation = ['operation' => $operation, 'category' => $f['category']->id];
        [$first, $second, $before, $after] = $this->race($writerFirst ? $writer : $generation,
            $writerFirst ? $generation : $writer, 'categories', 'categories', $f['category']->id);
        [$written, $generated] = $writerFirst ? [$first, $second] : [$second, $first];
        $initialHistory = in_array($writerOperation, ['reset', 'validate', 'conflict', 'confirm'], true);
        if ($writerFirst || $initialHistory) {
            $this->assertSame('ok', $written['status'], json_encode($written['chain'] ?? []));
            $this->assertSame($writerOperation === 'reset' && $writerFirst
                ? ScheduleMutationConflictException::class : ScheduleGenerationException::class, $generated['class']);
            $this->assertSame(0, $generated['commits']);
            $this->assertSame(1, $generated['rollbacks']);
            $this->assertSame([], array_filter($generated['sql'], fn ($statement) => preg_match('/^(delete|insert) /i', $statement['sql'])));
            $this->assertSame(end($written['snapshots']), $after);
        } else {
            $this->assertSame('ok', $generated['status']);
            $this->assertWriterLostReplacedRound($written, $match, $f['category']->id, $after);
            $this->assertSame($before['game_match_result_revisions'], $after['game_match_result_revisions']);
            $this->assertSame(end($generated['snapshots']), $after);
        }
    }

    public static function officialWriters(): array
    {
        $cases = [];
        foreach (self::cupOperations() as $code => [$cup]) {
            foreach (['officialize-cup', 'reopen-cup'] as $writer) {
                foreach ([true, false] as $writerFirst) {
                    $cases[$writerFirst ? "$writer-$code" : "$code-$writer"] = [$cup, $writer, $writerFirst];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('officialWriters')]
    public function test_officialization_and_reopening_keep_all_cup_sources(string $operation, string $writerOperation, bool $writerFirst): void
    {
        $f = $this->createReadySinglesCup(4);
        $category = $f['category'];
        $category->update(['age_group' => 'open', 'gender' => 'female', 'level' => 2]);
        $category->championship->update(['start_date' => '2027-07-02', 'end_date' => '2027-09-10']);
        $admin = $this->createActiveAdmin();
        if ($writerOperation === 'reopen-cup') {
            app(OfficializeCupResultService::class)->officialize($category->id, $admin);
        }
        $writer = ['operation' => $writerOperation, 'category' => $category->id, 'user' => $admin->id];
        $generation = ['operation' => $operation, 'category' => $category->id];
        [$first, $second, $before, $after] = $this->race($writerFirst ? $writer : $generation,
            $writerFirst ? $generation : $writer, 'categories', 'categories', $category->id);
        [$written, $generated] = $writerFirst ? [$first, $second] : [$second, $first];
        $this->assertSame('ok', $written['status']);
        $blockedByCurrent = $writerOperation === 'officialize-cup' ? $writerFirst : ! $writerFirst;
        $this->assertSame($blockedByCurrent ? OfficialResultMutationBlockedException::class : ScheduleGenerationException::class, $generated['class']);
        $this->assertSame(0, $generated['commits']);
        $this->assertSame(1, $generated['rollbacks']);
        $this->assertSame($before['game_matches'], $after['game_matches']);
        $this->assertSame($before['rounds'], $after['rounds']);
        $this->assertSame(end($written['snapshots']), $after);
    }

    public static function participantWriters(): array
    {
        $cases = [];
        foreach (self::cupOperations() as $code => [$cup]) {
            foreach (['ensure', 'register', 'team'] as $writer) {
                foreach ([true, false] as $writerFirst) {
                    $cases[$writerFirst ? "$writer-$code" : "$code-$writer"] = [$cup, $writer, $writerFirst];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('participantWriters')]
    public function test_cup_and_participant_additions_recheck_first_validation(string $cupOperation, string $operation, bool $writerFirst): void
    {
        $f = $this->writerFixture($operation === 'team' ? 'doubles' : 'singles', false);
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
        $cup = app(GenerateCupService::class);
        $cup->generateSemifinals($f['category']);
        if ($cupOperation === 'cup-finals') {
            $this->validateSemifinals($f);
        }
        $mutation = ['operation' => $cupOperation, 'category' => $f['category']->id];
        [$first, $second, $before, $after] = $this->race($writerFirst ? $writer : $mutation,
            $writerFirst ? $mutation : $writer, 'categories', 'categories', $f['category']->id);
        [$participants, $generated] = $writerFirst ? [$first, $second] : [$second, $first];
        $this->assertSame('ok', $generated['status'], json_encode($generated['chain'] ?? []));
        $this->assertCount(match ($cupOperation) {
            'cup-regenerate-preparatory' => 2,
            'cup-delete' => 0,
            'cup-finals' => 4,
        }, $after['game_matches']);
        $this->assertSame($before['game_match_result_revisions'], $after['game_match_result_revisions']);
        if ($cupOperation === 'cup-finals') {
            $this->assertSame('exception', $participants['status']);
            $this->assertStringContainsString('primer resultado validado', $participants['chain'][0]['message']);
            $this->assertSame([1, 0, 1], [$participants['begins'], $participants['commits'], $participants['rollbacks']]);
            $this->assertSame([], array_values(array_filter($participants['sql'], fn ($row) => preg_match('/^(delete|insert|update) /i', $row['sql']))));
            $this->assertSame($before['category_entries'], $after['category_entries']);
            $this->assertSame(end($generated['snapshots']), $after);
        } else {
            $this->assertSame('ok', $participants['status'], json_encode($participants['chain'] ?? []));
            $this->assertGreaterThan(count($before['category_entries']), count($after['category_entries']));
            $this->assertSame(end($second['snapshots']), $after);
        }
    }

    public static function disappearingRoutes(): array
    {
        return [['championship', 'delete-cup'], ['season', 'delete-cup'],
            ['championship', 'generate-finals'], ['season', 'generate-finals']];
    }

    #[DataProvider('disappearingRoutes')]
    public function test_d09_d10_parent_disappearance_yields_a_real_404_without_dml(string $kind, string $action): void
    {
        $f = $this->writerFixture(withMatch: false);
        $h = $this->hierarchy($kind, $f['category'], false);
        $delete = ['operation' => 'delete', 'kind' => $kind, 'root' => $h['root']->id,
            'admin' => $f['admin']->id, 'http' => 'api'];
        $writer = ['operation' => 'writer-http', 'admin' => $f['admin']->id,
            'method' => $action === 'delete-cup' ? 'DELETE' : 'POST',
            'route' => '/admin/categories/'.$f['category']->id.'/'.($action === 'delete-cup' ? 'cup' : $action)];
        [$deleted, $failed] = $this->race($delete, $writer, 'categories', 'championships', $h['championship']->id);
        $this->assertDelete($deleted, true, 'api');
        $this->assertSame(404, $failed['http']);
        $this->assertSame(0, $failed['commits']);
        $this->assertSame(1, $failed['rollbacks']);
        $this->assertSame([], array_filter($failed['sql'], fn ($statement) => preg_match('/^(delete|insert) /i', $statement['sql'])));
        $this->assertArrayNotHasKey('success', $failed['flash']);
    }

    public static function orders(): array
    {
        return [[true], [false]];
    }

    #[DataProvider('orders')]
    public function test_report_and_replacement_preserve_history_or_return_missing_old_match(bool $reportFirst): void
    {
        $f = $this->writerFixture(withMatch: false);
        app(GenerateCupService::class)->generateSemifinals($f['category']);
        $match = GameMatch::orderBy('id')->firstOrFail();
        $report = ['operation' => 'report', 'match' => $match->id, 'user' => $match->homeEntry->player->user_id];
        $generation = ['operation' => 'cup-regenerate-preparatory', 'category' => $f['category']->id];
        [$first, $second, $before, $after] = $this->race($reportFirst ? $report : $generation,
            $reportFirst ? $generation : $report, 'categories', 'categories', $f['category']->id);
        [$reportResult, $generationResult] = $reportFirst ? [$first, $second] : [$second, $first];
        if ($reportFirst) {
            $this->assertSame('ok', $reportResult['status']);
            $this->assertSame(ScheduleGenerationException::class, $generationResult['class']);
            $this->assertSame(0, $generationResult['commits']);
            $this->assertSame(1, $generationResult['rollbacks']);
            $this->assertNotEmpty($after['match_result_reports']);
            $this->assertNotEmpty($after['game_match_result_revisions']);
            $this->assertSame(end($reportResult['snapshots']), $after);
        } else {
            $this->assertSame('ok', $generationResult['status']);
            $this->assertWriterLostReplacedRound($reportResult, $match, $f['category']->id, $after);
            $this->assertSame([], $after['match_result_reports']);
            $this->assertSame($before['game_match_result_revisions'], $after['game_match_result_revisions']);
        }
    }

    private function assertWriterLostReplacedRound(array $result, GameMatch $match, int $category, array $after): void
    {
        $this->assertSame(ModelNotFoundException::class, $result['class']);
        // These writers lock the previously read round before locking the match.
        // Eloquent firstOrFail() on the round query carries no model IDs.
        $this->assertSame(Round::class, $result['missing_model']);
        $this->assertSame([], $result['missing_ids']);
        $roundLocks = array_values(array_filter($result['sql'],
            static fn ($row) => str_contains($row['sql'], 'from `rounds`') && str_contains($row['sql'], 'for update')));
        $this->assertCount(1, $roundLocks);
        $this->assertSame([$match->round_id, $category], array_values($roundLocks[0]['params']));
        $this->assertNotContains($match->round_id, array_column($after['rounds'], 'id'));
        $this->assertNotContains($match->id, array_column($after['game_matches'], 'id'));
        $this->assertSame(1, $result['begins']);
        $this->assertSame(0, $result['commits']);
        $this->assertSame(1, $result['rollbacks']);
        $this->assertSame([], array_filter($result['sql'], static fn ($row) => preg_match('/^(delete|insert|update) /i', $row['sql'])));
    }

    #[DataProvider('orders')]
    public function test_finals_and_cup_delete_keep_validated_semifinals_and_their_revisions(bool $finalsFirst): void
    {
        $f = $this->writerFixture(withMatch: false);
        $cup = app(GenerateCupService::class);
        $cup->generateSemifinals($f['category']);
        $this->validateSemifinals($f);
        $semis = $this->snapshot($this->observer())['game_matches'];
        $cup->generateFinals($f['category']);
        $finals = ['operation' => 'cup-finals', 'category' => $f['category']->id];
        $delete = ['operation' => 'cup-delete', 'category' => $f['category']->id];
        [$first, $second, $before, $after] = $this->race($finalsFirst ? $finals : $delete,
            $finalsFirst ? $delete : $finals, 'categories', 'championships', $f['category']->championship_id);
        [$generation, $deletion] = $finalsFirst ? [$first, $second] : [$second, $first];
        $this->assertSame('ok', $generation['status']);
        $this->assertSame(ScheduleGenerationException::class, $deletion['class']);
        $this->assertSame(0, $deletion['commits']);
        $this->assertSame(1, $deletion['rollbacks']);
        $this->assertSame($before['game_match_result_revisions'], $after['game_match_result_revisions']);
        $this->assertSame($semis, array_values(array_filter($after['game_matches'],
            static fn ($row) => in_array($row['id'], array_column($semis, 'id'), true))));
        $this->assertCount(4, $after['game_matches']);
    }
}
