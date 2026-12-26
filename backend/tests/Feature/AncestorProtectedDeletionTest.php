<?php

namespace Tests\Feature;

use App\Exceptions\AncestorDeletionConflictException;
use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\OfficialResultHistoryDeletionBlockedException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\CategoryOfficialResult;
use App\Models\CategoryRegistration;
use App\Models\Championship;
use App\Models\Player;
use App\Models\Season;
use App\Models\Team;
use App\Models\User;
use App\Models\Venue;
use App\Services\CompetitionHistory\CompetitiveHistoryOutcome as Outcome;
use App\Services\MatchRescheduleRequestService;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use App\Services\OfficialResultProtectedDeletionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesAncestorDeletionFixtures;
use Tests\Concerns\CreatesLeagueProvenanceFixtures;
use Tests\Concerns\CreatesResultRevisionFixtures;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\AncestorDeletionFaultPdo;
use Tests\TestCase;

class AncestorProtectedDeletionTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesAncestorDeletionFixtures;
    use CreatesLeagueProvenanceFixtures;
    use CreatesResultRevisionFixtures;
    use CreatesWithdrawalWriterFixtures;
    use DatabaseTruncation;

    protected function setUp(): void
    {
        parent::setUp();
        config(['media.disk' => 'media_local']);
        Storage::fake('media_local');
    }

    #[DataProvider('ancestors')]
    public function test_preparatory_hierarchy_and_p2_have_real_cascade_and_set_null_effects(string $kind): void
    {
        $f = $this->ancestorFixture($kind);
        $foreign = Category::factory()->create();
        $registration = CategoryRegistration::factory()->create(['category_id' => $f['category']->id]);
        $team = Team::factory()->create(['category_id' => $f['category']->id]);
        $player = Player::factory()->create();
        DB::table('team_members')->insert(['team_id' => $team->id, 'player_id' => $player->id]);
        $entry = CategoryEntry::factory()->teamEntry()->create(['category_id' => $f['category']->id, 'team_id' => $team->id]);
        $league = $this->revisionMatch($f['category']);
        $cup = $this->revisionMatch($f['sibling']);
        $cup->round->update(['type' => 'cup', 'phase' => 'cup', 'stage' => 'final']);
        $genesis = $this->genesis($f['category']);
        $own = $this->registrationRequest($f['championship']->id);
        $external = $this->registrationRequest($foreign->championship_id, 'paid', $f['category']->id);
        $externalBefore = DB::table('championship_registration_requests')->find($external);
        $keys = [$this->ancestorCover($f['root']), $this->ancestorCover($f['category']), $this->ancestorCover($f['sibling'])];
        $pdo = new AncestorDeletionFaultPdo;
        $observer = $this->ancestorObserver();
        $probe = User::factory()->create(['name' => 'Before external commit']);
        $pdo->afterDelete = function ($pinned) use ($f, $keys, $observer, $probe): void {
            $this->assertTrue($pinned->inTransaction());
            $this->assertSame(1, DB::transactionLevel());
            $this->assertSame(1, (int) $observer->query('SELECT COUNT(*) FROM '.$f['root']->getTable().' WHERE id='.$f['root']->id)->fetchColumn());
            foreach ($keys as $key) {
                Storage::disk('media_local')->assertExists($key);
            }
            $sql = 'SELECT name FROM users WHERE id='.$probe->id;
            $this->assertSame('Before external commit', $pinned->query($sql)->fetchColumn());
            $observer->exec("UPDATE users SET name='After external commit' WHERE id=".$probe->id);
            $this->assertSame('After external commit', $pinned->query($sql)->fetchColumn());
        };
        $this->withAncestorPdo($pdo, fn () => $this->deleteAncestor($f['root']));
        $this->assertSame(1, $pdo->deletes);
        $this->assertSame(1, $pdo->begins);
        $this->assertSame(1, $pdo->commits);
        foreach (['categories' => $f['category']->id, 'category_registrations' => $registration->id, 'category_entries' => $entry->id,
            'game_matches' => $league->id, 'league_category_geneses' => $genesis['id'], 'championship_registration_requests' => $own] as $table => $id) {
            $this->assertSame(0, (int) $observer->query("SELECT COUNT(*) FROM {$table} WHERE id=".$id)->fetchColumn(), $table);
        }
        $this->assertDatabaseMissing('game_matches', ['id' => $cup->id]);
        $this->assertDatabaseHas('teams', ['id' => $team->id, 'category_id' => null]);
        $this->assertDatabaseHas('team_members', ['team_id' => $team->id, 'player_id' => $player->id]);
        $externalBefore->suggested_category_id = null;
        $this->assertEquals($externalBefore, DB::table('championship_registration_requests')->find($external));
        $this->assertModelExists($foreign);
        foreach ($keys as $key) {
            Storage::disk('media_local')->assertMissing($key);
        }
        fwrite(STDERR, "\nC1.2-B {$kind}: one root DELETE/COMMIT; real CASCADE/SET NULL; physical READ COMMITTED; post-ACK media.\n");
    }

    public static function evidenceCases(): array
    {
        $cases = [];
        foreach (['championship', 'season'] as $kind) {
            foreach (['zero', 'played', 'report', 'revision', 'reset', 'withdrawal', 'withdrawn-only', 'observation', 'manifest', 'validated-reschedule', 'postponed', 'cancelled', 'submitted-reschedule'] as $signal) {
                $cases[$kind.'-'.$signal] = [$kind, $signal];
            }
        }

        return $cases;
    }

    #[DataProvider('evidenceCases')]
    public function test_one_late_descendant_blocks_every_sibling_without_media_cleanup(string $kind, string $signal): void
    {
        $f = $this->ancestorFixture($kind);
        $match = $this->revisionMatch($f['category']);
        match ($signal) {
            'zero' => $match->update(['home_score' => 0]),
            'played' => $match->update(['status' => 'validated']),
            'report' => DB::table('match_result_reports')->insert(['game_match_id' => $match->id, 'user_id' => User::factory()->create()->id,
                'player_id' => Player::factory()->create()->id, 'side' => 'home', 'home_score' => 0, 'away_score' => 10]),
            'revision' => $this->insertRevision($match),
            'reset' => $this->insertRevision($match, ['event_kind' => 'admin_reset_result']),
            'withdrawal' => $this->withdrawalEvidence($match),
            'withdrawn-only' => CategoryEntry::whereKey($match->home_entry_id)->update(['status' => 'withdrawn']),
            'observation' => $this->observation($this->genesis($f['category'])),
            'manifest' => $this->manifest($this->genesis($f['category'])),
            'postponed', 'cancelled' => $match->update(['status' => $signal]),
            default => DB::table('match_reschedule_requests')->insert(['game_match_id' => $match->id,
                'user_id' => User::factory()->create()->id, 'player_id' => Player::factory()->create()->id, 'side' => 'home',
                'requested_scheduled_date' => '2027-07-03 17:00:00', 'requested_venue_id' => Venue::factory()->create()->id,
                'status' => $signal === 'validated-reschedule' ? 'validated' : 'submitted']),
        };
        $key = $this->ancestorCover($f['root']);
        $before = $this->ancestorSnapshot();
        $pdo = new AncestorDeletionFaultPdo;
        try {
            $this->withAncestorPdo($pdo, fn () => $this->deleteAncestor($f['root']));
            $this->fail('Evidence must reject the entire ancestor');
        } catch (AncestorDeletionConflictException $exception) {
            $this->assertSame(in_array($signal, ['postponed', 'cancelled', 'submitted-reschedule']) ? Outcome::DEFER_PRODUCT : Outcome::DENY_PROTECTED, $exception->decision);
        }
        $this->assertSame($before, $this->ancestorSnapshot());
        $this->assertSame(0, $pdo->deletes);
        $this->assertSame(0, $pdo->commits);
        Storage::disk('media_local')->assertExists($key);
    }

    #[DataProvider('ancestors')]
    public function test_manifest_without_fixtures_and_withdrawal_without_matches_protect(string $kind): void
    {
        foreach (['manifest', 'withdrawal'] as $signal) {
            $f = $this->ancestorFixture($kind);
            if ($signal === 'manifest') {
                $this->manifest($this->genesis($f['category']));
            } else {
                $entry = CategoryEntry::factory()->playerEntry()->create(['category_id' => $f['category']->id]);
                $entry->update(['status' => 'withdrawn']);
                DB::table('category_entry_withdrawals')->insert(['category_entry_id' => $entry->id,
                    'actor_user_id' => User::factory()->admin()->create()->id, 'reason' => 'Withdrawal without matches',
                    'confirmed_digest' => hash('sha256', 'fixture'), 'withdrawn_at' => '2026-11-23 10:00:00']);
            }
            $before = $this->ancestorSnapshot();
            try {
                $this->deleteAncestor($f['root']);
                $this->fail('History without fixtures still protects');
            } catch (AncestorDeletionConflictException $exception) {
                $this->assertSame(Outcome::DENY_PROTECTED, $exception->decision);
            }
            $this->assertSame($before, $this->ancestorSnapshot());
        }
    }

    public static function payments(): array
    {
        $cases = [];
        foreach (['championship', 'season'] as $kind) {
            foreach (['pending', 'not_required', 'paid', 'refunded', 'failed', 'legacy_unknown', 'PAID'] as $value) {
                $cases[] = [$kind, $value];
            }
        }

        return $cases;
    }

    #[DataProvider('payments')]
    public function test_raw_payment_policy_in_championships_without_categories(string $kind, string $value): void
    {
        $championship = Championship::factory()->create();
        $root = $kind === 'season' ? $championship->season : $championship;
        $id = $this->registrationRequest($championship->id, $value);
        $before = $this->ancestorSnapshot();
        if (in_array($value, ['pending', 'not_required'], true)) {
            $this->deleteAncestor($root);
            $this->assertDatabaseMissing('championship_registration_requests', ['id' => $id]);
            $this->assertModelMissing($root);
        } else {
            try {
                $this->deleteAncestor($root);
                $this->fail('Raw payment state must defer');
            } catch (AncestorDeletionConflictException $exception) {
                $this->assertSame(Outcome::DEFER_PRODUCT, $exception->decision);
            }
            $this->assertSame($before, $this->ancestorSnapshot());
        }
    }

    #[DataProvider('ancestors')]
    public function test_deny_precedes_deferred_siblings_and_official_guards_keep_precedence(string $kind): void
    {
        $f = $this->ancestorFixture($kind);
        $this->revisionMatch($f['sibling'])->update(['status' => 'postponed']);
        $this->registrationRequest($f['championship']->id, 'paid');
        $this->insertRevision($this->revisionMatch($f['category']));
        $before = $this->ancestorSnapshot();
        try {
            $this->deleteAncestor($f['root']);
            $this->fail('DENY must precede DEFER');
        } catch (AncestorDeletionConflictException $exception) {
            $this->assertSame(Outcome::DENY_PROTECTED, $exception->decision);
        }
        $this->assertSame($before, $this->ancestorSnapshot());
        foreach (['official', 'reopened'] as $status) {
            $official = ($status === 'reopened' ? CategoryOfficialResult::factory()->reopened() : CategoryOfficialResult::factory())
                ->create(['category_id' => $f['category']->id]);
            try {
                $this->deleteAncestor($f['root']);
                $this->fail('Official guard keeps precedence');
            } catch (OfficialResultMutationBlockedException|OfficialResultHistoryDeletionBlockedException $exception) {
                $this->assertInstanceOf($status === 'official' ? OfficialResultMutationBlockedException::class : OfficialResultHistoryDeletionBlockedException::class, $exception);
            }
            // Test fixture teardown, never part of the operational deletion path.
            DB::table('category_official_results')->where('id', $official->id)->delete();
        }
    }

    public static function scopeEdges(): array
    {
        return [['championship', 'incoming'], ['season', 'outgoing'], ['season', 'winner'], ['championship', 'official-value']];
    }

    #[DataProvider('scopeEdges')]
    public function test_external_sporting_edges_abort_before_delete(string $kind, string $edge): void
    {
        $f = $this->ancestorFixture($kind);
        $own = $this->revisionMatch($f['category']);
        $foreign = $this->revisionMatch();
        match ($edge) {
            'incoming' => $foreign->update(['home_entry_id' => $own->home_entry_id]),
            'outgoing' => $own->update(['away_entry_id' => $foreign->away_entry_id]),
            'winner' => $foreign->update(['winner_entry_id' => $own->home_entry_id]),
            default => DB::table('category_official_league_rows')->insert([
                'official_result_id' => CategoryOfficialResult::factory()->create(['category_id' => $foreign->round->category_id])->id,
                'position' => 1, 'source_entry_id' => $own->home_entry_id,
                'source_player_id' => CategoryEntry::findOrFail($own->home_entry_id)->player_id, 'entry_type' => 'player', 'display_name_snapshot' => 'Fixture',
                'played' => 0, 'wins' => 0, 'losses' => 0, 'points' => 0, 'games_for' => 0, 'games_against' => 0, 'games_diff' => 0,
            ]),
        };
        $before = $this->ancestorSnapshot();
        try {
            $this->deleteAncestor($f['root']);
            $this->fail('Foreign edge must abort');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame('rolled_back', $exception->outcome);
            $this->assertInstanceOf(CompetitionScopeIntegrityException::class, $exception->getPrevious());
        }
        $this->assertSame($before, $this->ancestorSnapshot());
    }

    public static function scopeMismatches(): array
    {
        return [['championship', 'category'], ['season', 'category'], ['season', 'championship']];
    }

    #[DataProvider('scopeMismatches')]
    public function test_scope_mismatch_fails_closed_and_stale_relationships_are_not_authority(string $kind, string $mismatch): void
    {
        $f = $this->ancestorFixture($kind);
        $f['root']->load($kind === 'season' ? 'championships.categories' : 'categories');
        app(OfficialResultProtectedDeletionService::class)->deleteCategory($f['sibling']);
        $before = $this->ancestorSnapshot();
        $pdo = new AncestorDeletionFaultPdo;
        $injected = false;
        $pdo->afterStatement = static function ($sql, $pinned) use (&$injected, $f, $mismatch): void {
            if (! $injected && str_contains($sql, 'from `seasons` limit 0')) {
                $injected = true;
                // Impossible operational interleaving, deliberately injected on
                // the same PDO to exercise the mandatory two-set comparison.
                if ($mismatch === 'category') {
                    $pinned->exec('INSERT INTO categories (championship_id,name,slug,gender,status) VALUES ('.$f['championship']->id.",'Injected','injected','mixed','pending')");
                } else {
                    $pinned->exec('INSERT INTO championships (season_id,name,slug,type,status) VALUES ('.$f['season']->id.",'Injected','injected','singles','pending')");
                }
            }
        };
        try {
            $this->withAncestorPdo($pdo, fn () => $this->deleteAncestor($f['root']));
            $this->fail('Mismatch must abort');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame('rolled_back', $exception->outcome);
            $this->assertInstanceOf(CompetitionScopeIntegrityException::class, $exception->getPrevious());
        }
        $this->assertTrue($injected);
        $this->assertSame(0, $pdo->deletes);
        $this->assertSame($before, $this->ancestorSnapshot());
        $this->deleteAncestor($f['root']);
        $this->assertModelMissing($f['root']);
    }

    #[DataProvider('ancestors')]
    public function test_empty_roots_and_missing_root_rechecks(string $kind): void
    {
        $root = $kind === 'season' ? Season::factory()->create() : Championship::factory()->create();
        $this->deleteAncestor($root);
        try {
            $this->deleteAncestor($root);
            $this->fail('Stale bound root must be missing');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame($root::class, $exception->getModel());
            $this->assertSame([$root->id], $exception->getIds());
        }
    }

    public static function realWriters(): array
    {
        return [['championship', 'report'], ['season', 'reset'], ['season', 'withdrawal'], ['championship', 'validated-reschedule']];
    }

    #[DataProvider('realWriters')]
    public function test_real_stage2_writers_leave_history_that_blocks_ancestor_deletion(string $kind, string $operation): void
    {
        $f = $this->writerFixture();
        if ($operation === 'report') {
            app(MatchResultReportService::class)->submitReport($f['match'], $f['players'][0]->user, 10, 0, confirmed: true);
        } elseif ($operation === 'withdrawal') {
            $this->withdraw($this->withdrawalPayload($f));
        } elseif ($operation === 'validated-reschedule') {
            $service = app(MatchRescheduleRequestService::class);
            $service->submitRequest($f['match'], $f['players'][0]->user, '2027-07-03', '18:00', $f['venue']->id);
            $service->confirmRequest($f['match'], $f['players'][1]->user);
        } else {
            foreach ([['validated', 10, 0], ['scheduled', null, null]] as [$status, $home, $away]) {
                app(MatchResultService::class)->updateFromAdmin($f['match'], $f['category']->id, CarbonImmutable::parse('2027-07-02 17:00:00'),
                    $f['venue']->id, $status, $home, $away, $f['admin'], AdministrativeMatchPrecondition::for($f['match']));
            }
        }
        $before = $this->ancestorSnapshot();
        try {
            $this->deleteAncestor($kind === 'season' ? $f['category']->championship->season : $f['category']->championship);
            $this->fail('Real history must survive');
        } catch (AncestorDeletionConflictException $exception) {
            $this->assertSame(Outcome::DENY_PROTECTED, $exception->decision);
        }
        $this->assertSame($before, $this->ancestorSnapshot());
    }

    private function withAncestorPdo(AncestorDeletionFaultPdo $pdo, callable $operation): mixed
    {
        $connection = DB::connection();
        $original = $connection->getPdo();
        $connection->setPdo($pdo)->setReadPdo($pdo);
        try {
            return $operation();
        } finally {
            $connection->setPdo($original)->setReadPdo($original);
            if ($pdo->inTransaction()) {
                $pdo->beforeRollback = null;
                $pdo->rollBack();
            }
        }
    }
}
