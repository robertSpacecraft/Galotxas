<?php

namespace App\Services\CupCompetition;

use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Services\MatchScoreRulesService;
use InvalidArgumentException;

/** Frozen sporting projection for cup-source-v2, shared with the accredited live draw. */
final class CupSportingProgress
{
    public const LATER_STAGES = ['final', 'third_place'];

    public static function targetScore(string $modality): int
    {
        return match ($modality) {
            'singles' => 10,
            'doubles' => 12,
            default => throw new OfficialResultSourceIntegrityException('Modalidad de Copa incoherente.'),
        };
    }

    public function evaluate(string $modality, array $semifinals, array $fixtures, array $withdrawals): array
    {
        $semis = [];
        foreach ($semifinals as $match) {
            $causes = array_filter($withdrawals, fn (array $row): bool => $row['effective_stage'] === 'semifinal'
                && $row['source_game_match_id'] === $match['id']);
            $semis[] = $this->outcome($modality, $match, $causes);
        }

        $later = [];
        $positions = [];
        if (count(array_filter($semis, fn (array $result): bool => $result['winner_entry_id'] !== null)) === 2) {
            foreach (self::LATER_STAGES as $stage) {
                $pair = array_column($semis, $stage === 'final' ? 'winner_entry_id' : 'loser_entry_id');
                $match = $fixtures[$stage] ?? ['id' => null, 'stage' => $stage, 'entry_ids' => $pair, 'status' => 'scheduled'];
                self::require($match['entry_ids'] === $pair, 'emparejamiento de '.$stage);
                $causes = array_filter($withdrawals, fn (array $row): bool => in_array($row['category_entry_id'], $pair, true)
                    && ($row['effective_stage'] === $stage || ($stage === 'third_place' && $row['effective_stage'] === 'semifinal')));
                $result = $later[$stage] = $this->outcome($modality, $match, $causes);
                if ($result['match_id'] !== null && $result['winner_entry_id'] !== null) {
                    $first = $stage === 'final' ? 1 : 3;
                    foreach ([$result['winner_entry_id'], $result['loser_entry_id']] as $offset => $entryId) {
                        $positions[] = [
                            'position' => $first + $offset, 'entry_id' => $entryId,
                            'match_id' => $result['match_id'], 'source' => $result['outcome'],
                            'withdrawal_ids' => $result['withdrawal_ids'],
                        ];
                    }
                }
            }
        } else {
            self::require($fixtures === [], 'rondas posteriores sin semifinales resueltas');
        }

        $impediments = [];
        foreach ([...$semis, ...array_values($later)] as $result) {
            if ($result['outcome'] === 'double_withdrawal') {
                $impediments[] = [
                    'code' => 'double_withdrawal', 'stage' => $result['stage'], 'match_id' => $result['match_id'],
                    'entry_ids' => $result['entry_ids'], 'withdrawal_ids' => $result['withdrawal_ids'],
                ];
            }
        }

        return ['semifinals' => $semis, 'later' => $later, 'positions' => $positions, 'impediments' => $impediments,
            'classification_complete' => count($positions) === 4 && $impediments === []];
    }

    public static function players(array $participant): array
    {
        return $participant['entry_type'] === 'player' ? [$participant['player_id']] : array_column($participant['members'], 'player_id');
    }

    public function assertWithdrawalScopes(int $drawId, array $fixtures, array $participants, array $withdrawals): void
    {
        foreach ($withdrawals as $row) {
            $entryId = $row['category_entry_id'];
            $source = $fixtures[$row['source_game_match_id']] ?? null;
            $stage = $row['effective_stage'];
            self::require($row['cup_draw_source_id'] === $drawId && $source !== null && isset($participants[$entryId])
                && in_array($entryId, $source['entry_ids'], true) && ($row['affected_player_id'] === null
                    || in_array($row['affected_player_id'], self::players($participants[$entryId]), true)), 'retirada fuera del cuadro');
            if ($source['stage'] !== $stage) {
                self::require($source['stage'] === 'semifinal' && $source['status'] === 'validated'
                    && $stage === ($source['winner_entry_id'] === $entryId ? 'final' : 'third_place'), 'fase de efectos de la retirada');
            }
        }

    }

    public function assertResolutions(array $progress, array $withdrawals, array $resolutions): void
    {
        $outcomes = array_column(array_filter([...$progress['semifinals'], ...array_values($progress['later'])],
            fn (array $result): bool => $result['match_id'] !== null && $result['withdrawal_ids'] !== []), null, 'match_id');
        $rows = [];
        foreach ($resolutions as $row) {
            $outcome = $outcomes[$row['game_match_id']] ?? null;
            self::require($outcome !== null, 'resolución sin causa efectiva');
            $causes = $outcome['withdrawal_ids'];
            $kind = $row['kind'];
            $expectedSecond = $kind === 'walkover' ? null : ($causes[1] ?? null);
            self::require($row['first_withdrawal_id'] === $causes[0] && $row['second_withdrawal_id'] === $expectedSecond
                && ($kind === 'walkover' || ($kind === $outcome['outcome'] && $expectedSecond !== null)), 'resolución y causas discordantes');
            $latestCause = $withdrawals[$expectedSecond ?? $causes[0]];
            self::require($row['resolved_at'] >= $latestCause['withdrawn_at'], 'resolución anterior a la causa');
            $rows[$row['game_match_id']][$kind] = $row;
        }

        foreach ($outcomes as $matchId => $outcome) {
            $kind = $outcome['outcome'];
            self::require(isset($rows[$matchId][$kind]), 'falta una resolución efectiva');
            if ($kind === 'double_withdrawal') {
                $previous = $rows[$matchId]['walkover'] ?? null;
                $causes = array_intersect_key($withdrawals, array_flip($outcome['withdrawal_ids']));
                $affectedExistingMatch = in_array($matchId, array_column($causes, 'source_game_match_id'), true);
                self::require($affectedExistingMatch === ($previous !== null)
                    && ($previous === null || ($previous['id'] < $rows[$matchId][$kind]['id']
                        && $previous['resolved_at'] <= $rows[$matchId][$kind]['resolved_at'])), 'secuencia de doble retirada');
            }
        }
    }

    private function outcome(string $modality, array $match, array $causes): array
    {
        $entryIds = $match['entry_ids'];
        $withdrawn = array_column($causes, 'category_entry_id');
        $causeIds = array_column($causes, 'id');
        sort($causeIds, SORT_NUMERIC);
        self::require(count(array_unique($withdrawn)) === count($withdrawn)
            && array_diff($withdrawn, $entryIds) === [], 'causas ajenas a un partido');
        $winner = $loser = null;
        $status = $match['status'];
        if ($status === 'validated') {
            self::require($causeIds === [], 'resultado genuino y resolución en el mismo partido');
            try {
                MatchScoreRulesService::validateVersionOne(self::targetScore($modality), $match['home_score'], $match['away_score']);
            } catch (InvalidArgumentException) {
                throw new OfficialResultSourceIntegrityException('Tanteo de Copa incoherente.');
            }
            $winner = $entryIds[$match['home_score'] > $match['away_score'] ? 0 : 1];
            self::require($match['winner_entry_id'] === $winner, 'ganador del partido validado');
            $loser = $this->opponent($entryIds, $winner);
            $outcome = 'played';
        } elseif (in_array($status, ['submitted', 'under_review'], true)) {
            self::require($causeIds === [], 'reporte pendiente y resolución en el mismo partido');
            $outcome = 'pending_report';
        } else {
            self::require(in_array($status, ['scheduled', 'postponed', 'cancelled'], true)
                && ($match['home_score'] ?? null) === null && ($match['away_score'] ?? null) === null
                && ($match['winner_entry_id'] ?? null) === null && ($match['submitted_by'] ?? null) === null
                && ($match['validated_by'] ?? null) === null, 'partido sin resultado');
            $outcome = match (count($causeIds)) {
                0 => 'pending',
                1 => 'walkover',
                2 => 'double_withdrawal',
            };
            if ($outcome === 'walkover') {
                $loser = $withdrawn[0];
                $winner = $this->opponent($entryIds, $loser);
            }
        }

        return [
            'match_id' => $match['id'], 'stage' => $match['stage'], 'entry_ids' => $entryIds, 'outcome' => $outcome,
            'winner_entry_id' => $winner, 'loser_entry_id' => $loser, 'withdrawal_ids' => $causeIds,
        ];
    }

    private function opponent(array $entryIds, int $entryId): int
    {
        return $entryIds[$entryIds[0] === $entryId ? 1 : 0];
    }

    public static function require(bool $valid, string $field): void
    {
        if (! $valid) {
            throw new OfficialResultSourceIntegrityException('Evidencia deportiva de Copa incoherente: '.$field.'.');
        }
    }
}
