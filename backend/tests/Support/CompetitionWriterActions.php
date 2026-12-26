<?php

namespace Tests\Support;

use App\Http\Controllers\Admin\CategoryRegistrationController;
use App\Http\Controllers\Admin\CategoryTeamController;
use App\Models\Category;
use App\Models\GameMatch;
use App\Models\User;
use App\Services\CategoryEntryService;
use App\Services\GenerateCupService;
use App\Services\GenerateLeagueScheduleService;
use App\Services\MatchRescheduleRequestService;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use App\Services\ProfilePhotoService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Shared by the parent test and a separately bootstrapped PHP service caller. */
class CompetitionWriterActions
{
    public static function run(array $payload): void
    {
        if ($payload['operation'] === 'register') {
            $request = Request::create('/', 'POST', ['player_id' => $payload['player']]);
            app(CategoryRegistrationController::class)->store(
                $request, Category::findOrFail($payload['category']), app(CategoryEntryService::class),
            );
            if (session('error') !== null) {
                throw new InvalidArgumentException(session('error'));
            }

            return;
        }
        if ($payload['operation'] === 'delete-user') {
            app(ProfilePhotoService::class)->deleteUser(User::findOrFail($payload['user']));

            return;
        }
        if (in_array($payload['operation'], ['league', 'cup', 'ensure', 'delete-entry', 'delete-team', 'team'], true)) {
            $category = Category::findOrFail($payload['category']);
            if ($payload['operation'] === 'league') {
                app(GenerateLeagueScheduleService::class)->generate($category->championship);
            } elseif ($payload['operation'] === 'cup') {
                app(GenerateCupService::class)->generateSemifinals($category);
            } elseif ($payload['operation'] === 'ensure') {
                $entries = app(CategoryEntryService::class);
                app(GenerateLeagueScheduleService::class)->changeComposition($category,
                    fn ($lock) => $entries->ensureForPlayer($lock, $payload['player']), newPlayerIds: [$payload['player']]);
            } elseif ($payload['operation'] === 'team') {
                $request = Request::create('/', 'POST', [
                    'name' => 'Pareja nueva', 'front_player_id' => $payload['player'],
                    'back_player_id' => $payload['partner'],
                ]);
                app(CategoryTeamController::class)->store($request, $category, app(CategoryEntryService::class));
                if (session('error') !== null) {
                    throw new InvalidArgumentException(session('error'));
                }
            } else {
                DB::transaction(function () use ($payload, $category): void {
                    $entries = app(CategoryEntryService::class);
                    $lock = $entries->lockForParticipantMutation($category);
                    match ($payload['operation']) {
                        'delete-entry' => $entries->deleteForPlayer($lock, $payload['player']),
                        'delete-team' => $entries->deleteForTeam($lock, $payload['team']),
                    };
                });
            }

            return;
        }
        $match = GameMatch::findOrFail($payload['match']);
        $user = User::findOrFail($payload['user']);
        $target = app(MatchResultService::class)->getTargetScore($match);
        match ($payload['operation']) {
            'admin' => app(MatchResultService::class)->updateFromAdmin(
                $match, $match->round->category_id, Carbon::parse('2027-07-02 17:00:00'),
                $payload['venue'], 'validated', $target, 0, $user, writePrecondition: $payload['write_precondition'] ?? AdministrativeMatchPrecondition::for($match)),
            'validate' => app(MatchResultService::class)->validateExistingResult($match, $user, writePrecondition: $payload['write_precondition'] ?? AdministrativeMatchPrecondition::for($match)),
            'conflict' => app(MatchResultService::class)->resolveConflict($match, $target, 0, $user, writePrecondition: $payload['write_precondition'] ?? AdministrativeMatchPrecondition::for($match)),
            'report' => app(MatchResultReportService::class)->submitReport($match, $user, $target, 0, 'Reporte conservado', confirmed: true),
            'request' => app(MatchRescheduleRequestService::class)->submitRequest(
                $match, $user, '2027-07-03', '18:00', $payload['venue'], $payload['comment'] ?? 'Solicitud conservada',
            ),
            'confirm' => app(MatchRescheduleRequestService::class)->confirmRequest($match, $user),
        };
    }
}
