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
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\TestCase;
use Throwable;

/**
 * G0.5b-FIX M01: a resolution counts as closed only when its causal anchor
 * names the head of its own match's revision journal at resolution time.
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
            'earlier revision that was not the head' => [1, $revisions[0]->revision_digest],
            'null anchor with prior revisions' => [0, null],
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
            'wrong digest', 'nonexistent sequence', 'foreign revision', 'earlier revision that was not the head', 'null anchor with prior revisions',
        ], $cases));
    }

    public function test_the_pure_rule_accepts_only_the_head_at_resolution_time(): void
    {
        $at = fn (string $time): string => '2027-01-01 10:00:'.$time;
        $chain = [
            ['category_id' => 1, 'game_match_id' => 5, 'revision_sequence' => 1, 'revision_digest' => str_repeat('a', 64), 'recorded_at' => $at('01.000000')],
            ['category_id' => 1, 'game_match_id' => 5, 'revision_sequence' => 2, 'revision_digest' => str_repeat('b', 64), 'recorded_at' => $at('03.000000')],
            ['category_id' => 2, 'game_match_id' => 6, 'revision_sequence' => 1, 'revision_digest' => str_repeat('c', 64), 'recorded_at' => $at('00.000000')],
        ];
        $anchor = fn (int $sequence, ?string $digest, string $resolvedAt, int $match = 5, int $category = 1): array => [
            'category_id' => $category, 'game_match_id' => $match, 'revision_sequence' => $sequence,
            'revision_digest' => $digest, 'resolved_at' => $at($resolvedAt),
        ];
        $this->assertTrue(LeagueIncidentEvidence::anchored($anchor(0, null, '00.500000'), $chain), 'nula válida');
        $this->assertTrue(LeagueIncidentEvidence::anchored($anchor(1, str_repeat('a', 64), '02.000000'), $chain), 'anterior legítima');
        $this->assertTrue(LeagueIncidentEvidence::anchored($anchor(2, str_repeat('b', 64), '04.000000'), $chain), 'cabeza');
        $this->assertTrue(LeagueIncidentEvidence::anchored($anchor(0, null, '09.000000', 7), $chain), 'nula sin revisiones');
        $this->assertTrue(LeagueIncidentEvidence::anchored($anchor(1, str_repeat('a', 64), '03.000000'), $chain), 'empate indecidible');
        $this->assertTrue(LeagueIncidentEvidence::anchored($anchor(1, str_repeat('a', 64), '01.000000'), $chain), 'mismo instante que el ancla');
        $this->assertFalse(LeagueIncidentEvidence::anchored($anchor(0, null, '02.000000'), $chain), 'nula incorrecta');
        $this->assertFalse(LeagueIncidentEvidence::anchored($anchor(1, str_repeat('a', 64), '04.000000'), $chain), 'anterior no cabeza');
        $this->assertFalse(LeagueIncidentEvidence::anchored($anchor(2, str_repeat('0', 64), '04.000000'), $chain), 'digest incorrecto');
        $this->assertFalse(LeagueIncidentEvidence::anchored($anchor(3, str_repeat('b', 64), '04.000000'), $chain), 'inexistente');
        $this->assertFalse(LeagueIncidentEvidence::anchored($anchor(1, str_repeat('c', 64), '04.000000'), $chain), 'ajena por partido');
        $this->assertFalse(LeagueIncidentEvidence::anchored($anchor(1, str_repeat('c', 64), '04.000000', 6), $chain), 'ajena por categoría');
        $this->assertFalse(LeagueIncidentEvidence::anchored($anchor(2, str_repeat('b', 64), '02.000000'), $chain), 'posterior a la resolución');
        $this->assertFalse(LeagueIncidentEvidence::anchored($anchor(0, str_repeat('a', 64), '00.500000'), $chain), 'forma');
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
    private function forge(Category $category, GameMatch $match, int $sequence, ?string $digest, User $admin): void
    {
        $row = app(LeagueIncidentResolutionService::class)->preview($category->id, $match->id, 'reschedule_request')['evidence'][0];
        $payload = ResultRevisionCanonicalJson::encode(LeagueIncidentEvidence::payload('reschedule_request', $row));
        DB::table('league_incident_resolutions')->insert([
            'operation_id' => (string) Str::uuid(), 'category_id' => $category->id, 'game_match_id' => $match->id,
            'evidence_type' => 'reschedule_request', 'reschedule_request_id' => $row['id'], 'revision_sequence' => $sequence,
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
