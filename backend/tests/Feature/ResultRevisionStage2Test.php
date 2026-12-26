<?php

namespace Tests\Feature;

use App\Exceptions\CategoryEntryIntegrityException;
use App\Exceptions\MatchParticipantTransactionInvalidatedException;
use App\Exceptions\ResultRevisionIntegrityException;
use App\Exceptions\StaleMatchWritePreconditionException;
use App\Models\CategoryEntryWithdrawal;
use App\Models\CategoryEntryWithdrawalMatch;
use App\Models\GameMatch;
use App\Models\User;
use App\Services\CategoryEntryWithdrawalService;
use App\Services\GameMatchResultRevisionWriter;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\LegacyResultFlow;
use Tests\TestCase;

class ResultRevisionStage2Test extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesWithdrawalWriterFixtures;
    use DatabaseTruncation;

    private function edit(array $f, string $status, ?int $home = null, ?int $away = null, ?string $token = null): GameMatch
    {
        return app(MatchResultService::class)->updateFromAdmin($f['match'], $f['category']->id,
            CarbonImmutable::parse('2027-07-02 17:00:00'), $f['venue']->id, $status, $home, $away, $f['admin'],
            $token ?? AdministrativeMatchPrecondition::for($f['match']));
    }

    public function test_all_administrative_events_and_aba_and_calendar_attribution(): void
    {
        $f = $this->writerFixture();
        $initial = AdministrativeMatchPrecondition::for($f['match']);
        $this->edit($f, 'validated', 10, 0, $initial);
        $other = User::factory()->admin()->create();
        $originalSubmitter = $f['match']->fresh()->submitted_by;
        // An explicit validation on an already validated result is attribution.
        app(MatchResultService::class)->validateExistingResult($f['match'], $other, AdministrativeMatchPrecondition::for($f['match']));
        $attribution = $f['match']->fresh()->validated_by;
        app(MatchResultService::class)->updateFromAdmin($f['match'], $f['category']->id,
            CarbonImmutable::parse('2027-07-02 18:00:00'), $f['venue']->id, 'validated', 10, 0, $f['admin'], AdministrativeMatchPrecondition::for($f['match']));
        $this->assertSame($attribution, $f['match']->fresh()->validated_by);
        $this->assertSame($originalSubmitter, $f['match']->fresh()->submitted_by);
        $this->edit($f, 'validated', 10, 1);
        $this->edit($f, 'scheduled');
        $this->edit($f, 'postponed');
        $this->edit($f, 'scheduled');
        $this->assertSame(['admin_set_result', 'admin_attribution_changed', 'admin_correct_result', 'admin_reset_result', 'admin_status_changed', 'admin_status_changed'], DB::table('game_match_result_revisions')->orderBy('revision_sequence')->pluck('event_kind')->all());
        $this->expectException(StaleMatchWritePreconditionException::class);
        $this->edit($f, 'validated', 10, 0, $initial);
    }

    public function test_validation_derives_winner_and_conflict_has_its_own_event(): void
    {
        $f = $this->writerFixture();
        $f['match']->update(['status' => 'submitted', 'home_score' => 10, 'away_score' => 0]);
        app(MatchResultService::class)->validateExistingResult($f['match'], $f['admin'], AdministrativeMatchPrecondition::for($f['match']));
        $this->assertSame('admin_validate_result', DB::table('game_match_result_revisions')->value('event_kind'));
        $f['match']->update(['scheduled_date' => '2027-07-02 18:00:00']);
        $g = $this->writerFixture();
        $g['match']->update(['status' => 'under_review']);
        app(MatchResultService::class)->resolveConflict($g['match'], 10, 0, $g['admin'], AdministrativeMatchPrecondition::for($g['match']));
        $this->assertDatabaseHas('game_match_result_revisions', ['game_match_id' => $g['match']->id, 'event_kind' => 'conflict_resolved']);
    }

    #[DataProvider('invalidTokens')]
    public function test_missing_and_malformed_tokens_are_422_for_every_administrative_endpoint(?string $token): void
    {
        $f = $this->writerFixture();
        $f['match']->update(['status' => 'submitted', 'home_score' => 10, 'away_score' => 0]);
        $payload = ['home_score' => 10, 'away_score' => 0];
        if ($token !== null) {
            $payload['write_precondition'] = $token;
        }
        foreach (['validate-result', 'resolve-conflict'] as $action) {
            $this->actingAs($f['admin'])->postJson('/api/v1/admin/matches/'.$f['match']->id.'/'.$action, $payload)
                ->assertUnprocessable()->assertJsonValidationErrors('write_precondition');
        }
        $this->actingAs($f['admin'])->patchJson(route('admin.categories.matches.update', [$f['category'], $f['match']]), [
            ...$payload, 'scheduled_date' => '2027-07-02', 'scheduled_time' => '17:00', 'venue_id' => $f['venue']->id, 'status' => 'validated',
        ])->assertUnprocessable()->assertJsonValidationErrors('write_precondition');
        $this->assertDatabaseCount('game_match_result_revisions', 0);
    }

    public static function invalidTokens(): array
    {
        return [[null], [''], ['gmrs1.'.str_repeat('A', 64)], ['gmrs2.'.str_repeat('a', 64)], ['gmrs1.'.str_repeat('a', 64)."\n"]];
    }

    public function test_get_token_and_stale_api_conflict_after_participant_report(): void
    {
        $f = $this->writerFixture();
        LegacyResultFlow::pending($f['match'], $f['players'][0]->user, 10, 0);
        $response = $this->actingAs($f['admin'])->getJson('/api/v1/admin/matches/'.$f['match']->id.'/conflict')->assertOk();
        $token = $response->json('data.match.write_precondition');
        $this->assertMatchesRegularExpression('/^gmrs1\.[0-9a-f]{64}$/D', $token);
        app(MatchResultReportService::class)->submitReport($f['match'], $f['players'][1]->user, 10, 0);
        $this->actingAs($f['admin'])->postJson('/api/v1/admin/matches/'.$f['match']->id.'/validate-result', ['write_precondition' => $token])
            ->assertConflict()->assertJsonPath('data', null);
        $this->assertDatabaseCount('game_match_result_revisions', 2);
    }

    public function test_exclusive_root_rejects_both_rr_and_rc_without_touching_caller(): void
    {
        $f = $this->writerFixture();
        $token = AdministrativeMatchPrecondition::for($f['match']);
        foreach (['READ COMMITTED', 'REPEATABLE READ'] as $isolation) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL '.$isolation);
            DB::beginTransaction();
            try {
                $this->edit($f, 'scheduled', token: $token);
                $this->fail('Ambient must be rejected');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('raíz', $exception->getMessage());
                $this->assertSame(1, DB::transactionLevel());
            } finally {
                DB::rollBack();
            }
        }
        $this->assertDatabaseCount('game_match_result_revisions', 0);
    }

    public function test_withdrawal_retry_is_exact_and_partial_instrumentation_is_rejected(): void
    {
        $f = $this->writerFixture();
        $payload = $this->withdrawalPayload($f);
        $this->withdraw($payload);
        $this->withdraw($payload);
        $this->assertDatabaseCount('game_match_result_revisions', 1);
        $row = DB::table('game_match_result_revisions')->first();
        $this->assertSame('withdrawal_not_played', $row->event_kind);
        $this->assertSame('legacy_unproven', $row->generation_context);
        DB::table('game_match_result_revisions')->where('id', $row->id)->update(['revision_digest' => str_repeat('f', 64)]);
        $this->expectException(ResultRevisionIntegrityException::class);
        $this->withdraw($payload);
    }

    /**
     * H02 (G0.5b-FIX): an ordinary cancellation of the withdrawing entry, with
     * no accredited withdrawal cause, blocks the whole withdrawal. Neither the
     * explicit legacy annulment nor the genuine result is partially written.
     */
    public function test_withdrawal_with_an_ordinary_cancellation_is_blocked_without_partial_writes(): void
    {
        [$f, $ordinary, $genuine] = $this->legacyAnnulmentFixture('cancelled');
        $payload = $this->withdrawalPayload($f, [$f['match']->id]);
        $preview = app(CategoryEntryWithdrawalService::class)->preview($f['category']->id, $f['entries'][0]->id, legacyAnnulledIds: [$f['match']->id]);
        $this->assertFalse($preview['eligible']);
        $this->assertSame([[$ordinary->id, 'ordinary_cancellation']],
            array_map(fn (array $row): array => [$row['id'], $row['reason']], $preview['blocked']));
        $this->assertSame([], $preview['cancelled'], 'Una cancelación sin causa acreditada no se trata como causada.');

        $before = $this->withdrawalSnapshot();
        foreach ([1, 2] as $attempt) {
            try {
                $this->withdraw($payload);
                $this->fail('La retirada no debe confirmarse con una cancelación ordinaria (intento '.$attempt.').');
            } catch (CategoryEntryIntegrityException $exception) {
                $this->assertSame('Hay partidos bloqueados que deben resolverse antes de retirar la entrada.', $exception->getMessage());
            }
            $this->assertSame($before, $this->withdrawalSnapshot(), 'Sin escrituras parciales (intento '.$attempt.').');
        }
        $this->assertSame('cancelled', $ordinary->fresh()->status->value);
        $this->assertSame(10, $genuine->fresh()->home_score);
        $this->assertSame('validated', $f['match']->fresh()->status->value);
        $this->assertSame('approved', $f['entries'][0]->fresh()->status);
    }

    /**
     * The cancellation left by a legitimate earlier withdrawal of the rival is
     * preserved; the explicit legacy annulment writes exactly one revision;
     * the genuine result stays intact; the retry is idempotent.
     */
    public function test_withdrawal_legacy_annulment_preserves_genuine_results_and_a_cancellation_caused_by_a_prior_withdrawal(): void
    {
        [$f, $caused, $genuine] = $this->legacyAnnulmentFixture('scheduled');
        $genuineAttributes = $genuine->fresh()->getAttributes();
        $rival = $this->withdrawalPayload($f);
        $rival['entryId'] = $f['entries'][2]->id;
        $rivalPreview = app(CategoryEntryWithdrawalService::class)->preview($f['category']->id, $f['entries'][2]->id);
        $this->assertSame([$caused->id], array_column($rivalPreview['proposed_not_played'], 'id'));
        $rival['expectedDigest'] = $rivalPreview['digest'];
        $rival['confirmedNotPlayedIds'] = [$caused->id];
        $this->withdraw($rival);
        $rivalWithdrawal = CategoryEntryWithdrawal::query()->where('category_entry_id', $f['entries'][2]->id)->sole();
        $this->assertSame('cancelled', $caused->fresh()->status->value);
        $causedRevisions = $this->revisions($caused->id);

        $payload = $this->withdrawalPayload($f, [$f['match']->id]);
        $preview = app(CategoryEntryWithdrawalService::class)->preview($f['category']->id, $f['entries'][0]->id, legacyAnnulledIds: [$f['match']->id]);
        $this->assertTrue($preview['eligible'], json_encode($preview['blocked']));
        $this->assertSame([$caused->id], array_column($preview['cancelled'], 'id'), 'La cancelación causada por la retirada anterior se conserva.');
        $this->assertSame([$f['match']->id], array_column($preview['proposed_legacy_annulled'], 'id'));
        $this->assertSame([], $preview['proposed_not_played']);

        $this->withdraw($payload);
        $after = $this->withdrawalSnapshot();
        $this->withdraw($payload);
        $this->assertSame($after, $this->withdrawalSnapshot(), 'El reintento exacto es idempotente.');

        $annulled = $this->revisions($f['match']->id);
        $this->assertCount(1, $annulled);
        $this->assertSame('withdrawal_legacy_annulled', $annulled[0]['event_kind']);
        $before = json_decode($annulled[0]['before_state_payload'], true);
        $this->assertSame(0, $before['away_score']);
        $this->assertSame($f['admin']->id, $before['validated_by']);
        $withdrawal = CategoryEntryWithdrawal::query()->where('category_entry_id', $f['entries'][0]->id)->sole();
        $this->assertSame([[$f['match']->id, 'legacy_annulled']], DB::table('category_entry_withdrawal_matches')
            ->where('withdrawal_id', $withdrawal->id)->get()->map(fn ($row): array => [$row->game_match_id, $row->action])->all());

        $this->assertSame('cancelled', $caused->fresh()->status->value);
        $this->assertSame($causedRevisions, $this->revisions($caused->id));
        $this->assertSame([$rivalWithdrawal->id], DB::table('category_entry_withdrawal_matches')->where('game_match_id', $caused->id)->pluck('withdrawal_id')->all());
        $this->assertSame($genuineAttributes, $genuine->fresh()->getAttributes());
        $this->assertSame([], $this->revisions($genuine->id));
    }

    /** @return array{0: array, 1: GameMatch, 2: GameMatch} */
    private function legacyAnnulmentFixture(string $rivalMatchStatus): array
    {
        $f = $this->writerFixture();
        $f['match']->update(['status' => 'validated', 'home_score' => 10, 'away_score' => 0,
            'winner_entry_id' => $f['entries'][0]->id, 'submitted_by' => $f['admin']->id, 'validated_by' => $f['admin']->id]);
        $rivalMatch = GameMatch::factory()->create(['round_id' => $f['match']->round_id,
            'home_entry_id' => $f['entries'][0]->id, 'away_entry_id' => $f['entries'][2]->id, 'status' => $rivalMatchStatus, 'scheduled_date' => null, 'venue_id' => null]);
        $genuine = GameMatch::factory()->create(['round_id' => $f['match']->round_id,
            'home_entry_id' => $f['entries'][0]->id, 'away_entry_id' => $f['entries'][3]->id, 'status' => 'validated',
            'home_score' => 10, 'away_score' => 0, 'winner_entry_id' => $f['entries'][0]->id,
            'scheduled_date' => null, 'venue_id' => null]);

        return [$f, $rivalMatch, $genuine];
    }

    private function revisions(int $matchId): array
    {
        return DB::table('game_match_result_revisions')->where('game_match_id', $matchId)->orderBy('revision_sequence')->get()
            ->map(fn ($row): array => (array) $row)->all();
    }

    private function withdrawalSnapshot(): array
    {
        return $this->writerSnapshot() + collect(['game_match_result_revisions' => 'id', 'category_entry_withdrawal_observations' => 'id',
            'category_entry_withdrawal_confirmation_versions' => 'withdrawal_id', 'league_category_geneses' => 'id', 'league_generation_manifests' => 'id'])
            ->map(fn (string $order, string $table): array => DB::table($table)->orderBy($order)->get()->map(fn ($row): array => (array) $row)->all())
            ->all();
    }

    public function test_old_withdrawal_retry_returns_original_without_fabricating_revisions(): void
    {
        $f = $this->writerFixture();
        $payload = $this->withdrawalPayload($f);
        $old = CategoryEntryWithdrawal::create([
            'category_entry_id' => $f['entries'][0]->id, 'actor_user_id' => $f['admin']->id,
            'reason' => $payload['reason'], 'affected_player_id' => null,
            'confirmed_digest' => $payload['expectedDigest'], 'withdrawn_at' => now(),
        ]);
        CategoryEntryWithdrawalMatch::create([
            'withdrawal_id' => $old->id, 'game_match_id' => $f['match']->id, 'action' => 'not_played',
            'previous_status' => 'scheduled',
        ]);
        $f['entries'][0]->update(['status' => 'withdrawn']);
        $f['match']->update(['status' => 'cancelled']);
        $this->withdraw($payload + ['confirmationVersion' => 2]);
        $this->assertDatabaseCount('game_match_result_revisions', 0);
        $this->assertDatabaseCount('category_entry_withdrawals', 1);
        $this->assertDatabaseHas('category_entry_withdrawals', ['id' => $old->id, 'confirmed_digest' => $payload['expectedDigest']]);
    }

    public function test_instrumented_withdrawal_retry_rejects_a_missing_causal_revision(): void
    {
        $f = $this->writerFixture();
        $second = GameMatch::factory()->create(['round_id' => $f['match']->round_id,
            'home_entry_id' => $f['entries'][0]->id, 'away_entry_id' => $f['entries'][2]->id,
            'status' => 'scheduled', 'scheduled_date' => '2027-07-02 18:00:00', 'venue_id' => $f['venue']->id]);
        $payload = $this->withdrawalPayload($f);
        $this->withdraw($payload);
        $this->assertDatabaseCount('game_match_result_revisions', 2);
        // Deliberate synthetic corruption; there is no production delete API.
        DB::table('game_match_result_revisions')->where('game_match_id', $second->id)->delete();
        try {
            $this->withdraw($payload);
            $this->fail('Partial instrumentation must not be adopted or repaired');
        } catch (CategoryEntryIntegrityException) {
            $this->assertDatabaseCount('game_match_result_revisions', 1);
            $this->assertDatabaseCount('category_entry_withdrawal_matches', 2);
        }
    }

    #[DataProvider('writeBoundaries')]
    public function test_every_intermediate_write_failure_rolls_back_the_full_sporting_unit(string $workflow, int $boundary): void
    {
        $f = $this->writerFixture();
        $operation = null;
        if (str_starts_with($workflow, 'withdrawal')) {
            if ($workflow === 'withdrawal-two') {
                GameMatch::factory()->create(['round_id' => $f['match']->round_id,
                    'home_entry_id' => $f['entries'][0]->id, 'away_entry_id' => $f['entries'][2]->id,
                    'status' => 'scheduled', 'scheduled_date' => '2027-07-02 18:00:00', 'venue_id' => $f['venue']->id]);
            }
            $payload = $this->withdrawalPayload($f);
            $operation = fn () => $this->withdraw($payload);
        } elseif ($workflow === 'admin') {
            $token = AdministrativeMatchPrecondition::for($f['match']);
            $operation = fn () => $this->edit($f, 'validated', 10, 0, $token);
        } else {
            $reports = app(MatchResultReportService::class);
            if ($workflow === 'dispute') {
                $reports->submitReport($f['match'], $f['players'][0]->user, 10, 0, confirmed: true);
            } elseif ($workflow !== 'first') {
                LegacyResultFlow::pending($f['match'], $f['players'][0]->user, 10, 0);
            }
            $player = $workflow === 'first' ? $f['players'][0] : $f['players'][1];
            $operation = $workflow === 'dispute' ? fn () => $reports->disputeResult($f['match'], $player->user, 0, 10)
                : fn () => $reports->submitReport($f['match'], $player->user, $workflow === 'conflict' ? 0 : 10, $workflow === 'conflict' ? 10 : 0,
                    confirmed: $workflow === 'first');
        }
        $before = $this->sportingSnapshot();
        $connection = DB::connection();
        $original = $connection->getEventDispatcher();
        $dispatcher = new Dispatcher;
        $count = 0;
        $dispatcher->listen(QueryExecuted::class, function (QueryExecuted $event) use (&$count, $boundary): void {
            if (preg_match('/^(insert|update|delete) /i', $event->sql) === 1 && ++$count === $boundary) {
                throw new RuntimeException('injected-boundary-'.$boundary);
            }
        });
        $connection->setEventDispatcher($dispatcher);
        try {
            $operation();
            $this->fail('Boundary was not reached');
        } catch (RuntimeException $exception) {
            $this->assertSame('injected-boundary-'.$boundary, $exception->getMessage());
        } finally {
            $connection->setEventDispatcher($original);
        }
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($before, $this->sportingSnapshot());
    }

    public static function writeBoundaries(): iterable
    {
        foreach (['admin' => 2, 'first' => 3, 'agree' => 5, 'conflict' => 5, 'dispute' => 5, 'withdrawal' => 5, 'withdrawal-two' => 8] as $workflow => $count) {
            for ($i = 1; $i <= $count; $i++) {
                yield "$workflow write $i" => [$workflow, $i];
            }
        }
    }

    #[DataProvider('emptyStatusChanges')]
    public function test_empty_pending_states_are_status_changes_and_never_resets(string $from, string $to): void
    {
        $f = $this->writerFixture();
        $f['match']->update(['status' => $from, 'submitted_by' => $f['admin']->id]);
        $this->edit($f, $to);
        $this->assertDatabaseHas('game_match_result_revisions', ['game_match_id' => $f['match']->id, 'event_kind' => 'admin_status_changed']);
        $this->assertDatabaseCount('game_match_result_revisions', 1);
    }

    public static function emptyStatusChanges(): array
    {
        return [['submitted', 'under_review'], ['submitted', 'scheduled'], ['under_review', 'scheduled'], ['under_review', 'cancelled']];
    }

    #[DataProvider('invalidSportingStates')]
    public function test_invalid_proposed_sporting_states_are_rejected_without_revision(string $status, ?int $home, ?int $away): void
    {
        $f = $this->writerFixture();
        try {
            $this->edit($f, $status, $home, $away);
            $this->fail('Invalid sporting state accepted');
        } catch (\InvalidArgumentException) {
            $this->assertSame('scheduled', $f['match']->fresh()->status->value);
            $this->assertDatabaseCount('game_match_result_revisions', 0);
        }
    }

    public static function invalidSportingStates(): array
    {
        return [['submitted', null, 0], ['validated', 10, null], ['validated', 0, 0], ['validated', 12, 0],
            ['scheduled', 10, 0], ['under_review', 10, 0], ['unknown', null, null]];
    }

    #[DataProvider('sqlConflicts')]
    public function test_revision_sql_conflict_aborts_the_whole_unit_including_ambient_work(bool $ambient, int $code): void
    {
        $f = $this->writerFixture();
        $originalName = $f['admin']->name;
        if ($ambient) {
            DB::beginTransaction();
            DB::table('users')->where('id', $f['admin']->id)->update(['name' => 'Must roll back']);
        }
        $fired = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($code, &$fired): void {
            if (! $fired && str_starts_with($sql, 'insert into `game_match_result_revisions`')) {
                $fired = true;
                DB::statement("SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = {$code}, MESSAGE_TEXT = 'revision failure'");
            }
        });
        try {
            app(MatchResultReportService::class)->submitReport($f['match'], $f['players'][0]->user, 10, 0, confirmed: true);
            $this->fail('Expected concurrency rejection');
        } catch (\Throwable $exception) {
            $this->assertSame($ambient ? MatchParticipantTransactionInvalidatedException::class : \InvalidArgumentException::class, $exception::class);
        }
        $this->assertTrue($fired);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($originalName, $f['admin']->fresh()->name);
        $this->assertSame('scheduled', $f['match']->fresh()->status->value);
        $this->assertDatabaseCount('match_result_reports', 0);
        $this->assertDatabaseCount('game_match_result_revisions', 0);
    }

    public static function sqlConflicts(): array
    {
        return [[false, 1213], [false, 1205], [true, 1213], [true, 1205]];
    }

    public function test_physical_pdo_change_at_begin_is_detected_before_any_mutation(): void
    {
        $f = $this->writerFixture();
        $token = AdministrativeMatchPrecondition::for($f['match']);
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        $replacement = DB::build(config('database.connections.mariadb'))->getPdo();
        $dispatcher = new Dispatcher;
        $original = $connection->getEventDispatcher();
        $dispatcher->listen(TransactionBeginning::class, function () use ($connection, $replacement): void {
            $replacement->beginTransaction();
            $connection->setPdo($replacement);
        });
        $connection->setEventDispatcher($dispatcher);
        try {
            $this->edit($f, 'validated', 10, 0, $token);
            $this->fail('Expected physical connection rejection');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('conexión física', $exception->getMessage());
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($replacement->inTransaction()) {
                $replacement->rollBack();
            }
            $connection->setPdo($pdo);
            $connection->setEventDispatcher($original);
        }
        $this->assertSame('scheduled', $f['match']->fresh()->status->value);
        $this->assertDatabaseCount('game_match_result_revisions', 0);
    }

    public function test_error_after_confirmed_commit_is_not_reported_as_rollback_or_retried(): void
    {
        $f = $this->writerFixture();
        $token = AdministrativeMatchPrecondition::for($f['match']);
        $connection = DB::connection();
        $dispatcher = new Dispatcher;
        $original = $connection->getEventDispatcher();
        $dispatcher->listen(TransactionCommitted::class, function (): void {
            throw new RuntimeException('simulated commit outcome uncertainty');
        });
        $connection->setEventDispatcher($dispatcher);
        try {
            $this->edit($f, 'validated', 10, 0, $token);
            $this->fail('Expected uncertain outcome to propagate');
        } catch (RuntimeException $exception) {
            $this->assertSame('simulated commit outcome uncertainty', $exception->getMessage());
        } finally {
            $connection->setEventDispatcher($original);
        }
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame('validated', $f['match']->fresh()->status->value);
        $this->assertDatabaseCount('game_match_result_revisions', 1);
    }

    #[DataProvider('connectionScopes')]
    public function test_real_connection_loss_before_revision_cannot_leave_a_partial_sporting_operation(bool $ambient): void
    {
        $f = $this->writerFixture();
        $this->assertSame('test-db', config('database.connections.mariadb.host'));
        $observer = new \PDO('mysql:host=test-db;dbname=galotxas_testing', 'root', 'root_test');
        $id = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
        $originalName = $f['admin']->name;
        if ($ambient) {
            DB::beginTransaction();
            DB::table('users')->where('id', $f['admin']->id)->update(['name' => 'Must roll back on disconnect']);
        }
        $killed = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($observer, $id, &$killed): void {
            if (! $killed && str_starts_with($sql, 'insert into `game_match_result_revisions`')) {
                $killed = true;
                $observer->exec('KILL CONNECTION '.$id);
            }
        });
        try {
            app(MatchResultReportService::class)->submitReport($f['match'], $f['players'][0]->user, 10, 0, confirmed: true);
            $this->fail('Expected lost connection to propagate');
        } catch (\Throwable $exception) {
            $this->assertTrue($killed, $exception->getMessage());
            $this->assertInstanceOf($ambient ? MatchParticipantTransactionInvalidatedException::class : \PDOException::class, $exception);
            $this->assertNotSame(\InvalidArgumentException::class, $exception::class);
            // Independent observation after server-side disconnect/rollback.
            $this->assertSame('scheduled', $observer->query('SELECT status FROM game_matches WHERE id = '.(int) $f['match']->id)->fetchColumn());
            $this->assertSame(0, (int) $observer->query('SELECT COUNT(*) FROM match_result_reports')->fetchColumn());
            $this->assertSame(0, (int) $observer->query('SELECT COUNT(*) FROM game_match_result_revisions')->fetchColumn());
            $this->assertSame($originalName, $observer->query('SELECT name FROM users WHERE id = '.(int) $f['admin']->id)->fetchColumn());
        } finally {
            // Test inspection/cleanup only. The sporting service never reconnects
            // and replays its failed unit or isolated revision.
            DB::purge();
        }
    }

    public static function connectionScopes(): array
    {
        return [[false], [true]];
    }

    public function test_duplicate_same_side_report_does_not_append_a_revision_or_change_existing_evidence(): void
    {
        $f = $this->writerFixture();
        $service = app(MatchResultReportService::class);
        $service->submitReport($f['match'], $f['players'][0]->user, 10, 0, confirmed: true);
        $before = $this->sportingSnapshot();
        try {
            $service->submitReport($f['match'], $f['players'][0]->user, 10, 1, confirmed: true);
            $this->fail('A duplicate report must be rejected');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('Este partido no admite nuevos reportes.', $exception->getMessage());
        }
        $this->assertSame($before, $this->sportingSnapshot());
        $this->assertDatabaseCount('game_match_result_revisions', 1);
    }

    public function test_withdrawal_evidence_cannot_be_reassigned_to_another_existing_withdrawal(): void
    {
        $f = $this->writerFixture();
        $this->withdraw($this->withdrawalPayload($f));
        $other = $this->writerFixture(withMatch: false);
        $this->withdraw($this->withdrawalPayload($other));
        $otherId = DB::table('category_entry_withdrawals')->where('category_entry_id', $other['entries'][0]->id)->value('id');
        // The SQL FKs accept both existing IDs; exact correspondence is a writer obligation.
        DB::table('game_match_result_revisions')->where('game_match_id', $f['match']->id)->update(['cause_withdrawal_id' => $otherId]);
        $before = $this->sportingSnapshot();
        try {
            DB::transaction(fn () => app(GameMatchResultRevisionWriter::class)->before($f['match']));
            $this->fail('Mismatched causal evidence must fail closed');
        } catch (ResultRevisionIntegrityException) {
            $this->assertSame($before, $this->sportingSnapshot());
        }
    }

    private function sportingSnapshot(): array
    {
        $snapshot = $this->writerSnapshot();
        $snapshot['revisions'] = DB::table('game_match_result_revisions')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        return $snapshot;
    }
}
