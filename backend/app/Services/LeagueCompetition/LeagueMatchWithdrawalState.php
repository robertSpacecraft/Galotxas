<?php

namespace App\Services\LeagueCompetition;

use App\Models\GameMatch;
use App\Services\CategoryEntryWithdrawalService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

/**
 * G0.4 presentation of a League withdrawal cancellation, read from its typed
 * evidence in the same statement as the fixture. Never infers it from status:
 * an ordinary cancellation keeps its own meaning. No reason or actor leaves here.
 */
final class LeagueMatchWithdrawalState
{
    public static function select(Builder|Relation $query): Builder|Relation
    {
        return $query->addSelect([
            'league_withdrawal_action' => DB::table('category_entry_withdrawal_matches')
                ->whereColumn('game_match_id', 'game_matches.id')->select('action')->limit(1),
            'league_withdrawn_entry' => DB::table('category_entry_withdrawal_matches as cause')
                ->join('category_entry_withdrawals as withdrawal', 'withdrawal.id', '=', 'cause.withdrawal_id')
                ->whereColumn('cause.game_match_id', 'game_matches.id')->select('withdrawal.category_entry_id')->limit(1),
        ]);
    }

    /** @return array{outcome: string, withdrawn_side: ?string, upcoming: bool}|null */
    public static function project(GameMatch $match): ?array
    {
        $attributes = $match->getAttributes();
        $action = $attributes['league_withdrawal_action'] ?? null;
        if (! in_array($action, ['not_played', 'legacy_annulled'], true)) {
            return null;
        }
        $raw = $attributes['scheduled_date'] ?? null;
        $scheduled = $raw === null ? null : CarbonImmutable::parse($raw, CategoryEntryWithdrawalService::SCHEDULE_TIMEZONE);

        return [
            'outcome' => $action,
            'withdrawn_side' => match ((int) ($attributes['league_withdrawn_entry'] ?? 0)) {
                (int) $match->home_entry_id => 'home',
                (int) $match->away_entry_id => 'away',
                default => null,
            },
            'upcoming' => $action === 'not_played' && $scheduled !== null && $scheduled->isFuture(),
        ];
    }

    public static function label(GameMatch $match): ?string
    {
        $state = self::project($match);
        if ($state === null) {
            return null;
        }

        return match (true) {
            $state['outcome'] === 'legacy_annulled' => 'Resultado anulado por retirada',
            $state['upcoming'] => 'No se disputará · Retirada',
            default => 'No disputado por retirada',
        };
    }
}
