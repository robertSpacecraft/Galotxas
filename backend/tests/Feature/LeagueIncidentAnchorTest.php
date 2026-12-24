<?php

namespace Tests\Feature;

use App\Exceptions\CategoryEntryIntegrityException;
use App\Models\Category;
use App\Models\CategoryRegistration;
use App\Models\GameMatch;
use App\Models\User;
use App\Services\CategoryEntryWithdrawalService;
use App\Services\EvaluateLeagueOfficializationReadinessService;
use App\Services\LeagueCompetition\LoadLeagueCompetitionSource;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use App\Services\LeagueIncident\LeagueIncidentEvidence;
use App\Services\LeagueIncident\LeagueIncidentResolutionService;
use App\Services\MatchRescheduleRequestService;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use App\Services\OfficializeLeagueResultService;
use App\Services\ResultRevisionCanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\TestCase;
use Throwable;

/**
 * G0.5b-FIX2 M01: a resolution counts as closed only when its causal anchor
 * is structurally and causally valid against its own match's revision
 * journal. Acceptance never depends on recorded_at or resolved_at.
 */
final class LeagueIncidentAnchorTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesOfficialLeagueFixture;
    use DatabaseTruncation;

    public function test_legitimate_null_and_earlier_anchors_close_incidents_for_withdrawal_and_officialization(): void
    {
        $f = $this->league();
        [$category, $admin, $entry] = [$f['category'], $f['admin'], $f['entry']];

        // Orphan report on the withdrawing entry: anchor = head after two revisions.
        $orphan = $f['own'][0];
        app(MatchResultReportService::class)->submitReport($orphan, $orphan->homeEntry->player->user, 10, 4, 'Comentario');
        $this->adminResult($category, $orphan->fresh(), $admin, 'scheduled');
        $this->resolve($category, $orphan, 'result_report');
        $orphanAnchor = $this->anchor($orphan);
        $this->assertSame($this->journalHead($orphan), $orphanAnchor);

        // Pending request without any revision: anchor 0; later revisions keep it valid.
        $requested = $f['others'][0];
        app(MatchRescheduleRequestService::class)->submitRequest($requested, $requested->homeEntry->player->user, '2027-08-20', '18:00', $requested->venue_id);
        $this->resolve($category, $requested, 'reschedule_request');
        $this->assertSame([0, null], $this->anchor($requested));
        foreach ($f['others'] as $match) {
            $this->adminResult($category, $match->fresh(), $admin, 'validated');
        }
        $this->assertGreaterThan(0, $this->journalHead($requested)[0]);

        $preview = app(CategoryEntryWithdrawalService::class)->preview($category->id, $entry);
        $this->assertTrue($preview['eligible'], json_encode($preview['blocked']));
        app(CategoryEntryWithdrawalService::class)->confirm($category->id, $entry, $admin, 'Retirada', $preview['digest'], true,
            array_column($preview['proposed_not_played'], 'id'), attestPastOrUndatedNotPlayed: true);
        $this->assertGreaterThan($orphanAnchor[0], $this->journalHead($orphan)[0], 'El ancla legítima es anterior a la cabeza actual.');

        $this->assertSame([], app(EvaluateLeagueOfficializationReadinessService::class)->evaluate($category->fresh())->reasonCodes());
        $result = app(OfficializeLeagueResultService::class)->officialize($category->fresh(), $admin);
        $verified = app(VerifyLeagueOfficialResult::class)->verifyStored($result->id);
        $this->assertNotNull($verified);
        $payload = json_decode(DB::table('category_official_result_sources')->where('official_result_id', $result->id)->value('canonical_payload'), true);
        $closures = collect($payload['fixtures'])->filter(fn (array $fixture): bool => isset($fixture['incident_resolutions']));
        $this->assertEqualsCanonicalizing([$orphan->id, $requested->id], $closures->pluck('id')->all());
        $this->assertSame([$orphanAnchor[0]], array_column($closures->firstWhere('id', $orphan->id)['incident_resolutions'], 'revision_sequence'));
        $this->assertSame([0], array_column($closures->firstWhere('id', $requested->id)['incident_resolutions'], 'revision_sequence'));
    }

    #[DataProvider('discordantAnchors')]
    public function test_a_discordant_anchor_is_rejected_before_withdrawal_and_emission(string $case): void
    {
        $f = $this->league();
        [$category, $admin, $entry] = [$f['category'], $f['admin'], $f['entry']];
        $match = $f['own'][0];
        $foreign = $f['others'][0];
        foreach (['postponed', 'scheduled'] as $status) {
            $this->adminResult($category, $match->fresh(), $admin, $status);
        }
        $this->adminResult($category, $foreign->fresh(), $admin, 'postponed');
        app(MatchRescheduleRequestService::class)->submitRequest($match->fresh(), $match->homeEntry->player->user, '2027-08-20', '18:00', $match->venue_id);
        $revisions = DB::table('game_match_result_revisions')->where('game_match_id', $match->id)->orderBy('revision_sequence')->get();
        $this->assertCount(2, $revisions);
        $other = DB::table('game_match_result_revisions')->where('game_match_id', $foreign->id)->orderBy('revision_sequence')->first();
        [$sequence, $digest] = match ($case) {
            'wrong digest' => [2, str_repeat('0', 64)],
            'nonexistent sequence' => [9, $revisions[1]->revision_digest],
            'foreign revision' => [(int) $other->revision_sequence, $other->revision_digest],
        };
        $this->forge($category, $match, $sequence, $digest, $admin);
        $this->assertContains('inconsistent_resolution', app(LeagueIncidentResolutionService::class)
            ->preview($category->id, $match->id, 'reschedule_request')['blockers']);

        $withdrawals = app(CategoryEntryWithdrawalService::class);
        $preview = $withdrawals->preview($category->id, $entry);
        $this->assertFalse($preview['eligible']);
        $this->assertContains([$match->id, 'inconsistent_incident_resolution'],
            array_map(fn (array $row): array => [$row['id'], $row['reason']], $preview['blocked']));
        $before = $this->tables();
        try {
            $withdrawals->confirm($category->id, $entry, $admin, 'Retirada', $preview['digest'], true,
                array_column($preview['proposed_not_played'], 'id'), attestPastOrUndatedNotPlayed: true);
            $this->fail('La retirada debía rechazarse.');
        } catch (CategoryEntryIntegrityException) {
        }
        $this->assertSame($before, $this->tables());

        foreach ($f['matches'] as $fixture) {
            if ($fixture->fresh()->status->value !== 'validated') {
                $this->adminResult($category, $fixture->fresh(), $admin, 'validated');
            }
        }
        // Discordant evidence is an integrity failure, not a sporting blocker: it fails closed.
        $this->assertStringContainsString('inconsistent_incident_resolution',
            json_encode(app(LoadLeagueCompetitionSource::class)->read($category->id)->diagnostics, JSON_THROW_ON_ERROR));
        $this->assertSame(['league_source_integrity'],
            app(EvaluateLeagueOfficializationReadinessService::class)->evaluate($category->fresh())->reasonCodes());
        $before = $this->tables();
        try {
            app(OfficializeLeagueResultService::class)->officialize($category->fresh(), $admin);
            $this->fail('La oficialización debía rechazarse.');
        } catch (Throwable $exception) {
            $this->assertStringNotContainsString('debía rechazarse', $exception->getMessage());
        }
        $this->assertSame($before, $this->tables());
        $this->assertSame(0, DB::table('category_official_results')->count());
    }

    public static function discordantAnchors(): array
    {
        return array_map(fn (string $case): array => [$case], array_combine($cases = [
            'wrong digest', 'nonexistent sequence', 'foreign revision',
        ], $cases));
    }

    public function test_a_report_closed_outside_its_journal_prefix_is_rejected(): void
    {
        $f = $this->league();
        [$category, $admin, $entry] = [$f['category'], $f['admin'], $f['entry']];
        $match = $f['own'][0];
        $this->adminResult($category, $match->fresh(), $admin, 'postponed');
        $this->adminResult($category, $match->fresh(), $admin, 'scheduled');
        app(MatchResultReportService::class)->submitReport($match->fresh(), $match->homeEntry->player->user, 10, 4, null);
        $this->adminResult($category, $match->fresh(), $admin, 'scheduled');
        $revisions = DB::table('game_match_result_revisions')->where('game_match_id', $match->id)->orderBy('revision_sequence')->get();
        $this->assertSame(['admin_status_changed', 'admin_status_changed', 'report_submitted', 'admin_status_changed'], $revisions->pluck('event_kind')->all());

        // Structurally sound anchor (revision 2 exists, digest matches) that predates the report.
        $this->forge($category, $match, 2, $revisions[1]->revision_digest, $admin, 'result_report');
        $this->assertContains('inconsistent_resolution', app(LeagueIncidentResolutionService::class)
            ->preview($category->id, $match->id, 'result_report')['blockers']);
        $preview = app(CategoryEntryWithdrawalService::class)->preview($category->id, $entry);
        $this->assertContains([$match->id, 'inconsistent_incident_resolution'],
            array_map(fn (array $row): array => [$row['id'], $row['reason']], $preview['blocked']));
        $this->assertStringContainsString('inconsistent_incident_resolution',
            json_encode(app(LoadLeagueCompetitionSource::class)->read($category->id)->diagnostics, JSON_THROW_ON_ERROR));
    }

    public function test_an_anchor_at_or_after_the_withdrawal_that_consumed_the_match_is_rejected(): void
    {
        $f = $this->league();
        [$category, $admin, $entry] = [$f['category'], $f['admin'], $f['entry']];
        $preview = app(CategoryEntryWithdrawalService::class)->preview($category->id, $entry);
        app(CategoryEntryWithdrawalService::class)->confirm($category->id, $entry, $admin, 'Retirada', $preview['digest'], true,
            array_column($preview['proposed_not_played'], 'id'), attestPastOrUndatedNotPlayed: true);
        $match = $f['own'][0]->fresh();
        [$sequence, $digest] = $this->journalHead($match);
        $this->assertSame('withdrawal_not_played', DB::table('game_match_result_revisions')
            ->where('game_match_id', $match->id)->where('revision_sequence', $sequence)->value('event_kind'));
        $this->assertStringNotContainsString('inconsistent_incident_resolution',
            json_encode(app(LoadLeagueCompetitionSource::class)->read($category->id)->diagnostics, JSON_THROW_ON_ERROR));

        // Privileged rows that the writers would refuse: a request on the
        // withdrawn fixture, closed with an anchor at the withdrawal revision.
        DB::table('match_reschedule_requests')->insert([
            'game_match_id' => $match->id, 'user_id' => $match->homeEntry->player->user->id, 'player_id' => $match->homeEntry->player_id,
            'side' => 'home', 'requested_scheduled_date' => '2027-08-20 18:00:00', 'requested_venue_id' => $match->venue_id,
            'status' => 'submitted', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->forge($category, $match, $sequence, $digest, $admin);
        $forged = (array) DB::table('league_incident_resolutions')->where('game_match_id', $match->id)->sole();
        $journal = DB::table('game_match_result_revisions')->where('game_match_id', $match->id)->get()->map(fn ($row): array => (array) $row)->all();
        $this->assertFalse(LeagueIncidentEvidence::anchored(['game_match_id' => $match->id, 'category_id' => $category->id,
            'revision_sequence' => $sequence] + $forged, $journal));
        $this->assertTrue(LeagueIncidentEvidence::anchored(['game_match_id' => $match->id, 'category_id' => $category->id,
            'revision_sequence' => $sequence - 1, 'revision_digest' => $sequence > 1 ? DB::table('game_match_result_revisions')
                ->where('game_match_id', $match->id)->where('revision_sequence', $sequence - 1)->value('revision_digest') : null] + $forged, $journal),
            'La misma evidencia anclada antes de la retirada sería válida.');
        $this->assertStringContainsString('inconsistent_incident_resolution',
            json_encode(app(LoadLeagueCompetitionSource::class)->read($category->id)->diagnostics, JSON_THROW_ON_ERROR));
    }

    #[DataProvider('clockDiscontinuities')]
    public function test_a_legitimate_closure_survives_clock_discontinuities_through_withdrawal_and_officialization(string $case): void
    {
        $base = CarbonImmutable::parse('2027-03-01 12:00:00', 'UTC');
        $this->travelTo($base);
        $f = $this->league();
        [$category, $admin, $entry] = [$f['category'], $f['admin'], $f['entry']];
        $orphan = $f['own'][0];
        app(MatchResultReportService::class)->submitReport($orphan, $orphan->homeEntry->player->user, 10, 4, null);
        $this->adminResult($category, $orphan->fresh(), $admin, 'scheduled');
        $requested = $f['others'][0];
        app(MatchRescheduleRequestService::class)->submitRequest($requested, $requested->homeEntry->player->user, '2027-08-20', '18:00', $requested->venue_id);

        // Equal instants: everything at $base. Setback: the closures are written
        // one hour "before" their anchor. Later revision before: the closures are
        // written one hour ahead and the clock steps back, so the withdrawal
        // revision is recorded "before" the closure it follows. The withdrawal
        // itself stays at $base, after the generation manifest.
        match ($case) {
            'equal instants' => null,
            'clock moves back at resolution' => $this->travelTo($base->subHour()),
            'later revision recorded before the closure' => $this->travelTo($base->addHour()),
        };
        $this->resolve($category, $orphan, 'result_report');
        $this->resolve($category, $requested, 'reschedule_request');
        $this->travelTo($base);
        foreach ($f['others'] as $match) {
            $this->adminResult($category, $match->fresh(), $admin, 'validated');
        }
        $preview = app(CategoryEntryWithdrawalService::class)->preview($category->id, $entry);
        $this->assertTrue($preview['eligible'], json_encode($preview['blocked']));
        app(CategoryEntryWithdrawalService::class)->confirm($category->id, $entry, $admin, 'Retirada', $preview['digest'], true,
            array_column($preview['proposed_not_played'], 'id'), attestPastOrUndatedNotPlayed: true);

        Log::spy();
        $this->assertSame([], app(EvaluateLeagueOfficializationReadinessService::class)->evaluate($category->fresh())->reasonCodes());
        $result = app(OfficializeLeagueResultService::class)->officialize($category->fresh(), $admin);
        $this->assertNotNull(app(VerifyLeagueOfficialResult::class)->verifyStored($result->id));
        $expected = [
            'equal instants' => [],
            'clock moves back at resolution' => ['anchor_recorded_after_resolution'],
            'later revision recorded before the closure' => ['later_revision_recorded_before_resolution'],
        ][$case];
        $resolution = (array) DB::table('league_incident_resolutions')->where('game_match_id', $orphan->id)->sole();
        $journal = DB::table('game_match_result_revisions')->where('game_match_id', $orphan->id)->get()->map(fn ($row): array => (array) $row)->all();
        $this->assertSame($expected, LeagueIncidentEvidence::temporalDiagnostics(['game_match_id' => (int) $resolution['game_match_id'],
            'revision_sequence' => (int) $resolution['revision_sequence']] + $resolution, $journal));
        if ($expected === []) {
            Log::shouldNotHaveReceived('warning');
        } else {
            Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context['game_match_id'] === $orphan->id
                && $context['diagnostics'] === $expected)->atLeast()->once();
        }
    }

    public static function clockDiscontinuities(): array
    {
        return array_map(fn (string $case): array => [$case], array_combine($cases = [
            'equal instants', 'clock moves back at resolution', 'later revision recorded before the closure',
        ], $cases));
    }

    public function test_the_pure_rule_uses_only_the_journal_and_reports_clock_discrepancies_as_diagnostics(): void
    {
        $state = fn (array $reports): string => json_encode(['reports' => array_map(fn (int $id): array => ['id' => $id], $reports)]);
        $rev = fn (int $sequence, string $digest, string $time, array $before, array $after, ?int $report = null, ?int $withdrawal = null,
            int $match = 5, int $category = 1): array => [
                'category_id' => $category, 'game_match_id' => $match, 'revision_sequence' => $sequence, 'revision_digest' => str_repeat($digest, 64),
                'event_kind' => $withdrawal !== null ? 'withdrawal_not_played' : ($report !== null ? 'report_submitted' : 'admin_status_changed'),
                'cause_withdrawal_id' => $withdrawal, 'causal_payload' => json_encode(['details' => $report === null ? [] : ['report_id' => $report]]),
                'before_state_payload' => $state($before), 'after_state_payload' => $state($after), 'recorded_at' => '2027-01-01 10:00:'.$time,
            ];
        // Match 5: status change, report 40 submitted, status change, withdrawal.
        // Times deliberately non-monotone: acceptance must ignore them.
        $journal = [
            $rev(1, 'a', '05.000000', [], []), $rev(2, 'b', '01.000000', [], [40], 40), $rev(3, 'c', '09.000000', [40], [40]),
            $rev(4, 'd', '00.000000', [40], [40], withdrawal: 7), $rev(1, 'e', '00.000000', [], [], match: 6, category: 2),
        ];
        $report = fn (int $sequence, ?string $digest, string $time = '03.000000', int $id = 40, int $match = 5): array => [
            'category_id' => 1, 'game_match_id' => $match, 'evidence_type' => 'result_report', 'result_report_id' => $id,
            'reschedule_request_id' => null, 'revision_sequence' => $sequence,
            'revision_digest' => $digest === null ? null : str_repeat($digest, 64), 'resolved_at' => '2027-01-01 10:00:'.$time,
        ];
        $request = fn (int $sequence, ?string $digest, int $match = 5): array => ['evidence_type' => 'reschedule_request',
            'result_report_id' => null, 'reschedule_request_id' => 9, 'game_match_id' => $match] + $report($sequence, $digest);

        foreach ([
            'ancla en la introducción del reporte' => [$report(2, 'b'), true],
            'ancla anterior legítima tras más revisiones' => [$report(3, 'c'), true],
            'retroceso del reloj en la resolución' => [$report(3, 'c', '00.500000'), true],
            'igualdad de instantes' => [$report(3, 'c', '09.000000'), true],
            'solicitud con ancla cero' => [$request(0, null), true],
            'solicitud con ancla anterior' => [$request(1, 'a'), true],
            'ancla cero sin diario' => [$request(0, null, 7), true],
            'reporte anterior al diario con ancla cero' => [$report(0, null, id: 41, match: 8), true],
            'reporte anclado antes de su introducción' => [$report(1, 'a'), false],
            'reporte con ancla cero tras su introducción' => [$report(0, null), false],
            'reporte ausente del estado anclado' => [$report(3, 'c', id: 99), false],
            'ancla en la retirada' => [$report(4, 'd'), false],
            'solicitud anclada en la retirada' => [$request(4, 'd'), false],
            'digest incorrecto' => [$report(3, 'f'), false],
            'secuencia inexistente' => [$report(5, 'c'), false],
            'revisión ajena por partido' => [$request(1, 'e'), false],
            'forma: cero con digest' => [$request(0, 'a'), false],
            'forma: secuencia sin digest' => [$request(1, null), false],
        ] as $name => [$resolution, $expected]) {
            $this->assertSame($expected, LeagueIncidentEvidence::anchored($resolution, $journal), $name);
        }
        $foreignCategory = ['category_id' => 2] + $request(1, 'e', 6);
        $this->assertFalse(LeagueIncidentEvidence::anchored(['category_id' => 1] + $foreignCategory, $journal), 'ajena por categoría');
        $this->assertTrue(LeagueIncidentEvidence::anchored($foreignCategory, $journal), 'misma categoría');
        $duplicated = [...$journal, $rev(3, 'c', '09.000000', [40], [40])];
        $this->assertFalse(LeagueIncidentEvidence::anchored($report(3, 'c'), $duplicated), 'secuencia repetida');
        $legacy = [$rev(1, 'a', '05.000000', [41], [41], match: 8)];
        $this->assertTrue(LeagueIncidentEvidence::anchored($report(0, null, id: 41, match: 8), $legacy), 'reporte previo al diario');
        $this->assertFalse(LeagueIncidentEvidence::anchored($report(0, null, id: 42, match: 8), $legacy), 'reporte ausente antes del diario');

        $this->assertSame([], LeagueIncidentEvidence::temporalDiagnostics($report(2, 'b', '01.000000'), $journal));
        $this->assertSame(['anchor_recorded_after_resolution', 'later_revision_recorded_before_resolution'],
            LeagueIncidentEvidence::temporalDiagnostics($report(2, 'b', '00.500000'), [...array_slice($journal, 0, 2),
                $rev(3, 'c', '00.100000', [40], [40])]));
        $this->assertSame(['later_revision_recorded_before_resolution'], LeagueIncidentEvidence::temporalDiagnostics($report(2, 'b', '10.000000'), $journal));
    }

    /** @return array<string, mixed> */
    private function league(): array
    {
        $f = $this->createReadySinglesLeague(5, instrumented: true, completed: false);
        foreach ($f['players'] as $player) {
            CategoryRegistration::factory()->create(['category_id' => $f['category']->id, 'player_id' => $player->id, 'status' => 'approved']);
        }
        $entry = $f['matches']->first()->home_entry_id;
        $involves = fn (GameMatch $match): bool => in_array($entry, [$match->home_entry_id, $match->away_entry_id], true);

        return $f + ['admin' => $this->createActiveAdmin(), 'entry' => $entry,
            'own' => $f['matches']->filter($involves)->values(), 'others' => $f['matches']->reject($involves)->values()];
    }

    private function adminResult(Category $category, GameMatch $match, User $admin, string $status): void
    {
        $target = app(MatchResultService::class)->getTargetScore($match);
        $homeWins = $match->home_entry_id < $match->away_entry_id;
        [$home, $away] = $status === 'validated' ? [$homeWins ? $target : 6, $homeWins ? 6 : $target] : [null, null];
        app(MatchResultService::class)->updateFromAdmin($match, $category->id, CarbonImmutable::parse($match->scheduled_date),
            $match->venue_id, $status, $home, $away, $admin, AdministrativeMatchPrecondition::for($match));
    }

    private function resolve(Category $category, GameMatch $match, string $type): void
    {
        $service = app(LeagueIncidentResolutionService::class);
        $preview = $service->preview($category->id, $match->id, $type);
        $this->assertTrue($preview['eligible'], json_encode($preview['blockers']));
        $service->resolve($category->id, $match->id, $type, $this->createActiveAdmin(), 'Cierre administrativo', $preview['digest'], $preview['open_ids']);
    }

    /** Privileged insertion that bypasses the writer, as in the G0.5b reproduction. */
    private function forge(Category $category, GameMatch $match, int $sequence, ?string $digest, User $admin, string $type = 'reschedule_request'): void
    {
        // The open evidence as the coverage rule reads it, so only the anchor can differ.
        $row = app(LeagueIncidentResolutionService::class)->preview($category->id, $match->id, $type)['evidence'][0];
        $payload = ResultRevisionCanonicalJson::encode(LeagueIncidentEvidence::payload($type, $row));
        DB::table('league_incident_resolutions')->insert([
            'operation_id' => (string) Str::uuid(), 'category_id' => $category->id, 'game_match_id' => $match->id,
            'evidence_type' => $type, $type === 'reschedule_request' ? 'reschedule_request_id' : 'result_report_id' => $row['id'],
            'revision_sequence' => $sequence,
            'revision_digest' => $digest, 'evidence_payload' => $payload, 'evidence_digest' => hash('sha256', $payload),
            'actor_user_id' => $admin->id, 'actor_name_snapshot' => 'Admin', 'reason' => 'Cierre',
            'resolved_at' => CarbonImmutable::now()->format('Y-m-d H:i:s.u'),
        ]);
    }

    private function anchor(GameMatch $match): array
    {
        $row = DB::table('league_incident_resolutions')->where('game_match_id', $match->id)->sole();

        return [(int) $row->revision_sequence, $row->revision_digest];
    }

    private function journalHead(GameMatch $match): array
    {
        $row = DB::table('game_match_result_revisions')->where('game_match_id', $match->id)->orderByDesc('revision_sequence')->first();

        return $row === null ? [0, null] : [(int) $row->revision_sequence, $row->revision_digest];
    }

    private function tables(): array
    {
        $tables = ['category_entries', 'category_entry_withdrawals', 'category_entry_withdrawal_matches', 'game_matches',
            'game_match_result_revisions', 'league_incident_resolutions', 'category_official_results', 'category_official_league_rows'];

        return array_combine($tables, array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()
            ->map(fn ($row): array => (array) $row)->all(), $tables));
    }
}
