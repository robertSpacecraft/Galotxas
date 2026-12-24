<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Models\Category;
use App\Models\CategoryRegistration;
use App\Models\GameMatch;
use App\Models\Round;
use App\Models\User;
use App\Models\Venue;
use App\Services\CategoryEntryWithdrawalService;
use App\Services\EvaluateLeagueOfficializationReadinessService;
use App\Services\EvaluateLegacyLeagueOfficializationReadinessService;
use App\Services\GenerateCupService;
use App\Services\GenerateLeagueScheduleService;
use App\Services\LeagueCompetition\LeagueProvenance;
use App\Services\LeagueCompetition\LeagueSnapshotProjection;
use App\Services\LeagueCompetition\LeagueWithdrawalObservation;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use App\Services\MatchResultService;
use App\Services\OfficializeLeagueResultService;
use App\Services\ReopenLeagueResultService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesAccreditedCupFixture;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\TestCase;
use Throwable;

/**
 * G0.5b-CLOCK: a clock discontinuity between two independent writes never
 * invalidates legitimate persisted evidence. Causal order comes from the
 * references the writers capture under lock; declared instants only feed
 * diagnostics. Truly discordant evidence is still rejected.
 */
final class HistoricalEvidenceClockTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesAccreditedCupFixture;
    use CreatesOfficialLeagueFixture;
    use CreatesWithdrawalWriterFixtures;
    use DatabaseTruncation;

    private const BASE = '2027-03-01 12:00:00';

    public function test_a_withdrawal_after_generation_survives_a_clock_setback_through_retry_and_officialization(): void
    {
        $base = CarbonImmutable::parse(self::BASE, 'UTC');
        $this->travelTo($base);
        $f = $this->instrumentedLeague();
        foreach ($f['others'] as $match) {
            $this->validate($f['category'], $match->fresh(), $f['admin']);
        }

        // The clock steps back one hour: the observation is recorded "before"
        // the generation manifest that the writer read under lock.
        $this->travelTo($base->subHour());
        $service = app(CategoryEntryWithdrawalService::class);
        $preview = $service->preview($f['category']->id, $f['entry']);
        $this->assertSame('manifested_generation', $preview['provenance']['generation_context']);
        $arguments = [$f['category']->id, $f['entry'], $f['admin'], 'Retirada', $preview['digest'], true,
            array_column($preview['proposed_not_played'], 'id')];
        $withdrawal = $service->confirm(...$arguments, attestPastOrUndatedNotPlayed: true);
        $this->travelTo($base);
        [$observation, $manifest] = $this->observationAndManifest($f['category']->id, 1);
        $this->assertLessThan($manifest->recorded_at, $observation->observed_at);
        $this->assertSame($observation->manifest_id, $manifest->id);

        $this->assertSame($withdrawal->id, $service->confirm(...$arguments, attestPastOrUndatedNotPlayed: true)->id);
        Log::spy();
        $this->assertSame([], app(EvaluateLeagueOfficializationReadinessService::class)->evaluate($f['category']->fresh())->reasonCodes());
        $result = app(OfficializeLeagueResultService::class)->officialize($f['category']->fresh(), $f['admin']);
        $this->assertNotNull(app(VerifyLeagueOfficialResult::class)->verifyStored($result->id));
        $this->assertSame(['observation_recorded_before_manifest'], $this->observationDiagnostics($f['category']->id, $withdrawal->id));
        $this->assertWarned('League withdrawal observation has clock discrepancies.', ['withdrawal_id' => $withdrawal->id,
            'diagnostics' => ['observation_recorded_before_manifest']]);
    }

    public function test_a_withdrawal_before_first_generation_survives_a_clock_setback_through_retry_regeneration_and_officialization(): void
    {
        $base = CarbonImmutable::parse(self::BASE, 'UTC');
        $this->travelTo($base);
        [$f, $withdrawal, $arguments] = $this->withdrawBeforeFirstGeneration();
        $service = app(CategoryEntryWithdrawalService::class);

        // The first generation is recorded "before" the observation.
        $this->travelTo($base->subHour());
        app(GenerateLeagueScheduleService::class)->generate($f['category']->championship);
        $this->travelTo($base);
        [$observation, $first] = $this->observationAndManifest($f['category']->id, 1);
        $this->assertGreaterThan($first->recorded_at, $observation->observed_at);

        $this->assertSame($withdrawal->id, $service->confirm(...$arguments)->id);
        app(GenerateLeagueScheduleService::class)->generate($f['category']->championship->fresh());
        $this->assertDatabaseCount('league_generation_manifests', 2);
        $this->assertSame($withdrawal->id, $service->confirm(...$arguments)->id);
        $rounds = Round::query()->where('category_id', $f['category']->id)->where('type', 'league')->pluck('id');
        foreach (GameMatch::query()->whereIn('round_id', $rounds)->orderBy('id')->get() as $match) {
            $this->validate($f['category'], $match, $f['admin']);
        }

        Log::spy();
        $this->assertSame([], app(EvaluateLeagueOfficializationReadinessService::class)->evaluate($f['category']->fresh())->reasonCodes());
        $result = app(OfficializeLeagueResultService::class)->officialize($f['category']->fresh(), $f['admin']);
        $this->assertNotNull(app(VerifyLeagueOfficialResult::class)->verifyStored($result->id));
        $this->assertSame(['observation_recorded_after_first_manifest'], $this->observationDiagnostics($f['category']->id, $withdrawal->id));
        $this->assertWarned('League withdrawal observation has clock discrepancies.', ['withdrawal_id' => $withdrawal->id,
            'diagnostics' => ['observation_recorded_after_first_manifest']]);
    }

    public function test_truly_discordant_observations_are_still_rejected_without_consulting_the_clock(): void
    {
        $this->travelTo(CarbonImmutable::parse(self::BASE, 'UTC'));
        [$f, $withdrawal] = $this->withdrawBeforeFirstGeneration();
        $category = $f['category']->id;
        $generation = app(GenerateLeagueScheduleService::class);
        $generation->generate($f['category']->championship);
        $generation->generate($f['category']->championship->fresh());
        $chain = app(LeagueProvenance::class)->read($category);
        $this->assertCount(2, $chain['manifests']);
        $this->assertNotNull($this->readObservation($category, $withdrawal->id, $chain));

        // A later manifest whose cohort contains the withdrawn entry: the
        // entry could not have been withdrawn before every generation.
        $entry = ['id' => $f['entries'][0]->id] + $chain['manifests'][1]['data']['cohort'][0];
        $tampered = $chain;
        $tampered['manifests'][1]['data']['cohort'][] = $entry;
        $this->assertRejected('withdrawal_before_first_generation', fn () => $this->readObservation($category, $withdrawal->id, $tampered));
        $tampered = $chain;
        $tampered['manifests'][0]['data']['cohort'][] = $entry;
        $this->assertRejected('withdrawal_before_first_generation', fn () => $this->readObservation($category, $withdrawal->id, $tampered));

        // Manifested observations keep identity, digest, sequence and cohort checks.
        $g = $this->instrumentedLeague();
        $service = app(CategoryEntryWithdrawalService::class);
        $preview = $service->preview($g['category']->id, $g['entry']);
        $manifested = $service->confirm($g['category']->id, $g['entry'], $g['admin'], 'Retirada', $preview['digest'], true,
            array_column($preview['proposed_not_played'], 'id'), attestPastOrUndatedNotPlayed: true);
        $live = app(LeagueProvenance::class)->read($g['category']->id);
        $this->assertNotNull($this->readObservation($g['category']->id, $manifested->id, $live));
        $mutations = [
            'manifest digest' => fn (array &$m) => $m['manifest_digest'] = str_repeat('0', 64),
            'manifest sequence' => fn (array &$m) => $m['generation_sequence'] = 7,
            'manifest run' => fn (array &$m) => $m['generation_run_id'] = '00000000-0000-4000-8000-000000000000',
            'manifest identity' => fn (array &$m) => $m['id'] = $m['id'] + 1000,
            'cohort without the entry' => fn (array &$m) => $m['data']['cohort'] = array_values(array_filter($m['data']['cohort'],
                fn (array $row): bool => $row['id'] !== $g['entry'])),
        ];
        foreach ($mutations as $label => $mutate) {
            $tampered = $live;
            $mutate($tampered['manifests'][0]);
            $this->assertRejected('withdrawal_manifest_identity', fn () => $this->readObservation($g['category']->id, $manifested->id, $tampered), $label);
        }
    }

    public function test_observation_diagnostics_report_only_clock_discrepancies(): void
    {
        $manifest = ['id' => 4, 'recorded_at' => '2027-03-01 12:00:00.000000'];
        $chain = ['manifests' => [$manifest]];
        $row = fn (string $context, string $at, ?int $manifestId = null): array => [
            'generation_context' => $context, 'observed_at' => $at, 'manifest_id' => $manifestId,
        ];
        $diagnose = fn (array $row, array $chain = ['manifests' => [['id' => 4, 'recorded_at' => '2027-03-01 12:00:00.000000']]]): array => LeagueWithdrawalObservation::temporalDiagnostics($row, $chain);

        $this->assertSame([], $diagnose($row('manifested_generation', '2027-03-01 12:00:00.000000', 4)));
        $this->assertSame([], $diagnose($row('manifested_generation', '2027-03-01 12:00:00.000001', 4)));
        $this->assertSame(['observation_recorded_before_manifest'], $diagnose($row('manifested_generation', '2027-03-01 11:59:59.999999', 4)));
        $this->assertSame([], $diagnose($row('before_first_generation', '2027-03-01 12:00:00.000000')));
        $this->assertSame([], $diagnose($row('before_first_generation', '2027-03-01 13:00:00.000000'), ['manifests' => []]));
        $this->assertSame(['observation_recorded_after_first_manifest'], $diagnose($row('before_first_generation', '2027-03-01 12:00:00.000001')));
        $this->assertSame([], $diagnose($row('legacy_unproven', '1999-01-01 00:00:00.000000')));
        $this->assertSame(['unreadable_timestamps'], $diagnose($row('manifested_generation', 'no es una fecha', 4)));
        $this->assertSame([], $diagnose($row('manifested_generation', '2027-03-01 11:00:00.000000', 9)), 'Sin manifiesto no hay reloj que comparar.');
        $this->assertSame($chain, ['manifests' => [$manifest]]);
    }

    /** @return iterable<string, array{0: bool}> */
    public static function officialGenerations(): array
    {
        return ['v1 histórica' => [false], 'v2 instrumentada' => [true]];
    }

    #[DataProvider('officialGenerations')]
    public function test_a_reopening_recorded_before_its_officialization_keeps_the_history_verifiable(bool $instrumented): void
    {
        $base = CarbonImmutable::parse(self::BASE, 'UTC');
        $this->travelTo($base);
        $admin = $this->createActiveAdmin();
        if ($instrumented) {
            $f = $this->createReadySinglesLeague(4, instrumented: true);
            $result = app(OfficializeLeagueResultService::class)->officialize($f['category'], $admin);
            $source = null;
        } else {
            $f = $this->createReadySinglesLeague();
            $source = app(EvaluateLegacyLeagueOfficializationReadinessService::class)->evaluate($f['category'])->source;
            $result = $this->seedHistoricalLeagueResult($f['category'], $admin);
        }
        $schema = $instrumented ? 'league-source-v2' : 'league-source-v1';
        $official = app(VerifyLeagueOfficialResult::class)->verify($result->id, $schema, $source);

        $this->travelTo($base->subHour());
        $reopened = app(ReopenLeagueResultService::class)->reopen($f['category'], $admin, 'Corrección administrativa', $result->id);
        $this->travelTo($base);
        $root = (array) DB::table('category_official_results')->where('id', $reopened->id)->sole();
        $this->assertLessThan($root['officialized_at'], $root['reopened_at']);
        $this->assertSame(['reopened_before_officialized'], VerifyLeagueOfficialResult::lifecycleDiagnostics($root));

        $verified = app(VerifyLeagueOfficialResult::class)->verify($result->id, $schema, $source);
        $this->assertSame('reopened', $verified['root']['status']);
        $this->assertSame($official['payload'], $verified['payload']);
        Log::spy();
        $codes = app(EvaluateLeagueOfficializationReadinessService::class)->evaluate($f['category']->fresh())->reasonCodes();
        $this->assertNotContains('league_history_integrity', $codes);
        $this->assertWarned('League official result lifecycle has clock discrepancies.', ['official_result_id' => $result->id,
            'diagnostics' => ['reopened_before_officialized']]);
        if ($instrumented) {
            $this->assertSame([], $codes);
            $second = app(OfficializeLeagueResultService::class)->officialize($f['category']->fresh(), $admin);
            $this->assertSame(2, $second->version);
            $this->assertNotNull(app(VerifyLeagueOfficialResult::class)->verifyStored($second->id));
        }
    }

    public function test_the_lifecycle_root_still_rejects_discordant_states(): void
    {
        $root = ['competition_part' => 'league', 'version' => 1, 'officialized_at' => '2027-03-01 12:00:00',
            'officialized_by_name_snapshot' => 'Admin', 'source_digest' => str_repeat('a', 64), 'status' => 'reopened',
            'current_slot' => null, 'reopened_at' => '2027-03-01 11:00:00', 'reopened_by_user_id' => 1,
            'reopened_by_name_snapshot' => 'Admin', 'reopen_reason' => 'Motivo'];
        VerifyLeagueOfficialResult::assertRoot($root);
        $this->assertSame([], VerifyLeagueOfficialResult::lifecycleDiagnostics(['reopened_at' => '2027-03-01 12:00:00'] + $root));
        $this->assertSame([], VerifyLeagueOfficialResult::lifecycleDiagnostics(['status' => 'official', 'reopened_at' => null] + $root));
        $this->assertSame(['unreadable_timestamps'], VerifyLeagueOfficialResult::lifecycleDiagnostics(['reopened_at' => 'no es una fecha'] + $root));
        foreach ([
            'sin fecha de reapertura' => ['reopened_at' => null],
            'con plaza vigente' => ['current_slot' => 1],
            'sin motivo' => ['reopen_reason' => ' '],
            'sin autor' => ['reopened_by_name_snapshot' => ''],
            'vigente con reapertura' => ['status' => 'official', 'current_slot' => 1],
            'estado desconocido' => ['status' => 'draft'],
        ] as $label => $change) {
            try {
                VerifyLeagueOfficialResult::assertRoot($change + $root);
                $this->fail('Se aceptó una raíz '.$label.'.');
            } catch (OfficialResultSourceIntegrityException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * Cup evidence keeps its clock comparisons: the writers re-read the cup
     * under lock before commit, so a discordance is a recoverable rejection
     * that never persists. Documented as a transient dependency.
     */
    public function test_a_cup_resolution_written_before_its_cause_is_a_recoverable_rejection(): void
    {
        $base = CarbonImmutable::parse(self::BASE, 'UTC');
        $this->travelTo($base);
        [$category, $admin, $first, $second] = $this->accreditedCup();
        $this->cupResult($category, $first, $admin);
        $this->confirmCupWithdrawal($category, $admin, $first->home_entry_id);
        $this->travelTo($base->subHour());
        $this->cupResult($category, $second, $admin);
        $tables = ['cup_withdrawals', 'cup_withdrawal_resolutions', 'rounds', 'game_matches', 'game_match_result_revisions'];
        $before = $this->rows($tables);
        $generate = fn () => app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category->fresh());
        try {
            $generate();
            $this->fail('La resolución anterior a su causa no debe confirmarse.');
        } catch (Throwable $failure) {
            $this->assertStringContainsString('resolución anterior a la causa', $failure->getMessage().($failure->getPrevious()?->getMessage() ?? ''));
        }
        $this->assertSame($before, $this->rows($tables));

        $this->travelTo($base->addSecond());
        $generate();
        $resolution = DB::table('cup_withdrawal_resolutions')->sole();
        $this->assertGreaterThanOrEqual(DB::table('cup_withdrawals')->sole()->withdrawn_at, $resolution->resolved_at);
    }

    private function instrumentedLeague(): array
    {
        $f = $this->createReadySinglesLeague(5, instrumented: true, completed: false);
        foreach ($f['players'] as $player) {
            CategoryRegistration::factory()->create(['category_id' => $f['category']->id, 'player_id' => $player->id, 'status' => 'approved']);
        }
        $entry = $f['matches']->first()->home_entry_id;
        $involves = fn (GameMatch $match): bool => in_array($entry, [$match->home_entry_id, $match->away_entry_id], true);

        return $f + ['admin' => $this->createActiveAdmin(), 'entry' => $entry, 'others' => $f['matches']->reject($involves)->values()];
    }

    private function withdrawBeforeFirstGeneration(): array
    {
        $f = $this->writerFixture(withMatch: false);
        foreach ([3, 4, 5] as $court) {
            Venue::factory()->create(['court_number' => $court]);
        }
        DB::transaction(fn () => app(LeagueProvenance::class)->establish(
            $f['category']->id, $f['category']->championship_id, 'singles', 'empty_instrumented', $f['admin'],
        ));
        $service = app(CategoryEntryWithdrawalService::class);
        $preview = $service->preview($f['category']->id, $f['entries'][0]->id);
        $this->assertSame('before_first_generation', $preview['provenance']['generation_context']);
        $arguments = [$f['category']->id, $f['entries'][0]->id, $f['admin'], 'Confirmación', $preview['digest'], true, []];

        return [$f, $service->confirm(...$arguments), $arguments];
    }

    private function validate(Category $category, GameMatch $match, User $admin): void
    {
        $target = app(MatchResultService::class)->getTargetScore($match);
        $homeWins = $match->home_entry_id < $match->away_entry_id;
        app(MatchResultService::class)->updateFromAdmin($match, $category->id, CarbonImmutable::parse($match->scheduled_date),
            $match->venue_id, 'validated', $homeWins ? $target : 6, $homeWins ? 6 : $target, $admin, AdministrativeMatchPrecondition::for($match));
    }

    private function observationAndManifest(int $category, int $sequence): array
    {
        return [
            DB::table('category_entry_withdrawal_observations')->where('category_id', $category)->sole(),
            DB::table('league_generation_manifests')->where('category_id', $category)->where('generation_sequence', $sequence)->sole(),
        ];
    }

    private function readObservation(int $category, int $withdrawalId, array $chain): ?array
    {
        $withdrawal = LeagueSnapshotProjection::rows(DB::table('category_entry_withdrawals')->where('id', $withdrawalId),
            LeagueSnapshotProjection::shape('withdrawals'), false)[0];
        $causes = LeagueSnapshotProjection::rows(DB::table('category_entry_withdrawal_matches')->where('withdrawal_id', $withdrawalId),
            LeagueSnapshotProjection::shape('withdrawalMatches'), false);
        $observations = app(LeagueWithdrawalObservation::class);

        return $observations->read($category, $withdrawal, $observations->causes($causes), $chain, false);
    }

    private function observationDiagnostics(int $category, int $withdrawalId): array
    {
        $chain = app(LeagueProvenance::class)->read($category);

        return LeagueWithdrawalObservation::temporalDiagnostics($this->readObservation($category, $withdrawalId, $chain), $chain);
    }

    private function assertRejected(string $code, callable $read, string $label = ''): void
    {
        try {
            $read();
            $this->fail('Se aceptó una observación discordante '.$label);
        } catch (CompetitionScopeIntegrityException $exception) {
            $this->assertSame($code, $exception->reason, $label);
        }
    }

    private function assertWarned(string $message, array $context): void
    {
        Log::shouldHaveReceived('warning')->withArgs(fn (string $actual, array $logged): bool => $actual === $message
            && array_intersect_key($logged, $context) == $context)->atLeast()->once();
    }

    private function rows(array $tables): array
    {
        return collect($tables)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()
            ->map(fn ($row): array => (array) $row)->all()])->all();
    }
}
