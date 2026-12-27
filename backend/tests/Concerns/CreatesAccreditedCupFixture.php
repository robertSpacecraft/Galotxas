<?php

namespace Tests\Concerns;

use App\Models\Category;
use App\Models\GameMatch;
use App\Models\Round;
use App\Models\User;
use App\Services\CupCompetition\CupRenunciationService;
use App\Services\CupCompetition\CupWithdrawalService;
use App\Services\GenerateCupService;
use App\Services\MatchResultService;
use App\Services\MatchWritePrecondition;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\OfficializeLeagueResultService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use Ramsey\Uuid\Uuid;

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

    /**
     * Accredited cup with both semifinals, the final and the third place validated.
     *
     * @return array{0: Category, 1: User, 2: GameMatch, 3: GameMatch, 4: GameMatch, 5: GameMatch}
     */
    protected function resolvedCup(): array
    {
        [$category, $admin, $first, $second] = $this->accreditedCup();
        $this->cupResult($category, $first, $admin);
        $this->cupResult($category, $second, $admin);
        app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category);
        [$final] = $this->cupFixtures($category, 'final');
        [$third] = $this->cupFixtures($category, 'third_place');
        $this->cupResult($category, $final, $admin);
        $this->cupResult($category, $third, $admin);

        return [$category, $admin, $first->fresh(), $second->fresh(), $final->fresh(), $third->fresh()];
    }

    /**
     * Deterministic B4.3a vector scenarios (played, renunciation, semi, later).
     * Callers restore the clock and UUID factory in their own finally block.
     *
     * @return array{0: Category, 1: User, 2: mixed, 3: GameMatch, 4: mixed}
     */
    protected function vectorScenario(bool $doubles, string $scenario, int $count): array
    {
        $reset = ['seasons', 'championships', 'categories', 'category_entries', 'players', 'users', 'teams', 'team_members',
            'venues', 'rounds', 'game_matches', 'game_match_result_revisions', 'match_result_reports',
            'category_official_results', 'category_official_result_sources', 'cup_draw_sources', 'cup_renunciations',
            'cup_withdrawals', 'cup_withdrawal_resolutions', 'league_category_geneses', 'league_generation_manifests',
            'cup_official_sources', 'cup_official_participants', 'category_official_result_match_snapshots'];
        DB::connection()->getSchemaBuilder()->withoutForeignKeyConstraints(function () use ($reset): void {
            foreach ($reset as $table) {
                DB::table($table)->truncate();
            }
        });
        $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00:00', 'UTC'));
        // Laravel draws one global UUID per notification sent, which would shift this frozen sequence.
        $this->app->instance(NotificationDispatcher::class, Mockery::mock(NotificationDispatcher::class)->shouldIgnoreMissing());
        $counter = 0;
        Str::createUuidsUsing(static function () use (&$counter) {
            return Uuid::fromString(sprintf('43000000-0000-4000-8000-%012d', ++$counter));
        });
        [$category, $admin, $entries, $league] = $this->accreditedCup($doubles, $count, draw: false);
        if ($scenario === 'renunciation') {
            $entry = $league->leagueRows()->where('position', 1)->sole()->source_entry_id;
            $renunciations = app(CupRenunciationService::class);
            $preview = $renunciations->preview($category->id, $entry);
            $renunciations->confirm($category->id, $entry, $admin, 'Renuncia de prueba', $preview['digest']);
        }
        app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $admin);
        [$first, $second] = $this->cupFixtures($category, 'semifinal');
        $target = $doubles ? 12 : 10;
        if ($scenario === 'semi') {
            $this->confirmCupWithdrawal($category, $admin, $first->home_entry_id);
        } else {
            $this->cupResult($category, $first, $admin, target: $target);
            if ($scenario === 'later') {
                // After a genuine semifinal but before the final is generated.
                $player = $first->homeEntry->team->players()->orderBy('players.id')->firstOrFail();
                $this->confirmCupWithdrawal($category, $admin, $first->home_entry_id, $player->id);
            }
        }
        $this->cupResult($category, $second, $admin, target: $target);
        app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category);
        [$final] = $this->cupFixtures($category, 'final');
        [$third] = $this->cupFixtures($category, 'third_place');
        if ($scenario === 'later') {
            $this->confirmCupWithdrawal($category, $admin, $third->away_entry_id);
        } else {
            $this->cupResult($category, $final, $admin, target: $target);
        }
        if (! in_array($scenario, ['semi', 'later'], true)) {
            $this->cupResult($category, $third, $admin, target: $target);
        }

        $minor = null;
        if ($scenario === 'played') {
            $minor = $entries->first()->player;
            $minor->update(['birth_date' => '2012-01-01']);
        }

        return [$category, $admin, $entries, $third, $minor];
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
