<?php

namespace Tests\Feature;

use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Models\GameMatch;
use App\Models\Venue;
use App\Services\CategoryEntryWithdrawalService;
use App\Services\GenerateLeagueScheduleService;
use App\Services\LeagueCompetition\LeagueOfficialSourceV2;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use App\Services\LeagueIncident\LeagueIncidentResolutionService;
use App\Services\MatchRescheduleRequestService;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use App\Services\LeagueCompetition\LoadLeagueCompetitionSource;
use App\Services\OfficializeLeagueResultService;
use App\Services\ReopenLeagueResultService;
use App\Services\ResultRevisionCanonicalJson as Json;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\AncestorRaceTestCase;

/**
 * G0.4: the additive `incident_resolutions` key of league-source-v2. The nine
 * earlier vectors keep their bytes; this vector freezes resolved incidents.
 */
final class LeagueIncidentEvidenceV2Test extends AncestorRaceTestCase
{
    private const VECTOR = 'tests/Fixtures/official-results/league-source-v2-incidents.json';

    private const DIGEST = 'c4a4221388988f359be22690ca718b6dddc5778e2e849e4987b98d2fc46003af';

    public function test_incident_vector_is_issued_and_reconstructed_from_real_sources(): void
    {
        DB::connection()->getSchemaBuilder()->withoutForeignKeyConstraints(function (): void {
            foreach (['seasons', 'championships', 'categories', 'category_entries', 'players', 'teams', 'rounds', 'users', 'venues',
                'game_matches', 'league_category_geneses', 'league_generation_manifests', 'game_match_result_revisions',
                'match_result_reports', 'match_reschedule_requests', 'league_incident_resolutions',
                'category_entry_withdrawals', 'category_entry_withdrawal_observations', 'category_entry_withdrawal_matches',
                'category_entry_withdrawal_confirmation_versions'] as $table) {
                DB::table($table)->truncate();
            }
        });
        $f = $this->leagueWithResolvedIncidents();
        $result = app(OfficializeLeagueResultService::class)->officialize($f['category']->id, $f['admin']);
        $payload = app(VerifyLeagueOfficialResult::class)->verify($result->id, LeagueOfficialSourceV2::SCHEMA)['payload'];
        $canonical = Json::encode($payload);
        $this->assertSame(file_get_contents(base_path(self::VECTOR)), $canonical);
        $this->assertSame(self::DIGEST, $result->source_digest);
        $resolved = collect($payload['fixtures'])->filter(fn (array $fixture): bool => isset($fixture['incident_resolutions']));
        $this->assertSame(['genuine_eligible', 'not_played'], $resolved->pluck('outcome')->sort()->values()->all());
        $this->assertSame(['reschedule_request', 'result_report'], $resolved->flatMap(fn (array $fixture) => array_column(array_column($fixture['incident_resolutions'], 'evidence'), 'type'))->sort()->values()->all());
        $this->assertSame([], array_intersect(['reason', 'actor_user_id', 'actor_name_snapshot', 'resolved_at', 'operation_id', 'comment'], $this->keys($payload)));
    }

    public function test_request_copy_is_bound_to_the_official_aggregate_independently_of_live_rows(): void
    {
        $f = $this->leagueWithResolvedIncidents();
        $result = app(OfficializeLeagueResultService::class)->officialize($f['category']->id, $f['admin']);
        $source = DB::table('category_official_result_sources')->where('official_result_id', $result->id)->sole();
        $this->assertSame($result->source_digest, $source->payload_digest);
        $this->assertSame(hash('sha256', $source->canonical_payload), $source->payload_digest);
        $payload = app(LeagueOfficialSourceV2::class)->decode($source->canonical_payload);
        $row = DB::table('league_incident_resolutions')->whereNotNull('reschedule_request_id')->sole();
        $request = (array) DB::table('match_reschedule_requests')->where('id', $row->reschedule_request_id)->sole();
        $copies = collect($payload['fixtures'])->flatMap(fn (array $fixture) => array_map(
            fn (array $copy) => $copy + ['fixture' => $fixture['id']], $fixture['incident_resolutions'] ?? []));

        // One copy per closed request, keyed by the immutable resolution row and its request.
        $copy = $copies->filter(fn (array $copy) => $copy['evidence']['type'] === 'reschedule_request')->sole();
        $this->assertSame($copies->pluck('id')->unique()->count(), $copies->count());
        $this->assertSame([(int) $row->id, (int) $row->game_match_id, (int) $row->reschedule_request_id, $row->evidence_digest, (int) $row->revision_sequence],
            [$copy['id'], $copy['fixture'], $copy['evidence']['id'], $copy['evidence_digest'], $copy['revision_sequence']]);
        $this->assertSame($row->evidence_payload, Json::encode($copy['evidence']));
        $this->assertSame(hash('sha256', $row->evidence_payload), $copy['evidence_digest']);
        foreach (['id', 'game_match_id', 'user_id', 'player_id', 'side', 'requested_scheduled_date', 'requested_venue_id', 'status'] as $field) {
            $this->assertEquals($request[$field], $copy['evidence'][$field], $field);
        }

        // The historical verifier never reads the live request: a later live change
        // cannot alter the issued aggregate, while a new classification rejects it.
        $verified = app(VerifyLeagueOfficialResult::class)->verify($result->id, LeagueOfficialSourceV2::SCHEMA);
        DB::table('match_reschedule_requests')->where('id', $row->reschedule_request_id)->update(['status' => 'validated']);
        $this->assertSame($verified['payload'], app(VerifyLeagueOfficialResult::class)->verify($result->id, LeagueOfficialSourceV2::SCHEMA)['payload']);
        $this->assertSame($source->canonical_payload, DB::table('category_official_result_sources')->where('official_result_id', $result->id)->value('canonical_payload'));
        app(ReopenLeagueResultService::class)->reopen($f['category']->id, $f['admin'], 'Reapertura de prueba', $result->id);
        $live = app(LoadLeagueCompetitionSource::class)->read($f['category']->id);
        $this->assertNotSame('ready', $live->status);
        $this->assertStringContainsString('inconsistent_incident_resolution', json_encode($live->diagnostics, JSON_THROW_ON_ERROR));
        $this->assertSame($verified['payload'], app(VerifyLeagueOfficialResult::class)->verify($result->id, LeagueOfficialSourceV2::SCHEMA)['payload']);
    }

    public static function damage(): array
    {
        return array_map(fn (string $case): array => [$case], ['removed', 'evidence', 'digest', 'anchor', 'foreign', 'empty', 'duplicate', 'scores', 'player']);
    }

    #[DataProvider('damage')]
    public function test_decode_rejects_incomplete_foreign_or_discordant_resolutions(string $case): void
    {
        $payload = json_decode(file_get_contents(base_path(self::VECTOR)), true, flags: JSON_THROW_ON_ERROR);
        $report = array_key_first(array_filter($payload['fixtures'], fn (array $fixture): bool => $fixture['outcome'] === 'not_played' && isset($fixture['incident_resolutions'])));
        $other = array_key_first(array_filter($payload['fixtures'], fn (array $fixture, int $key): bool => $key !== $report, ARRAY_FILTER_USE_BOTH));
        $row = &$payload['fixtures'][$report]['incident_resolutions'][0];
        $rehash = function () use (&$row): void {
            $row['evidence_digest'] = Json::digest($row['evidence']);
        };
        switch ($case) {
            case 'removed':
                unset($payload['fixtures'][$report]['incident_resolutions']);
                break;
            case 'evidence':
                $row['evidence']['status'] = 'validated';
                break;
            case 'digest':
                $row['evidence_digest'] = str_repeat('a', 64);
                break;
            case 'anchor':
                $row['revision_sequence'] = count($payload['fixtures'][$report]['revisions']);
                break;
            case 'foreign':
                $row['evidence']['game_match_id'] = $payload['fixtures'][$other]['id'];
                $rehash();
                break;
            case 'empty':
                $payload['fixtures'][$report]['incident_resolutions'] = [];
                break;
            case 'duplicate':
                $payload['fixtures'][$report]['incident_resolutions'][] = $row;
                break;
            case 'scores':
                $row['evidence']['home_score'] = 3;
                $rehash();
                break;
            case 'player':
                $row['evidence']['player_id'] = 999999;
                $rehash();
                break;
        }
        unset($row);
        $this->expectException(OfficialResultSourceIntegrityException::class);
        app(LeagueOfficialSourceV2::class)->decode(Json::encode($payload));
    }

    public function test_earlier_vectors_never_carry_the_additive_key(): void
    {
        foreach (['singles', 'manifested', 'doubles', 'precalendar'] as $scenario) {
            $bytes = file_get_contents(base_path('tests/Fixtures/official-results/league-source-v2-'.$scenario.'.json'));
            $this->assertStringNotContainsString('incident_resolutions', $bytes);
            app(LeagueOfficialSourceV2::class)->decode($bytes);
        }
    }

    private function leagueWithResolvedIncidents(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 12:00:00', 'Europe/Madrid'));
        $counter = 0;
        Str::createUuidsUsing(static function () use (&$counter) {
            return Uuid::fromString(sprintf('10000000-0000-4000-8000-%012d', ++$counter));
        });
        try {
            $f = $this->writerFixture('singles', false);
            $category = $f['category'];
            Venue::factory()->create(['court_number' => 3]);
            app(GenerateLeagueScheduleService::class)->generate($category->championship);
            $retired = $f['entries'][0]->id;
            $results = app(MatchResultService::class);
            $incidents = app(LeagueIncidentResolutionService::class);
            $own = GameMatch::query()->where(fn ($q) => $q->where('home_entry_id', $retired)->orWhere('away_entry_id', $retired))->orderBy('id')->get();
            $orphan = $own[1];
            app(MatchResultReportService::class)->submitReport($orphan, $orphan->homeEntry->player->user, 10, 4, 'Comentario privado');
            $orphan = $orphan->fresh();
            $results->updateFromAdmin($orphan, $category->id, CarbonImmutable::parse($orphan->scheduled_date), $orphan->venue_id,
                'scheduled', null, null, $f['admin'], AdministrativeMatchPrecondition::for($orphan));
            $requested = GameMatch::query()->where('home_entry_id', '!=', $retired)->where('away_entry_id', '!=', $retired)->orderBy('id')->firstOrFail();
            app(MatchRescheduleRequestService::class)->submitRequest($requested, $requested->homeEntry->player->user, '2027-08-20', '18:00', $requested->venue_id);
            foreach (GameMatch::orderBy('id')->get() as $match) {
                if ($match->status->value !== 'scheduled' || ($match->id !== $own[0]->id && in_array($retired, [$match->home_entry_id, $match->away_entry_id], true))) {
                    continue;
                }
                $score = $results->getTargetScore($match);
                $homeWins = $match->home_entry_id < $match->away_entry_id;
                $results->updateFromAdmin($match, $category->id, CarbonImmutable::parse($match->scheduled_date), $match->venue_id,
                    'validated', $homeWins ? $score : 8, $homeWins ? 8 : $score, $f['admin'], AdministrativeMatchPrecondition::for($match));
            }
            foreach ([[$orphan->id, 'result_report'], [$requested->id, 'reschedule_request']] as [$matchId, $type]) {
                $preview = $incidents->preview($category->id, $matchId, $type);
                $this->assertTrue($preview['eligible'], json_encode($preview['blockers']));
                $incidents->resolve($category->id, $matchId, $type, $f['admin'], 'Incidencia cerrada', $preview['digest'], $preview['open_ids']);
            }
            $service = app(CategoryEntryWithdrawalService::class);
            $preview = $service->preview($category->id, $retired);
            $this->assertTrue($preview['eligible'], json_encode($preview['blocked']));
            $service->confirm($category->id, $retired, $f['admin'], 'Abandono comunicado', $preview['digest'], true,
                array_column($preview['proposed_not_played'], 'id'), attestPastOrUndatedNotPlayed: true);

            return $f;
        } finally {
            Str::createUuidsNormally();
        }
    }

    private function keys(array $value): array
    {
        $keys = [];
        $walk = function (array $node) use (&$walk, &$keys): void {
            foreach ($node as $key => $child) {
                if (is_string($key)) {
                    $keys[] = $key;
                }
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($value);

        return array_values(array_unique($keys));
    }
}
