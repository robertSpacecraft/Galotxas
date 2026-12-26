<?php

namespace Tests\Feature;

use App\Exceptions\CategoryDeletionConflictException;
use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\OfficialResultHistoryDeletionBlockedException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\CategoryOfficialResult;
use App\Models\CategoryRegistration;
use App\Models\Player;
use App\Models\Team;
use App\Models\User;
use App\Models\Venue;
use App\Services\CompetitionHistory\CompetitiveHistoryOutcome;
use App\Services\MatchRescheduleRequestService;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use App\Services\Media\MediaObjectKeyGenerator;
use App\Services\Media\MediaPurpose;
use App\Services\OfficialResultProtectedDeletionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\StatementPrepared;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesLeagueProvenanceFixtures;
use Tests\Concerns\CreatesResultRevisionFixtures;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\CategoryDeletionFaultPdo;
use Tests\TestCase;

class CategoryProtectedDeletionTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesLeagueProvenanceFixtures;
    use CreatesResultRevisionFixtures;
    use CreatesWithdrawalWriterFixtures;
    use DatabaseTruncation;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('media.disk', 'media_local');
        Storage::fake('media_local');
    }

    public function test_real_delete_applies_p1_p2_and_preserves_surviving_fk_rows(): void
    {
        $category = Category::factory()->create();
        $other = Category::factory()->create();
        $registration = CategoryRegistration::factory()->create(['category_id' => $category->id]);
        $team = Team::factory()->create(['category_id' => $category->id]);
        $member = Player::factory()->create();
        DB::table('team_members')->insert(['team_id' => $team->id, 'player_id' => $member->id]);
        $entry = CategoryEntry::factory()->teamEntry()->create(['category_id' => $category->id, 'team_id' => $team->id]);
        $match = $this->revisionMatch($category);
        $cup = $this->revisionMatch($category);
        $cup->round->update(['type' => 'cup', 'phase' => 'cup', 'stage' => 'final']);
        $genesis = $this->genesis($category);
        $suggestion = DB::table('championship_registration_requests')->insertGetId([
            'championship_id' => $other->championship_id, 'suggested_category_id' => $category->id,
            'user_id' => User::factory()->create()->id, 'player_id' => Player::factory()->create()->id,
            'payment_status' => 'legacy_unknown',
        ]);
        $paymentBefore = DB::table('championship_registration_requests')->find($suggestion);
        $key = $this->cover($category);
        $observer = $this->observer();
        $this->assertSame(0, DB::transactionLevel());
        app(OfficialResultProtectedDeletionService::class)->deleteCategory($category);
        foreach (['categories' => $category->id, 'category_registrations' => $registration->id,
            'category_entries' => $entry->id, 'rounds' => $match->round_id,
            'game_matches' => $match->id, 'league_category_geneses' => $genesis['id']] as $table => $id) {
            $this->assertSame(0, $this->countObserved($observer, $table, $id), $table);
        }
        $this->assertNull($observer->query('SELECT category_id FROM teams WHERE id='.(int) $team->id)->fetchColumn());
        $this->assertSame(1, (int) $observer->query('SELECT COUNT(*) FROM team_members WHERE team_id='.(int) $team->id)->fetchColumn());
        $this->assertSame(1, $this->countObserved($observer, 'players', $member->id));
        $paymentAfter = DB::table('championship_registration_requests')->find($suggestion);
        $paymentBefore->suggested_category_id = null;
        $this->assertEquals($paymentBefore, $paymentAfter);
        $this->assertSame(1, $this->countObserved($observer, 'categories', $other->id));
        Storage::disk('media_local')->assertMissing($key);
        $this->assertSame(0, $this->countObserved($observer, 'game_matches', $cup->id));
    }

    public function test_manifest_without_any_fixture_still_protects_the_category(): void
    {
        $category = Category::factory()->create();
        $this->manifest($this->genesis($category));
        $observer = $this->observer();
        $before = $this->snapshot($observer);
        try {
            app(OfficialResultProtectedDeletionService::class)->deleteCategory($category);
            $this->fail('A manifest is protected without played or generated matches');
        } catch (CategoryDeletionConflictException $exception) {
            $this->assertSame(CompetitiveHistoryOutcome::DENY_PROTECTED, $exception->decision);
        }
        $this->assertSame($before, $this->snapshot($observer));
    }

    #[DataProvider('realWriters')]
    public function test_real_stage2_and_withdrawal_evidence_survives_direct_deletion_attempts(string $writer): void
    {
        $f = $this->writerFixture();
        if ($writer === 'report') {
            app(MatchResultReportService::class)->submitReport($f['match'], $f['players'][0]->user, 10, 0, confirmed: true);
        } elseif ($writer === 'withdrawal') {
            $this->withdraw($this->withdrawalPayload($f));
        } elseif ($writer === 'request') {
            app(MatchRescheduleRequestService::class)->submitRequest($f['match'], $f['players'][0]->user, '2027-07-03', '17:00', $f['venue']->id);
        } else {
            $service = app(MatchResultService::class);
            foreach ([['validated', 10, 0], ['scheduled', null, null]] as [$status, $home, $away]) {
                $service->updateFromAdmin($f['match'], $f['category']->id, CarbonImmutable::parse('2027-07-02 17:00:00'),
                    $f['venue']->id, $status, $home, $away, $f['admin'], AdministrativeMatchPrecondition::for($f['match']));
            }
            $this->assertNull($f['match']->fresh()->home_score);
            $this->assertSame(2, DB::table('game_match_result_revisions')->count());
        }
        $observer = $this->observer();
        $before = $this->snapshot($observer);
        try {
            app(OfficialResultProtectedDeletionService::class)->deleteCategory($f['category']);
            $this->fail('Real writer evidence must survive');
        } catch (CategoryDeletionConflictException $exception) {
            $this->assertSame($writer === 'request' ? CompetitiveHistoryOutcome::DEFER_PRODUCT : CompetitiveHistoryOutcome::DENY_PROTECTED, $exception->decision);
        }
        $this->assertSame($before, $this->snapshot($observer));
    }

    public static function realWriters(): array
    {
        return [['report'], ['withdrawal'], ['request'], ['reset']];
    }

    public function test_actual_delete_is_in_exclusive_read_committed_root_and_media_waits_for_ack(): void
    {
        $category = Category::factory()->create();
        $key = $this->cover($category);
        $observer = $this->observer();
        $pdo = new CategoryDeletionFaultPdo;
        $original = DB::connection()->getPdo();
        $probe = User::factory()->create(['name' => 'Before external COMMIT']);
        $pdo->afterDelete = function ($pinned) use ($observer, $category, $key, $probe): void {
            // @@tx_isolation is only the session DEFAULT. Demonstrate the
            // actual unit's RC visibility without taking another domain lock.
            $sql = 'SELECT name FROM users WHERE id='.(int) $probe->id;
            $this->assertSame('Before external COMMIT', $pinned->query($sql)->fetchColumn());
            $observer->exec("UPDATE users SET name='After external COMMIT' WHERE id=".(int) $probe->id);
            $this->assertSame('After external COMMIT', $pinned->query($sql)->fetchColumn());
            $this->assertTrue($pinned->inTransaction());
            $this->assertSame(1, DB::transactionLevel());
            $this->assertSame(1, $this->countObserved($observer, 'categories', $category->id));
            Storage::disk('media_local')->assertExists($key);
        };
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        try {
            app(OfficialResultProtectedDeletionService::class)->deleteCategory($category);
        } finally {
            DB::connection()->setPdo($original)->setReadPdo($original);
        }
        $this->assertSame(1, $pdo->deletes);
        $this->assertSame(1, $pdo->commits);
        $this->assertSame(0, $pdo->rollbacks);
        $this->assertSame(0, $this->countObserved($observer, 'categories', $category->id));
        Storage::disk('media_local')->assertMissing($key);
    }

    #[DataProvider('signals')]
    public function test_real_service_denies_or_defers_without_changing_database_or_media(string $signal, string $decision): void
    {
        $match = $this->revisionMatch();
        $category = $match->round->category;
        $key = $this->cover($category);
        match ($signal) {
            'score' => $match->update(['home_score' => 0]),
            'played' => $match->update(['status' => 'validated']),
            'revision' => $this->insertRevision($match),
            'reset_revision' => $this->insertRevision($match, ['event_kind' => 'admin_reset_result']),
            'report' => DB::table('match_result_reports')->insert([
                'game_match_id' => $match->id, 'user_id' => User::factory()->create()->id,
                'player_id' => Player::factory()->create()->id, 'side' => 'home',
                'home_score' => 10, 'away_score' => 0, 'status' => 'submitted',
            ]),
            'withdrawal' => $this->withdrawalEvidence($match),
            'withdrawn' => DB::table('category_entries')->where('id', $match->home_entry_id)->update(['status' => 'withdrawn']),
            'manifest' => $this->manifest($this->genesis($category)),
            'observation' => $this->observation($this->genesis($category)),
            'official' => CategoryOfficialResult::factory()->create(['category_id' => $category->id]),
            'reopened' => CategoryOfficialResult::factory()->reopened()->create(['category_id' => $category->id]),
            'DE-1-postponed' => $match->update(['status' => 'postponed']),
            'DE-1-cancelled' => $match->update(['status' => 'cancelled']),
            'DR-1', 'reschedule-validated' => DB::table('match_reschedule_requests')->insert([
                'game_match_id' => $match->id, 'user_id' => User::factory()->create()->id,
                'player_id' => Player::factory()->create()->id, 'side' => 'home',
                'requested_scheduled_date' => '2027-07-03 17:00:00', 'requested_venue_id' => Venue::factory()->create()->id,
                'status' => $signal === 'DR-1' ? 'submitted' : 'validated',
            ]),
            'protected-before-deferred' => [$match->update(['status' => 'postponed']), $this->insertRevision($match)],
        };
        $observer = $this->observer();
        $before = $this->snapshot($observer);
        try {
            app(OfficialResultProtectedDeletionService::class)->deleteCategory($category);
            $this->fail('Historical/deferred evidence must reject the real DELETE');
        } catch (CategoryDeletionConflictException|OfficialResultMutationBlockedException|OfficialResultHistoryDeletionBlockedException $exception) {
            if ($exception instanceof CategoryDeletionConflictException) {
                $this->assertSame(CompetitiveHistoryOutcome::from($decision), $exception->decision);
            } else {
                $this->assertSame($signal === 'official' ? OfficialResultMutationBlockedException::class : OfficialResultHistoryDeletionBlockedException::class, $exception::class);
            }
        }
        $this->assertSame($before, $this->snapshot($observer));
        Storage::disk('media_local')->assertExists($key);
        $this->assertSame([$key], Storage::disk('media_local')->allFiles());
    }

    public static function signals(): array
    {
        $cases = [];
        foreach (['score', 'played', 'revision', 'reset_revision', 'report', 'withdrawal', 'withdrawn',
            'manifest', 'observation', 'official', 'reopened', 'reschedule-validated', 'protected-before-deferred'] as $signal) {
            $cases[$signal] = [$signal, 'DENY_PROTECTED'];
        }
        foreach (['DE-1-postponed', 'DE-1-cancelled', 'DR-1'] as $signal) {
            $cases[$signal] = [$signal, 'DEFER_PRODUCT'];
        }

        return $cases;
    }

    #[DataProvider('crossReferences')]
    public function test_incoming_fk_cascade_or_set_null_cannot_destroy_another_category(string $column): void
    {
        $own = $this->revisionMatch();
        $foreign = $this->revisionMatch();
        $foreign->update([$column => $own->home_entry_id]);
        $before = $this->snapshot($this->observer());
        try {
            app(OfficialResultProtectedDeletionService::class)->deleteCategory($own->round->category);
            $this->fail('Cross-category integrity must fail closed');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame('rolled_back', $exception->outcome);
            $this->assertInstanceOf(CompetitionScopeIntegrityException::class, $exception->getPrevious());
        }
        $this->assertSame($before, $this->snapshot($this->observer()));
    }

    public static function crossReferences(): array
    {
        return [['home_entry_id'], ['away_entry_id'], ['winner_entry_id']];
    }

    #[DataProvider('faults')]
    public function test_real_delete_and_media_follow_authoritative_outcome_under_injected_faults(string $fault, string $outcome, bool $deleted): void
    {
        $category = Category::factory()->create();
        $key = $this->cover($category);
        $observer = $this->observer();
        $pdo = new CategoryDeletionFaultPdo;
        $original = DB::connection()->getPdo();
        $failure = new RuntimeException('secret SQLSTATE internal_table private_constraint');
        if ($fault === 'after-delete') {
            $pdo->afterDelete = static fn () => throw $failure;
        } elseif ($fault === 'before-commit') {
            $pdo->beforeCommit = static fn () => throw $failure;
        } elseif ($fault === 'lost-ack') {
            $pdo->afterCommit = static fn () => throw $failure;
        } elseif ($fault === 'rollback-failure') {
            $pdo->afterDelete = static fn () => throw $failure;
            $pdo->beforeRollback = static fn () => throw new RuntimeException('rollback unavailable');
        }
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        try {
            app(OfficialResultProtectedDeletionService::class)->deleteCategory($category);
            $this->fail('Expected controlled transaction failure');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame($outcome, $exception->outcome);
            $causes = [];
            for ($cause = $exception; $cause; $cause = $cause->getPrevious()) {
                $causes[] = $cause;
            }
            $this->assertContains($failure, $causes);
            $this->assertSame($fault === 'rollback-failure', $exception->rollbackFailure !== null);
            $this->assertSame($deleted ? 0 : 1, $this->countObserved($observer, 'categories', $category->id));
            Storage::disk('media_local')->assertExists($key); // No ACK => no media cleanup.
            fwrite(STDERR, "\nC1.1-B real DELETE + injected fault: {$fault}, outcome={$outcome}, observed_deleted=".(int) $deleted."\n");
        } finally {
            $pdo->beforeRollback = null;
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            DB::connection()->setPdo($original)->setReadPdo($original);
        }
        $this->assertSame(1, $pdo->deletes);
        $this->assertSame($fault === 'after-delete' || $fault === 'rollback-failure' ? 0 : 1, $pdo->commits);
        $next = Category::factory()->create();
        app(OfficialResultProtectedDeletionService::class)->deleteCategory($next);
        $this->assertSame(0, $this->countObserved($observer, 'categories', $next->id));
    }

    public static function faults(): array
    {
        return [['after-delete', 'rolled_back', false], ['before-commit', 'rolled_back', false],
            ['lost-ack', 'commit_uncertain', true], ['rollback-failure', 'rollback_unconfirmed', false]];
    }

    public function test_real_1205_on_category_mutex_rolls_back_and_retains_media(): void
    {
        $category = Category::factory()->create();
        $key = $this->cover($category);
        $blocker = $this->observer();
        $blocker->beginTransaction();
        $blocker->query('SELECT id FROM categories WHERE id='.(int) $category->id.' FOR UPDATE');
        DB::statement('SET SESSION innodb_lock_wait_timeout=1');
        try {
            app(OfficialResultProtectedDeletionService::class)->deleteCategory($category);
            $this->fail('Expected real InnoDB lock timeout');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame('rolled_back', $exception->outcome);
            $this->assertSame(1205, $exception->databaseError);
            $this->assertSame('e6_connection', $exception->databaseErrorSource);
            $this->assertSame(1, $this->countObserved($this->observer(), 'categories', $category->id));
            Storage::disk('media_local')->assertExists($key);
        } finally {
            $blocker->rollBack();
            DB::statement('SET SESSION innodb_lock_wait_timeout=50');
        }
    }

    public function test_stale_bound_category_yields_model_not_found_and_no_other_delete(): void
    {
        $category = Category::factory()->create();
        $other = Category::factory()->create();
        DB::table('categories')->where('id', $category->id)->delete();
        try {
            app(OfficialResultProtectedDeletionService::class)->deleteCategory($category);
            $this->fail('Expected authoritative not found');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(Category::class, $exception->getModel());
        }
        $this->assertSame(1, $this->countObserved($this->observer(), 'categories', $other->id));
    }

    #[DataProvider('unsafeHooks')]
    public function test_unreviewed_execution_hooks_are_rejected_before_the_destructive_unit(string $hook): void
    {
        $category = Category::factory()->create();
        $connection = DB::connection();
        $dispatcher = $connection->getEventDispatcher();
        $copy = clone $dispatcher;
        $calls = 0;
        $listener = function () use (&$calls): void {
            $calls++;
        };
        if ($hook === 'query-hook') {
            $connection->beforeExecuting($listener);
        } elseif ($hook === 'begin-hook') {
            $connection->beforeStartingTransaction($listener);
        } else {
            $copy->listen($hook, $listener);
            $connection->setEventDispatcher($copy);
        }
        try {
            app(OfficialResultProtectedDeletionService::class)->deleteCategory($category);
            $this->fail('Unreviewed hook was accepted');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame('not_started', $exception->outcome);
            $this->assertSame(0, $calls);
            $this->assertSame(1, $this->countObserved($this->observer(), 'categories', $category->id));
        } finally {
            $connection->setEventDispatcher($dispatcher);
            (function (): void {
                $this->beforeStartingTransaction = $this->beforeExecutingCallbacks = [];
            })->call($connection);
        }
    }

    public static function unsafeHooks(): array
    {
        return [[StatementPrepared::class], [TransactionCommitting::class], ['query-hook'], ['begin-hook']];
    }

    private function cover(Category $category): string
    {
        $key = app(MediaObjectKeyGenerator::class)->generate(MediaPurpose::Banner, 'png');
        Storage::disk('media_local')->put($key, 'existing-cover');
        $category->update(['image_path' => $key]);

        return $key;
    }

    private function observer(): PDO
    {
        return new PDO('mysql:host=test-db;dbname=galotxas_testing', 'galotxas_test', 'galotxas_test', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function countObserved(PDO $observer, string $table, int $id): int
    {
        return (int) $observer->query("SELECT COUNT(*) FROM `{$table}` WHERE id=".$id)->fetchColumn();
    }

    private function snapshot(PDO $observer): array
    {
        $result = [];
        foreach ($observer->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $rows = $observer->query("SELECT * FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
            $rows = array_map(static fn ($row) => json_encode($row, JSON_THROW_ON_ERROR), $rows);
            sort($rows);
            $result[$table] = $rows;
        }

        return $result;
    }
}
