<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\CupParticipationException;
use App\Exceptions\InvalidOfficialResultActorException;
use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Http\Controllers\Controller;
use App\Http\Requests\CupParticipationRequest;
use App\Models\Category;
use App\Services\CupCompetition\CupRenunciationService;
use App\Services\CupCompetition\CupWithdrawalService;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/** B4.3 registers these actions inside the existing authenticated admin group. */
final class CategoryCupParticipationController extends Controller
{
    private const PAGE = 'admin.categories.cup-participation.index';

    public function __construct(
        private readonly CupRenunciationService $renunciations,
        private readonly CupWithdrawalService $withdrawals,
    ) {}

    public function index(Category $category): View|RedirectResponse
    {
        try {
            $withdrawalState = $this->withdrawals->availability($category->id);
            $renunciation = $withdrawalState['draw_id'] === null;
            $state = $renunciation ? $this->renunciations->availability($category->id) : $withdrawalState;
        } catch (OfficialResultSourceIntegrityException|CompetitionScopeIntegrityException|CompetitionTransactionFailureException $exception) {
            report($exception);

            return redirect()->route('admin.categories.show', $category)->with('error', 'No se pudo verificar la evidencia de Copa.');
        }

        return view('admin.categories.cup-participation', [
            'category' => $category, 'state' => $state, 'renunciation' => $renunciation,
            'entries' => $this->entries($category),
        ]);
    }

    public function preview(CupParticipationRequest $request, Category $category): View|RedirectResponse
    {
        [$service, $entryId, $affected] = $this->operation($request);
        try {
            $preview = $service->preview($category->id, $entryId, $affected);
        } catch (OfficialResultSourceIntegrityException|CompetitionScopeIntegrityException|CompetitionTransactionFailureException $exception) {
            report($exception);

            return redirect()->route(self::PAGE, $category)->with('error', 'No se pudo verificar la evidencia de Copa.');
        }

        return view('admin.categories.cup-participation-preview', [
            'category' => $category, 'preview' => $preview, 'entries' => $this->entries($category),
            'operation' => $request->validated('operation'), 'reason' => $request->validated('reason'),
        ]);
    }

    public function confirm(CupParticipationRequest $request, Category $category): RedirectResponse
    {
        [$service, $entryId, $affected] = $this->operation($request);
        try {
            $service->confirm($category->id, $entryId, $request->user(), $request->validated('reason'), $request->validated('digest'), $affected);
        } catch (CupParticipationException|InvalidOfficialResultActorException $exception) {
            return redirect()->route(self::PAGE, $category)->with('error', $exception->getMessage());
        } catch (OfficialResultSourceIntegrityException|CompetitionScopeIntegrityException $exception) {
            report($exception);

            return redirect()->route(self::PAGE, $category)->with('error', 'No se pudo verificar la evidencia de Copa.');
        } catch (CompetitionTransactionFailureException $exception) {
            report($exception);

            return redirect()->route(self::PAGE, $category)->with('error', match ($exception->outcome) {
                'rolled_back', 'not_started' => 'La operación no se completó. Vuelve a previsualizar.',
                'committed' => 'La operación se guardó. Consulta las consecuencias en el historial de Copa.',
                default => 'No se pudo confirmar el resultado de la operación. Consulta el historial antes de volver a actuar.',
            });
        }

        return redirect()->route(self::PAGE, $category)->with('success',
            $service instanceof CupRenunciationService ? 'Renuncia registrada.' : 'Retirada registrada.');
    }

    private function operation(CupParticipationRequest $request): array
    {
        return [
            $request->validated('operation') === 'renunciation' ? $this->renunciations : $this->withdrawals,
            (int) $request->validated('entry_id'), $request->filled('affected_player_id') ? (int) $request->validated('affected_player_id') : null,
        ];
    }

    private function entries(Category $category): array
    {
        return $category->entries()->with(['player.user', 'team.players.user'])->get()->mapWithKeys(function ($entry): array {
            $players = $entry->team?->players ?? collect([$entry->player])->filter();
            $members = $players->mapWithKeys(fn ($player): array => [$player->id => $player->nickname
                ?: trim(($player->user?->name ?? '').' '.($player->user?->lastname ?? '')) ?: 'Jugador '.$player->id])->all();

            return [$entry->id => ['label' => $entry->team?->name ?? (reset($members) ?: 'Inscripción '.$entry->id), 'members' => $members]];
        })->all();
    }
}
