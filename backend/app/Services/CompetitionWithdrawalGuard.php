<?php

namespace App\Services;

use App\Exceptions\OfficialResultMutationBlockedException;
use App\Models\GameMatch;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Current reads only: caller-owned REPEATABLE READ snapshots may predate a withdrawal. */
class CompetitionWithdrawalGuard
{
    public const PROTECTED_MATCH = 'La evidencia de retirada del partido debe conservarse sin cambios.';

    public const PROTECTED_CUP_MATCH = 'La retirada de Copa protege este partido y su historial.';

    public function __construct(
        private readonly OfficialResultMutationGuard $officialGuard,
        private readonly OfficialResultLockService $locks,
    ) {}

    public function lockAndGuardMatch(GameMatch $match, bool $guardOfficialResults = true): GameMatch
    {
        // Never lock a match before its category. Withdrawal confirm owns the
        // same mutex and cannot pass us between these reads and the write.
        $locked = $this->officialGuard->lockAndGuardMatch($match, $guardOfficialResults);
        $this->assertMatchWritable($locked);

        return $locked;
    }

    /** The guards of lockAndGuardMatch() without locks, for a read that offers a write. */
    public function allowsMatchForRead(GameMatch $match): bool
    {
        try {
            $this->officialGuard->assertMatchAllowedForRead($match);
            $this->assertMatchWritable($match, lock: false);
        } catch (InvalidArgumentException|OfficialResultMutationBlockedException) {
            return false;
        }

        return true;
    }

    private function assertMatchWritable(GameMatch $match, bool $lock = true): void
    {
        $this->assertEntriesWritable([$match->home_entry_id, $match->away_entry_id], $lock);
        $this->assertMatchesReplaceable([$match->id], cup: $match->round->type === 'cup', lock: $lock);
        if ($match->round->type === 'cup' && $match->round->stage === 'semifinal'
            && $this->current(DB::table('cup_draw_sources')->where('semifinal_round_id', $match->round_id), $lock)->first(['id']) !== null
            && $this->current(DB::table('rounds')->where('category_id', $match->round->category_id)->where('type', 'cup')->where('phase', 'cup')
                ->whereIn('stage', ['final', 'third_place'])->orderBy('id'), $lock)->first(['id']) !== null) {
            throw new InvalidArgumentException('Las fases posteriores ya conservan el cuadro derivado de esta semifinal.');
        }
    }

    private function current(Builder $query, bool $lock): Builder
    {
        return $lock ? $query->lockForUpdate() : $query;
    }

    /** Caller holds the owning categories and competition rows, before entries/evidence. */
    public function assertEntriesWritable(iterable $entryIds, bool $lock = true): void
    {
        if ($lock) {
            $this->locks->assertInsideTransaction();
        }
        $ids = collect($entryIds)->unique()->sort()->values()->all();
        $entries = $this->current(DB::table('category_entries')->whereIn('id', $ids)->orderBy('id'), $lock)->get();
        $withdrawals = $this->current(DB::table('category_entry_withdrawals')->whereIn('category_entry_id', $ids)
            ->orderBy('id'), $lock)->get(['id']);

        if ($entries->contains('status', CategoryEntryService::WITHDRAWN) || $withdrawals->isNotEmpty()) {
            throw new InvalidArgumentException('La retirada de un participante protege este partido y su historial.');
        }
    }

    /** Evidence protects even an inconsistent match whose live entries/status were changed. */
    public function assertMatchesReplaceable(iterable $matchIds, bool $cup = false, bool $lock = true): void
    {
        if ($lock) {
            $this->locks->assertInsideTransaction();
        }
        $ids = collect($matchIds)->all();
        if ($this->current(DB::table('category_entry_withdrawal_matches')->whereIn('game_match_id', $ids)
            ->orderBy('id'), $lock)->get(['id'])->isNotEmpty()) {
            throw new InvalidArgumentException(self::PROTECTED_MATCH);
        }
        if ($cup && ($this->current(DB::table('cup_withdrawals')->whereIn('source_game_match_id', $ids)->orderBy('id'), $lock)->first(['id']) !== null
            || $this->current(DB::table('cup_withdrawal_resolutions')->whereIn('game_match_id', $ids)->orderBy('id'), $lock)->first(['id']) !== null)) {
            throw new InvalidArgumentException(self::PROTECTED_CUP_MATCH);
        }
    }

    /** Prevent a new team entry from bypassing withdrawal by reusing its members. */
    public function assertTeamPlayersWritable(int $categoryId, iterable $playerIds): void
    {
        $this->locks->assertInsideTransaction();
        // Participant writers already hold category -> competition -> entries,
        // teams and members. Restrict this recheck to the same category.
        $entries = DB::table('category_entries')->where('category_id', $categoryId)
            ->orderBy('id')->lockForUpdate()->get(['id', 'team_id']);
        $members = DB::table('team_members')->whereIn('team_id', $entries->pluck('team_id')->filter()->all())
            ->whereIn('player_id', collect($playerIds)->all())
            ->orderBy('id')->lockForUpdate()->get(['team_id']);
        $this->assertEntriesWritable($entries->whereIn('team_id', $members->pluck('team_id')->all())->pluck('id'));
    }

    /** G0.3 must define Cup qualification after withdrawal; do not infer a policy here. */
    public function assertCupGenerationAllowed(int $categoryId): void
    {
        $this->locks->assertInsideTransaction();
        $ids = DB::table('category_entries')->where('category_id', $categoryId)
            ->orderBy('id')->lockForUpdate()->pluck('id');
        $this->assertEntriesWritable($ids);
    }
}
