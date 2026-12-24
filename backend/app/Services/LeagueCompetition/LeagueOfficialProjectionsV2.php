<?php

namespace App\Services\LeagueCompetition;

use App\Services\LeagueCompetition\LeagueOfficialSourceV2 as Source;
use App\Services\PublicPlayerIdentityService;
use App\Services\ResultRevisionCanonicalJson as Json;

final class LeagueOfficialProjectionsV2
{
    public const IDENTITY = ['identity_projection', 'display_name_snapshot', 'public_display_name', 'public_anonymized_at'];

    public static function participant(array $entry): array
    {
        $withdrawal = $entry['withdrawal'];

        return self::coordinates($entry) + [
            'members_payload' => Json::encode($entry['members']), 'cohort_member' => (int) $entry['cohort_member'],
            'eligible' => (int) $entry['eligible'], 'withdrawal_id' => $withdrawal['id'] ?? null,
            'observation_id' => $withdrawal['observation_id'] ?? null, 'withdrawal_context' => $withdrawal['context'] ?? null,
        ];
    }

    public static function ranking(array $ranking, array $entry): array
    {
        unset($ranking['entry_id']);

        return self::coordinates($entry) + $ranking;
    }

    public static function matches(array $source): array
    {
        $rows = [];
        foreach ($source['fixtures'] as $fixture) {
            if (in_array($fixture['outcome'], ['genuine_eligible', 'genuine_withdrawn'], true)) {
                $rows[] = [
                    'source_game_match_id' => $fixture['id'], 'source_round_id' => $fixture['round_id'], 'stage' => 'matchday',
                    'home_entry_id' => $fixture['home_entry_id'], 'away_entry_id' => $fixture['away_entry_id'],
                    'home_score' => $fixture['state']['home_score'], 'away_score' => $fixture['state']['away_score'],
                    'winner_entry_id' => $fixture['state']['winner_entry_id'],
                ];
            }
        }

        return $rows;
    }

    public static function identity(array $row): array
    {
        $display = $row['display_name_snapshot'];
        $public = $row['public_display_name'];
        Source::assert(is_string($display) && is_string($public) && preg_match('/[^\p{Z}\s]/u', $display) === 1
            && preg_match('/[^\p{Z}\s]/u', $public) === 1 && mb_strlen($display) <= 255 && mb_strlen($public) <= 255
            && $row['public_anonymized_at'] === null, 'proyección de identidad registrada');
        Source::assert(match ($row['identity_projection']) {
            'alias' => $row['entry_type'] === 'player' && $public === $display,
            'name_initial' => $row['entry_type'] === 'player' && preg_match('/^.+ [^\s]+\.$/uD', $public) === 1,
            'anonymous' => $row['entry_type'] === 'player' && $public === PublicPlayerIdentityService::NEUTRAL_LABEL,
            'team_name' => $row['entry_type'] === 'team' && ($public === $display
                || ($public === 'Equipo' && $display === 'Equipo #'.$row['source_entry_id'])),
            default => false,
        }, 'tipo de proyección pública');

        return array_intersect_key($row, array_flip(self::IDENTITY));
    }

    private static function coordinates(array $entry): array
    {
        return ['source_entry_id' => $entry['id'], 'entry_type' => $entry['entry_type'],
            'source_player_id' => $entry['player_id'], 'source_team_id' => $entry['team_id']];
    }
}
