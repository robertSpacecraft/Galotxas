<?php

namespace Tests\Concerns;

use App\Models\Category;
use App\Models\GameMatch;
use App\Models\Round;
use App\Models\User;
use App\Services\CupCompetition\CupWithdrawalService;
use App\Services\GenerateCupService;
use App\Services\MatchResultService;
use App\Services\MatchWritePrecondition;
use App\Services\OfficializeLeagueResultService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

trait CreatesAccreditedCupFixture
{
    protected function accreditedCup(bool $doubles = false, int $count = 4, bool $draw = true): array
    {
        $league = $doubles ? $this->createReadyDoublesLeague($count, instrumented: true)
            : $this->createReadySinglesLeague($count, instrumented: true);
        $category = $league['category'];
        $admin = $this->createActiveAdmin();
        $official = app(OfficializeLeagueResultService::class)->officialize($category, $admin);
        if (! $draw) {
            return [$category, $admin, $league['entries'], $official];
        }
        app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $admin);
        $semis = $this->cupFixtures($category, 'semifinal');

        return [$category, $admin, $semis[0], $semis[1], $official];
    }

    protected function cupFixtures(Category $category, string $stage): array
    {
        return GameMatch::query()
            ->whereIn('round_id', Round::query()->where('category_id', $category->id)->where('type', 'cup')->where('stage', $stage)->select('id'))
            ->orderBy('id')->get()->all();
    }

    protected function cupResult(Category $category, GameMatch $match, User $admin, string $status = 'validated', int $target = 10): GameMatch
    {
        return app(MatchResultService::class)->updateFromAdmin($match, $category->id,
            CarbonImmutable::parse($match->getRawOriginal('scheduled_date')), $match->venue_id, $status,
            $status === 'scheduled' ? null : $target, $status === 'scheduled' ? null : 4, $admin,
            app(MatchWritePrecondition::class)->token($match->fresh(), false));
    }

    protected function confirmCupWithdrawal(Category $category, User $admin, int $entryId, ?int $affected = null): array
    {
        $withdrawals = app(CupWithdrawalService::class);
        $preview = $withdrawals->preview($category->id, $entryId, $affected);

        return $withdrawals->confirm($category->id, $entryId, $admin, 'Lesión', $preview['digest'], $affected);
    }

    protected function cupDatabaseRows(string $table): array
    {
        return DB::table($table)->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
    }
}
