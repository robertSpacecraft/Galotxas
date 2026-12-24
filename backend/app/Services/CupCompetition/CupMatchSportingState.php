<?php

namespace App\Services\CupCompetition;

use App\Enums\GameMatchStatus;
use App\Models\GameMatch;
use App\Services\LeagueCompetition\LeagueMatchWithdrawalState;
use App\Services\VenueOccupancyPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

final class CupMatchSportingState
{
    /**
     * Read the effective immutable resolution in the same statement as the fixture.
     * G0.4: every sporting-state read also projects the League withdrawal evidence.
     */
    public static function select(Builder|Relation $query): Builder|Relation
    {
        return LeagueMatchWithdrawalState::select($query)->addSelect([
            'cup_accredited' => DB::table('rounds as fixture_round')
                ->join('cup_draw_sources as draw', 'draw.category_id', '=', 'fixture_round.category_id')
                ->join('rounds as semifinal', 'semifinal.id', '=', 'draw.semifinal_round_id')
                ->whereColumn('fixture_round.id', 'game_matches.round_id')
                ->whereColumn('semifinal.category_id', 'fixture_round.category_id')
                ->where('fixture_round.type', 'cup')->where('fixture_round.phase', 'cup')
                ->selectRaw('1')->limit(1),
            'cup_resolution' => DB::table('cup_withdrawal_resolutions')
                ->whereColumn('game_match_id', 'game_matches.id')
                ->orderByDesc('id')->select('kind')->limit(1),
            'cup_first_withdrawn_entry' => DB::table('cup_withdrawal_resolutions as resolution')
                ->join('cup_withdrawals as cause', 'cause.id', '=', 'resolution.first_withdrawal_id')
                ->whereColumn('resolution.game_match_id', 'game_matches.id')
                ->where('resolution.kind', 'walkover')->select('cause.category_entry_id')->limit(1),
        ]);
    }

    public static function project(GameMatch $match): ?array
    {
        $attributes = $match->getAttributes();
        $resolution = $attributes['cup_resolution'] ?? null;
        if (($attributes['cup_accredited'] ?? null) === null && $resolution === null) {
            return null;
        }

        $status = $match->status;
        $outcome = $resolution ?? match ($status) {
            GameMatchStatus::VALIDATED => 'played',
            GameMatchStatus::SUBMITTED, GameMatchStatus::UNDER_REVIEW => 'pending_report',
            default => 'pending',
        };
        $winningSide = null;
        if ($outcome === 'walkover') {
            $winningSide = match ((int) ($attributes['cup_first_withdrawn_entry'] ?? 0)) {
                (int) $match->home_entry_id => 'away',
                (int) $match->away_entry_id => 'home',
                default => null,
            };
        }

        return [
            'outcome' => $outcome,
            'playable' => $outcome === 'pending' && $status === GameMatchStatus::SCHEDULED,
            'winning_side' => $winningSide,
            // G0.5b-FIX2: whether the fixture effectively holds its court under
            // the existing occupancy policy. A kept date alone proves nothing.
            'venue_reserved' => app(VenueOccupancyPolicy::class)->occupies(
                $status,
                $match->venue_id === null ? null : (int) $match->venue_id,
                $match->scheduled_date,
            ),
        ];
    }

    public static function isResolved(GameMatch $match): bool
    {
        return isset($match->getAttributes()['cup_resolution']);
    }

    public static function resolutionLabel(GameMatch $match): ?string
    {
        return match ($match->getAttributes()['cup_resolution'] ?? null) {
            'walkover' => 'Resuelto por retirada',
            'double_withdrawal' => 'Impedido por doble retirada',
            default => null,
        };
    }
}
