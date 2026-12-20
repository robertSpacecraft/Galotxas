<?php

namespace App\Services\Admin;

use App\Enums\OfficialResultCompetitionPart;
use App\Enums\OfficialResultStatus;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Services\CupCompetition\CupOfficialResultWorkflow;
use App\Services\CupCompetition\CupOfficialSchemaResolver;
use App\Services\CupCompetition\VerifyCupOfficialResult;
use App\Services\EvaluateLeagueOfficializationReadinessService;
use App\Services\LeagueCompetition\LeagueOfficialSourceV2;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class CategoryOfficialResultsPresentationService
{
    public function __construct(
        private readonly EvaluateLeagueOfficializationReadinessService $leagueReadiness,
        private readonly CupOfficialResultWorkflow $cupReadiness,
        private readonly OfficialResultReadinessIssueFormatter $issues,
        private readonly VerifyLeagueOfficialResult $verifier,
        private readonly VerifyCupOfficialResult $cupVerifier,
        private readonly CupOfficialSchemaResolver $cupSchemas,
    ) {}

    /**
     * @return array{
     *     parts: array<string, array{
     *         label: string,
     *         current: CategoryOfficialResult|null,
     *         ready: bool,
     *         issues: list<string>
     *     }>,
     *     history: Collection<int, CategoryOfficialResult>
     * }
     */
    public function prepare(Category $category): array
    {
        [$history, $invalidLeagueHistory] = DB::transaction(function () use ($category): array {
            Category::query()->whereKey($category->id)->sharedLock()->firstOrFail();
            $history = $this->history($category);
            $invalid = [];
            foreach ($history->where('competition_part', OfficialResultCompetitionPart::LEAGUE) as $result) {
                try {
                    $this->verifier->verifyStored($result->id);
                } catch (OfficialResultSourceIntegrityException $error) {
                    report($error);
                    $invalid[] = $result->id;
                }
            }

            return [$history->except($invalid), $invalid !== []];
        });

        $leagueCurrent = $this->current($history, OfficialResultCompetitionPart::LEAGUE);
        $cupCurrent = $this->current($history, OfficialResultCompetitionPart::CUP);

        return [
            'parts' => [
                OfficialResultCompetitionPart::LEAGUE->value => $invalidLeagueHistory
                    ? ['label' => 'Liga', 'current' => null, 'ready' => false,
                        'issues' => $this->issues->format(OfficialResultCompetitionPart::LEAGUE, [['code' => 'league_history_integrity', 'context' => []]])]
                    : $this->leagueState($category, $leagueCurrent),
                OfficialResultCompetitionPart::CUP->value => $this->cupState($category, $cupCurrent),
            ],
            'history' => $history,
        ];
    }

    /** @return array{result: CategoryOfficialResult, schema: string} */
    public function leagueDetail(Category $category, CategoryOfficialResult $result, bool $loadProjections = true): array
    {
        return DB::transaction(function () use ($category, $result, $loadProjections): array {
            Category::query()->whereKey($category->id)->sharedLock()->firstOrFail();
            $current = $category->officialResults()->league()->whereKey($result->id)->firstOrFail();
            $schema = $this->verifier->verifyStored($current->id) === null ? 'league-source-v1' : LeagueOfficialSourceV2::SCHEMA;
            if ($loadProjections) {
                $current->load([
                    'leagueRows' => fn ($query) => $query->orderBy('position'),
                    'matchSnapshots' => fn ($query) => $query->orderBy('source_game_match_id'),
                ]);
            }

            return ['result' => $current, 'schema' => $schema];
        });
    }

    public function cupDetail(Category $category, CategoryOfficialResult $result, bool $loadProjections = true): array
    {
        return DB::transaction(function () use ($category, $result, $loadProjections): array {
            Category::query()->whereKey($category->id)->sharedLock()->firstOrFail();
            $current = $category->officialResults()->cup()->whereKey($result->id)->firstOrFail();
            $schema = $this->cupSchemas->resolve($current->id);
            $positions = $schema === CupOfficialSchemaResolver::V2
                ? $this->cupVerifier->verify($current->id)['participants']
                : [];
            if ($loadProjections) {
                $current->load([
                    'cupWinner',
                    'matchSnapshots' => fn ($query) => $query
                        ->orderByRaw("case stage when 'semifinal' then 1 when 'final' then 2 else 3 end")
                        ->orderBy('source_game_match_id'),
                ]);
            }

            return ['result' => $current, 'schema' => $schema, 'positions' => $positions];
        });
    }

    private function history(Category $category): Collection
    {
        return CategoryOfficialResult::query()
            ->where('category_id', $category->id)
            ->orderByRaw("case competition_part when 'league' then 1 when 'cup' then 2 else 3 end")
            ->orderByDesc('version')
            ->get();
    }

    /** @param Collection<int, CategoryOfficialResult> $history */
    private function current(
        Collection $history,
        OfficialResultCompetitionPart $part,
    ): ?CategoryOfficialResult {
        return $history->first(
            fn (CategoryOfficialResult $result): bool => $result->competition_part === $part
                && $result->status === OfficialResultStatus::OFFICIAL,
        );
    }

    /**
     * @return array{label: string, current: CategoryOfficialResult|null, ready: bool, issues: list<string>}
     */
    private function leagueState(
        Category $category,
        ?CategoryOfficialResult $current,
    ): array {
        if ($current !== null) {
            return $this->officialState('Liga', $current);
        }

        $readiness = $this->leagueReadiness->evaluate($category);

        return [
            'label' => 'Liga',
            'current' => null,
            'ready' => $readiness->isReady(),
            'issues' => $this->issues->format(
                OfficialResultCompetitionPart::LEAGUE,
                $readiness->safeIssues(),
            ),
        ];
    }

    /**
     * @return array{label: string, current: CategoryOfficialResult|null, ready: bool, issues: list<string>}
     */
    private function cupState(
        Category $category,
        ?CategoryOfficialResult $current,
    ): array {
        if ($current !== null) {
            return $this->officialState('Copa', $current);
        }

        try {
            $readiness = $this->cupReadiness->evaluate($category);
        } catch (OfficialResultSourceIntegrityException|CompetitionTransactionFailureException $error) {
            report($error);

            return ['label' => 'Copa', 'current' => null, 'ready' => false,
                'issues' => $this->issues->format(OfficialResultCompetitionPart::CUP, [['code' => 'cup_source_integrity', 'context' => []]])];
        }

        return [
            'label' => 'Copa',
            'current' => null,
            'ready' => $readiness->isReady(),
            'issues' => $this->issues->format(
                OfficialResultCompetitionPart::CUP,
                $readiness->safeIssues(),
            ),
        ];
    }

    /**
     * @return array{label: string, current: CategoryOfficialResult, ready: false, issues: array{}}
     */
    private function officialState(
        string $label,
        CategoryOfficialResult $current,
    ): array {
        return [
            'label' => $label,
            'current' => $current,
            'ready' => false,
            'issues' => [],
        ];
    }
}
