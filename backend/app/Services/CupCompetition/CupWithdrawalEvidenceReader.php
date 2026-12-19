<?php

namespace App\Services\CupCompetition;

use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Exceptions\ResultRevisionIntegrityException;
use App\Models\GameMatch;
use App\Models\Round;
use App\Services\GameMatchResultRevisionWriter;
use App\Services\ResultRevisionCanonicalJson as Json;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Reads the accredited bracket and verifies effective resolutions against their immutable causes. */
final class CupWithdrawalEvidenceReader
{
    public function __construct(
        private readonly CupDrawReader $draws,
        private readonly CupQualificationReader $qualification,
        private readonly CupSportingProgress $sport,
        private readonly GameMatchResultRevisionWriter $matchRevisions,
    ) {}

    // Caller holds Category, current officials, competition rows and composition.
    public function readLocked(int $categoryId, array $structure): ?array
    {
        $draws = $this->draws->read($categoryId);
        $draw = $draws['current'];
        $historicalIds = array_map(fn (array $old): int => (int) $old['row']['id'], $draws['historical']);
        CupSportingProgress::require(! DB::table('cup_withdrawals')->whereIntegerInRaw('cup_draw_source_id', $historicalIds)->exists(),
            'un cuadro con retiradas ha desaparecido');
        if ($draw === null) {
            return null;
        }

        $qualification = $this->qualification->read($categoryId);
        $payload = $draw['payload'];
        CupSportingProgress::require($qualification->usable(), 'clasificación oficial vinculada al cuadro');
        foreach (['category', 'league', 'classification', 'participants', 'renunciations'] as $field) {
            CupSportingProgress::require(Json::encode($qualification->$field) === Json::encode($payload[$field]), $field.' del cuadro');
        }

        $rounds = $structure['rounds']->filter(fn (Round $round): bool => $round->type === 'cup' || $round->phase === 'cup');
        $semifinals = [];
        $later = [];
        foreach ($rounds as $round) {
            CupSportingProgress::require($round->type === 'cup' && $round->phase === 'cup', 'ronda ajena al cuadro');
            $matches = $structure['matches']->where('round_id', $round->id)->sortBy('id')->values()
                ->map(fn (GameMatch $match): array => $this->fixture($round, $match))->all();
            if ($round->stage === 'semifinal') {
                CupSportingProgress::require((int) $round->id === $payload['semifinal']['round_id'] && $semifinals === []
                    && count($matches) === 2, 'semifinales del cuadro');
                $semifinals = $matches;
            } else {
                CupSportingProgress::require(in_array($round->stage, CupSportingProgress::LATER_STAGES, true)
                    && ! isset($later[$round->stage]) && count($matches) === 1, 'fases posteriores del cuadro');
                $later[$round->stage] = $matches[0];
            }
        }
        CupSportingProgress::require(count($semifinals) === 2 && in_array(count($later), [0, 2], true), 'rondas incompletas');
        $fixtures = array_column([...$semifinals, ...array_values($later)], null, 'id');
        $matchIds = array_keys($fixtures);
        $drawId = (int) $draw['row']['id'];
        $withdrawals = $this->lockedRows('cup_withdrawals', fn (Builder $query) => $query
            ->where('cup_draw_source_id', $drawId)->orWhereIntegerInRaw('source_game_match_id', $matchIds));
        $resolutions = $this->lockedRows('cup_withdrawal_resolutions', fn (Builder $query) => $query
            ->whereIntegerInRaw('game_match_id', $matchIds)->orWhereIntegerInRaw('first_withdrawal_id', array_keys($withdrawals))
            ->orWhereIntegerInRaw('second_withdrawal_id', array_keys($withdrawals)));
        $reports = $this->lockedRows('match_result_reports', fn (Builder $query) => $query->whereIntegerInRaw('game_match_id', $matchIds));
        $revisions = $this->verifiedMatchRevisions($structure, $matchIds);
        $participants = array_intersect_key(array_column($payload['participants'], null, 'id'),
            array_flip(array_column($payload['selection'], 'entry_id')));
        foreach ($withdrawals as $row) {
            $entryId = $row['category_entry_id'];
            $source = $fixtures[$row['source_game_match_id']] ?? null;
            $stage = $row['effective_stage'];
            CupSportingProgress::require($row['cup_draw_source_id'] === $drawId && $source !== null && isset($participants[$entryId])
                && in_array($entryId, $source['entry_ids'], true) && ($row['affected_player_id'] === null
                    || in_array($row['affected_player_id'], self::players($participants[$entryId]), true)), 'retirada fuera del cuadro');
            if ($source['stage'] !== $stage) {
                CupSportingProgress::require($source['stage'] === 'semifinal' && $source['status'] === 'validated'
                    && $stage === ($source['winner_entry_id'] === $entryId ? 'final' : 'third_place'), 'fase de efectos de la retirada');
            }
        }

        $progress = $this->sport->evaluate($payload['category']['modality'], $semifinals, $later, $withdrawals);
        $this->assertResolutions($progress, $withdrawals, $resolutions);

        return ['draw' => $draw, 'participants' => $participants, 'semifinals' => $semifinals, 'later' => $later,
            'withdrawals' => $withdrawals, 'resolutions' => $resolutions, 'progress' => $progress,
            'reports' => $reports, 'revisions' => $revisions,
            'reschedules' => $this->lockedRows('match_reschedule_requests', fn (Builder $query) => $query->whereIntegerInRaw('game_match_id', $matchIds)),
        ];
    }

    public static function players(array $participant): array
    {
        return $participant['entry_type'] === 'player' ? [$participant['player_id']] : array_column($participant['members'], 'player_id');
    }

    /** @return array<int, array> */
    private function lockedRows(string $table, callable $scope, array $columns = ['*']): array
    {
        $ids = $scope(DB::table($table))->pluck('id')->all();

        return DB::table($table)->forceIndex('PRIMARY')->whereIntegerInRaw('id', $ids)->orderBy('id')
            ->lockForUpdate()->get($columns)->keyBy('id')->map(fn ($row): array => (array) $row)->all();
    }

    private function verifiedMatchRevisions(array $structure, array $matchIds): array
    {
        $revisions = [];
        foreach ($structure['matches']->whereIn('id', $matchIds)->sortBy('id') as $match) {
            try {
                $live = $this->matchRevisions->state($match, lock: false);
                // The caller already owns each fixture and its category. These
                // current RC reads avoid a second locking scan of the journal.
                $chain = $this->matchRevisions->verifiedChain($match, $live, lock: false);
            } catch (ResultRevisionIntegrityException) {
                throw new OfficialResultSourceIntegrityException('La evidencia de resultado genuino de Copa es incoherente.');
            }
            CupSportingProgress::require($match->status->value !== 'validated' || $chain !== [], 'resultado validado sin revisión genuina');
            $revisions[$match->id] = array_column($chain, 'revision_digest', 'id');
        }

        return $revisions;
    }

    private function fixture(Round $round, GameMatch $match): array
    {
        return [
            'id' => (int) $match->id, 'round_id' => (int) $round->id, 'stage' => $round->stage,
            'entry_ids' => [(int) $match->home_entry_id, (int) $match->away_entry_id], 'status' => $match->status->value,
            'home_score' => $match->home_score, 'away_score' => $match->away_score,
            'winner_entry_id' => $match->winner_entry_id, 'submitted_by' => $match->submitted_by, 'validated_by' => $match->validated_by,
            'scheduled_date' => $match->getRawOriginal('scheduled_date'), 'venue_id' => $match->venue_id,
        ];
    }

    private function assertResolutions(array $progress, array $withdrawals, array $resolutions): void
    {
        $outcomes = array_column(array_filter([...$progress['semifinals'], ...array_values($progress['later'])],
            fn (array $result): bool => $result['match_id'] !== null && $result['withdrawal_ids'] !== []), null, 'match_id');
        $rows = [];
        foreach ($resolutions as $row) {
            $outcome = $outcomes[$row['game_match_id']] ?? null;
            CupSportingProgress::require($outcome !== null, 'resolución sin causa efectiva');
            $causes = $outcome['withdrawal_ids'];
            $kind = $row['kind'];
            $expectedSecond = $kind === 'walkover' ? null : ($causes[1] ?? null);
            CupSportingProgress::require($row['first_withdrawal_id'] === $causes[0] && $row['second_withdrawal_id'] === $expectedSecond
                && ($kind === 'walkover' || ($kind === $outcome['outcome'] && $expectedSecond !== null)), 'resolución y causas discordantes');
            $latestCause = $withdrawals[$expectedSecond ?? $causes[0]];
            CupSportingProgress::require($row['resolved_at'] >= $latestCause['withdrawn_at'], 'resolución anterior a la causa');
            $rows[$row['game_match_id']][$kind] = $row;
        }

        foreach ($outcomes as $matchId => $outcome) {
            $kind = $outcome['outcome'];
            CupSportingProgress::require(isset($rows[$matchId][$kind]), 'falta una resolución efectiva');
            if ($kind === 'double_withdrawal') {
                $previous = $rows[$matchId]['walkover'] ?? null;
                $causes = array_intersect_key($withdrawals, array_flip($outcome['withdrawal_ids']));
                $affectedExistingMatch = in_array($matchId, array_column($causes, 'source_game_match_id'), true);
                CupSportingProgress::require($affectedExistingMatch === ($previous !== null)
                    && ($previous === null || ($previous['id'] < $rows[$matchId][$kind]['id']
                        && $previous['resolved_at'] <= $rows[$matchId][$kind]['resolved_at'])), 'secuencia de doble retirada');
            }
        }
    }
}
