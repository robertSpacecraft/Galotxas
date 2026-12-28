<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CategoryAgeGroup;
use App\Enums\CategoryGender;
use App\Enums\CategoryStatus;
use App\Http\Controllers\Concerns\HandlesScheduleMutationErrors;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreCategoryRequest;
use App\Http\Requests\Admin\UpdateCategoryRequest;
use App\Http\Responses\CategoryDeletionResponse;
use App\Http\Responses\ScheduleMutationResponse;
use App\Models\Category;
use App\Models\CategoryRegistration;
use App\Models\Championship;
use App\Models\ChampionshipRegistrationRequest;
use App\Models\Venue;
use App\Services\Admin\CategoryOfficialResultsPresentationService;
use App\Services\CategoryArchiveService;
use App\Services\CategoryMutationService;
use App\Services\CupCompetition\CupMatchSportingState;
use App\Services\GenerateCupService;
use App\Services\MatchWritePrecondition;
use App\Services\OfficialResultProtectedDeletionService;
use App\Services\Ranking\BuildCategoryRankingService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class CategoryController extends Controller
{
    use HandlesScheduleMutationErrors;

    public function index(Championship $championship)
    {
        $championship->loadMissing('season');
        $categories = $championship->categories()
            ->addSelect(['has_archive_history' => DB::table('category_archive_events')
                ->select('id')->whereColumn('category_id', 'categories.id')->limit(1)])
            ->orderBy('level')->get();

        return view('admin.categories.index', compact('championship', 'categories'));
    }

    public function create(Championship $championship)
    {
        $championship->loadMissing('season');

        return view('admin.categories.create', [
            'championship' => $championship,
            'category' => new Category([
                'championship_id' => $championship->id,
                'status' => CategoryStatus::PENDING->value,
            ]),
            'ageGroupOptions' => CategoryAgeGroup::cases(),
            'genderOptions' => CategoryGender::cases(),
            'levelOptions' => range(1, 10),
            'statusOptions' => CategoryStatus::cases(),
            'defaultStatus' => CategoryStatus::PENDING->value,
        ]);
    }

    public function store(StoreCategoryRequest $request, Championship $championship, CategoryMutationService $mutations)
    {
        $validated = $request->validated();

        $mutations->create($championship, $validated, $request->file('image'), $request->user());

        return redirect()
            ->route('admin.championships.categories', $championship)
            ->with('success', 'Categoría creada');
    }

    public function show(
        Category $category,
        BuildCategoryRankingService $rankingService,
        CategoryOfficialResultsPresentationService $officialResults,
        CategoryArchiveService $archive,
    ) {
        $category->load([
            'championship.season',
            'registrations.player.user',
            'teams.players.user',
            'entries.player.user',
            'entries.team.players.user',
            'rounds.matches' => fn ($query) => CupMatchSportingState::select($query),
            'rounds.matches.homeEntry.player.user',
            'rounds.matches.homeEntry.team.players.user',
            'rounds.matches.awayEntry.player.user',
            'rounds.matches.awayEntry.team.players.user',
            'rounds.matches.venue',
        ]);

        if ($category->archived_at === null) {
            $forms = app(MatchWritePrecondition::class)->forms(
                $category->rounds->flatMap(fn ($round) => $round->matches->modelKeys()),
                ['homeEntry.player.user', 'homeEntry.team.players.user', 'awayEntry.player.user', 'awayEntry.team.players.user', 'venue'],
            );
            foreach ($category->rounds as $round) {
                $round->setRelation('matches', new Collection(
                    $round->matches->map(fn ($match) => $forms->get($match->id)?->match)->filter()->all(),
                ));
            }
        }

        $registrations = $category->registrations;

        $registeredIds = $registrations->pluck('player_id');

        $championshipId = $category->championship_id;

        $assignedInChampionshipIds = CategoryRegistration::query()
            ->whereHas('category', function ($query) use ($championshipId) {
                $query->where('championship_id', $championshipId);
            })
            ->pluck('player_id');

        $availablePlayers = ChampionshipRegistrationRequest::query()
            ->with(['player.user'])
            ->where('championship_id', $championshipId)
            ->where('status', 'approved')
            ->whereNotNull('player_id')
            ->whereNotIn('player_id', $assignedInChampionshipIds)
            ->get()
            ->pluck('player')
            ->filter()
            ->unique('id')
            ->sortBy(function ($player) {
                return $player->nickname ?: trim(($player->user->name ?? '').' '.($player->user->lastname ?? ''));
            })
            ->values();

        $teams = $category->teams;

        $assignedPlayerIds = $teams
            ->flatMap(function ($team) {
                return $team->players->pluck('id');
            })
            ->unique()
            ->values();

        $teamSelectablePlayers = $registrations
            ->filter(fn ($registration) => $registration->status === 'approved')
            ->map(fn ($registration) => $registration->player)
            ->filter(fn ($player) => ! $assignedPlayerIds->contains($player->id))
            ->values();

        $leagueRounds = $category->rounds
            ->where('type', 'league')
            ->sortBy('order')
            ->values();

        $cupRounds = $category->rounds
            ->where('type', 'cup')
            ->sortBy('order')
            ->values();

        $hasCompetitionMatches = $category->rounds
            ->contains(fn ($round): bool => $round->matches->isNotEmpty());

        $venues = Venue::orderBy('id')->get();

        $categoryRanking = $rankingService->build($category);

        return view('admin.categories.show', [
            'category' => $category,
            'registrations' => $registrations,
            'availablePlayers' => $availablePlayers,
            'teams' => $teams,
            'teamSelectablePlayers' => $teamSelectablePlayers,
            'leagueRounds' => $leagueRounds,
            'venues' => $venues,
            'categoryRanking' => $categoryRanking,
            'cupRounds' => $cupRounds,
            'hasCompetitionMatches' => $hasCompetitionMatches,
            'officialResults' => $officialResults->prepare($category),
            'archiveEvents' => $archive->historyFor($category),
        ]);
    }

    public function edit(Category $category)
    {
        $category->loadMissing('championship.season');

        return view('admin.categories.edit', [
            'championship' => $category->championship,
            'category' => $category,
            'ageGroupOptions' => CategoryAgeGroup::cases(),
            'genderOptions' => CategoryGender::cases(),
            'levelOptions' => range(1, 10),
            'statusOptions' => CategoryStatus::cases(),
            'defaultStatus' => CategoryStatus::PENDING->value,
        ]);
    }

    public function update(UpdateCategoryRequest $request, Category $category, CategoryMutationService $mutations)
    {
        $validated = $request->validated();

        $category = $mutations->update($category, $validated, $request->file('image'), $request->boolean('remove_image'));

        return redirect()
            ->route('admin.championships.categories', $category->championship)
            ->with('success', 'Categoría actualizada');
    }

    public function destroy(
        Request $request,
        Category $category,
        OfficialResultProtectedDeletionService $deletions,
        CategoryDeletionResponse $response,
    ) {
        $championship = $category->championship;

        if ($failure = $response->delete($request, $category, $deletions)) {
            return $failure;
        }

        return redirect()
            ->route('admin.championships.categories', $championship)
            ->setSession($request->session())
            ->with('success', 'Categoría eliminada');
    }

    // Para generar la copa:
    public function generateCup(Request $request, Category $category, GenerateCupService $cupService, ScheduleMutationResponse $response)
    {
        try {
            $cupService->generateSemifinalsFromOfficialLeague($category, $request->user());
        } catch (Throwable $failure) {
            return $response->fromCupRootFailure($request, $failure, [
                Category::class => (int) $category->id,
                Championship::class => (int) $category->championship_id,
            ], $cupService);
        }

        return back()->with('success', 'Semifinales de copa generadas correctamente.');
    }

    public function deleteCup(Request $request, Category $category, GenerateCupService $cupService, ScheduleMutationResponse $response)
    {
        try {
            $cupService->deleteCup($category);
        } catch (Throwable $failure) {
            return $response->fromCupRootFailure($request, $failure, [
                Category::class => (int) $category->id,
                Championship::class => (int) $category->championship_id,
            ], $cupService);
        }

        return back()->with('success', 'Copa eliminada correctamente.');
    }

    public function generateFinals(Request $request, Category $category, GenerateCupService $cupService, ScheduleMutationResponse $response)
    {
        try {
            $cupService->generateFinals($category, $request->user());
        } catch (Throwable $failure) {
            return $response->fromCupRootFailure($request, $failure, [
                Category::class => (int) $category->id,
                Championship::class => (int) $category->championship_id,
            ], $cupService);
        }

        return back()->with('success', 'Final y 3º/4º generados correctamente.');
    }
}
