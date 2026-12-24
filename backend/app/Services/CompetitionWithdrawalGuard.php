<?php

namespace App\Services;

use App\Models\GameMatch;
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
        $this->assertEntriesWritable([$locked->home_entry_id, $locked->away_entry_id]);
        $this->assertMatchesReplaceable([$locked->id], cup: $locked->round->type === 'cup');
        if ($locked->round->type === 'cup' && $locked->round->stage === 'semifinal'
            && DB::table('cup_draw_sources')->where('semifinal_round_id', $locked->round_id)->lockForUpdate()->first(['id']) !== null
            && DB::table('rounds')->where('category_id', $locked->round->category_id)->where('type', 'cup')->where('phase', 'cup')
                ->whereIn('stage', ['final', 'third_place'])->orderBy('id')->lockForUpdate()->first(['id']) !== null) {
            throw new InvalidArgumentException('Las fases posteriores ya conservan el cuadro derivado de esta semifinal.');
        }

        return $locked;
    }

    /** Caller holds the owning categories and competition rows, before entries/evidence. */
    public function assertEntriesWritable(iterable $entryIds): void
    {
        $this->locks->assertInsideTransaction();
        $ids = collect($entryIds)->unique()->sort()->values()->all();
        $entries = DB::table('category_entries')->whereIn('id', $ids)
            ->orderBy('id')->lockForUpdate()->get();
        $withdrawals = DB::table('category_entry_withdrawals')->whereIn('category_entry_id', $ids)
            ->orderBy('id')->lockForUpdate()->get(['id']);

        if ($entries->contains('status', CategoryEntryService::WITHDRAWN) || $withdrawals->isNotEmpty()) {
            throw new InvalidArgumentException('La retirada de un participante protege este partido y su historial.');
        }
    }

    /** Evidence protects even an inconsistent match whose live entries/status were changed. */
    public function assertMatchesReplaceable(iterable $matchIds, bool $cup = false): void
    {
        $this->locks->assertInsideTransaction();
        $ids = collect($matchIds)->all();
        if (DB::table('category_entry_withdrawal_matches')->whereIn('game_match_id', $ids)
            ->orderBy('id')->lockForUpdate()->get(['id'])->isNotEmpty()) {
            throw new InvalidArgumentException(self::PROTECTED_MATCH);
        }
        if ($cup && (DB::table('cup_withdrawals')->whereIn('source_game_match_id', $ids)->orderBy('id')->lockForUpdate()->first(['id']) !== null
            || DB::table('cup_withdrawal_resolutions')->whereIn('game_match_id', $ids)->orderBy('id')->lockForUpdate()->first(['id']) !== null)) {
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
