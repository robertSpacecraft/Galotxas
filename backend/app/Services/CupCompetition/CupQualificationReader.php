<?php

namespace App\Services\CupCompetition;

use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Services\LeagueCompetition\LeagueOfficialSourceV2;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use App\Services\OfficialResultLockService;
use App\Services\ResultRevisionCanonicalJson;
use Illuminate\Support\Facades\DB;

/**
 * B4.1 authority for Cup qualification. The caller owns a root transaction and
 * has already locked Category -> current official results -> rounds/matches ->
 * entries/teams/members. Reads are current reads on that pinned connection.
 * The League evidence is immutable; it is verified by value through c6.
 */
final class CupQualificationReader
{
    public function __construct(
        private readonly VerifyLeagueOfficialResult $verifier,
        private readonly OfficialResultLockService $locks,
    ) {}

    public function read(int $categoryId): CupQualification
    {
        $this->locks->assertInsideTransaction();
        $db = DB::connection();
        $category = $db->table('categories')->where('id', $categoryId)->first(['id', 'championship_id', 'archived_at']);
        $championship = $category === null ? null
            : $db->table('championships')->where('id', $category->championship_id)->first(['id', 'season_id', 'type']);
        if ($category === null || $championship === null || ! in_array($championship->type, ['singles', 'doubles'], true)) {
            throw new CompetitionScopeIntegrityException('cup_qualification_coordinates');
        }
        $coordinates = ['id' => (int) $category->id, 'championship_id' => (int) $championship->id,
            'season_id' => (int) $championship->season_id, 'modality' => (string) $championship->type];
        $renunciations = $this->renunciations($categoryId);
        $roots = $db->table('category_official_results')->where('category_id', $categoryId)
            ->where('competition_part', 'league')->where('status', 'official')->orderBy('id')->get(['id', 'version', 'source_digest']);
        if ($roots->count() > 1) {
            throw new OfficialResultSourceIntegrityException('Existe más de un resultado League vigente.');
        }
        if ($roots->isEmpty()) {
            return new CupQualification($coordinates, null, [], [], $renunciations, ['league_not_official']);
        }
        $root = $roots->sole();
        if (! $db->table('category_official_result_sources')->where('official_result_id', $root->id)->exists()) {
            return new CupQualification($coordinates, null, [], [], $renunciations, ['league_source_not_v2']);
        }
        try {
            $verified = $this->verifier->verify((int) $root->id, LeagueOfficialSourceV2::SCHEMA, connection: $db);
        } catch (OfficialResultSourceIntegrityException) {
            return new CupQualification($coordinates, null, [], [], $renunciations, ['league_source_unverifiable']);
        }
        $payload = $verified['payload'];
        if (ResultRevisionCanonicalJson::encode($payload['category']) !== ResultRevisionCanonicalJson::encode($coordinates)) {
            return new CupQualification($coordinates, null, [], [], $renunciations, ['league_source_live_mismatch']);
        }

        $league = self::leagueReference($verified['root']);
        [$classification, $participants] = self::eligibleFromVerifiedLeague($payload);
        $issues = $this->liveIdentityIssues($categoryId, $participants);

        return new CupQualification($coordinates, $league, $classification, $participants, $renunciations, $issues);
    }

    public static function leagueReference(array $root): array
    {
        return ['official_result_id' => $root['id'], 'version' => $root['version'],
            'source_schema' => LeagueOfficialSourceV2::SCHEMA, 'source_digest' => $root['source_digest']];
    }

    public static function eligibleFromVerifiedLeague(array $payload): array
    {
        $classification = array_map(static fn (array $row): array => ['position' => $row['position'], 'entry_id' => $row['entry_id']],
            $payload['classification']);
        $byId = array_column($payload['participants'], null, 'id');
        $participants = [];
        foreach ($classification as $row) {
            $participant = $byId[$row['entry_id']] ?? null;
            CupDrawSourceV1::assert($participant !== null && $participant['eligible'] === true, 'participante elegible de Liga');
            $participants[] = array_intersect_key($participant, array_flip(['id', 'entry_type', 'player_id', 'team_id', 'members']));
        }
        usort($participants, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);

        return [$classification, $participants];
    }

    /** @return list<array{id: int, entry_id: int, affected_player_id: ?int, league_official_result_id: int, league_position: int}> */
    private function renunciations(int $categoryId): array
    {
        $db = DB::connection();
        // Enumerate under the locked Category, then lock the primary keys only.
        $ids = $db->table('cup_renunciations')->where('category_id', $categoryId)->pluck('id')->all();
        $rows = $db->table('cup_renunciations')->whereIntegerInRaw('id', $ids)->orderBy('id')->lockForUpdate()
            ->get(['id', 'category_id', 'category_entry_id', 'affected_player_id', 'league_official_result_id', 'league_position']);
        $entries = $db->table('category_entries')->whereIntegerInRaw('id', $rows->pluck('category_entry_id')->all())->pluck('category_id', 'id');

        return $rows->map(function ($row) use ($categoryId, $entries): array {
            if ((int) $row->category_id !== $categoryId || (int) ($entries[$row->category_entry_id] ?? 0) !== $categoryId) {
                throw new CompetitionScopeIntegrityException('cup_renunciation_scope');
            }

            return [
                'id' => (int) $row->id, 'entry_id' => (int) $row->category_entry_id,
                'affected_player_id' => $row->affected_player_id === null ? null : (int) $row->affected_player_id,
                'league_official_result_id' => (int) $row->league_official_result_id, 'league_position' => (int) $row->league_position,
            ];
        })->values()->all();
    }

    /** The frozen League identity must still describe the live entries the bracket will reference. */
    private function liveIdentityIssues(int $categoryId, array $participants): array
    {
        $db = DB::connection();
        $live = $db->table('category_entries')->whereIntegerInRaw('id', array_column($participants, 'id'))
            ->get(['id', 'category_id', 'entry_type', 'player_id', 'team_id', 'status'])->keyBy('id');
        foreach ($participants as $participant) {
            $entry = $live->get($participant['id']);
            if ($entry === null || (int) $entry->category_id !== $categoryId || $entry->status !== 'approved'
                || $entry->entry_type !== $participant['entry_type']
                || ($entry->player_id === null ? null : (int) $entry->player_id) !== $participant['player_id']
                || ($entry->team_id === null ? null : (int) $entry->team_id) !== $participant['team_id']) {
                return ['league_source_live_mismatch'];
            }
            if ($participant['entry_type'] === 'team') {
                $members = $db->table('team_members')->where('team_id', $participant['team_id'])->orderBy('player_id')
                    ->get(['player_id', 'role_in_team'])->map(fn ($member): array => ['player_id' => (int) $member->player_id, 'role' => (string) $member->role_in_team])->all();
                if ($members !== $participant['members']) {
                    return ['league_source_live_mismatch'];
                }
            }
        }

        return [];
    }
}
