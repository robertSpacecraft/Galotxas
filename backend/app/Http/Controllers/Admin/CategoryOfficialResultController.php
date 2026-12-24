<?php

namespace App\Http\Controllers\Admin;

use App\Enums\OfficialResultCompetitionPart;
use App\Enums\OfficialResultStatus;
use App\Exceptions\CategoryArchivedException;
use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\CupParticipationException;
use App\Exceptions\CupAlreadyOfficialException;
use App\Exceptions\CupOfficializationNotReadyException;
use App\Exceptions\InvalidOfficialResultActorException;
use App\Exceptions\InvalidReopenReasonException;
use App\Exceptions\LeagueAlreadyOfficialException;
use App\Exceptions\LeagueOfficializationNotReadyException;
use App\Exceptions\NoCurrentCupOfficialResultException;
use App\Exceptions\NoCurrentLeagueOfficialResultException;
use App\Exceptions\OfficialResultConcurrencyConflictException;
use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReopenOfficialResultRequest;
use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Services\Admin\CategoryOfficialResultsPresentationService;
use App\Services\Admin\OfficialResultReadinessIssueFormatter;
use App\Services\CupCompetition\CupOfficialResultWorkflow;
use App\Services\OfficializeLeagueResultService;
use App\Services\ReopenLeagueResultService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CategoryOfficialResultController extends Controller
{
    public function officializeLeague(
        Request $request,
        Category $category,
        OfficializeLeagueResultService $service,
        OfficialResultReadinessIssueFormatter $issues,
    ): RedirectResponse {
        try {
            $result = $service->officialize($category, $request->user());
        } catch (LeagueOfficializationNotReadyException $exception) {
            return $this->notReady(
                $category,
                'La Liga ya no reúne las condiciones para oficializarse.',
                $issues->format(
                    OfficialResultCompetitionPart::LEAGUE,
                    $exception->safeIssues(),
                ),
            );
        } catch (
            LeagueAlreadyOfficialException
            |OfficialResultConcurrencyConflictException
            |InvalidOfficialResultActorException $exception
        ) {
            return $this->error($category, $exception->getMessage());
        } catch (OfficialResultSourceIntegrityException) {
            return $this->integrityError($category);
        }

        return redirect()
            ->route('admin.categories.show', $category)
            ->with('success', "Liga oficializada correctamente como v{$result->version}.");
    }

    public function officializeCup(
        Request $request,
        Category $category,
        CupOfficialResultWorkflow $service,
        OfficialResultReadinessIssueFormatter $issues,
    ): RedirectResponse {
        try {
            $result = $service->officialize($category, $request->user());
        } catch (CupOfficializationNotReadyException $exception) {
            return $this->notReady(
                $category,
                'La Copa ya no reúne las condiciones para oficializarse.',
                $issues->format(
                    OfficialResultCompetitionPart::CUP,
                    $exception->safeIssues(),
                ),
            );
        } catch (
            CupAlreadyOfficialException
            |CategoryArchivedException
            |OfficialResultConcurrencyConflictException
            |InvalidOfficialResultActorException $exception
        ) {
            return $this->error($category, $exception->getMessage());
        } catch (OfficialResultSourceIntegrityException|CompetitionScopeIntegrityException) {
            return $this->integrityError($category);
        } catch (CompetitionTransactionFailureException $exception) {
            return $this->transactionError($category, $exception);
        }

        return redirect()
            ->route('admin.categories.show', $category)
            ->with('success', "Copa oficializada correctamente como v{$result->version}.");
    }

    public function show(
        Category $category,
        CategoryOfficialResult $officialResult,
        CategoryOfficialResultsPresentationService $presentation,
    ): View|RedirectResponse {
        $this->assertBelongsToCategory($category, $officialResult);
        $category->loadMissing('championship.season');
        $sourceSchema = null;
        $cupPositions = [];

        if ($officialResult->competition_part === OfficialResultCompetitionPart::LEAGUE) {
            try {
                ['result' => $officialResult, 'schema' => $sourceSchema] = $presentation->leagueDetail($category, $officialResult);
            } catch (OfficialResultSourceIntegrityException $error) {
                report($error);

                return $this->integrityError($category);
            }
        } else {
            try {
                ['result' => $officialResult, 'schema' => $sourceSchema, 'positions' => $cupPositions] =
                    $presentation->cupDetail($category, $officialResult);
            } catch (OfficialResultSourceIntegrityException $error) {
                report($error);

                return $this->integrityError($category);
            }
        }

        return view('admin.categories.official-results.show', [
            'category' => $category,
            'officialResult' => $officialResult,
            'sourceSchema' => $sourceSchema,
            'cupPositions' => $cupPositions,
        ]);
    }

    public function reopenForm(
        Category $category,
        CategoryOfficialResult $officialResult,
        CategoryOfficialResultsPresentationService $presentation,
    ): View|RedirectResponse {
        $this->assertCurrentOfficialResult($category, $officialResult);
        if ($category->archived_at !== null) {
            return redirect()->route('admin.categories.show', $category)
                ->with('error', CategoryArchivedException::MESSAGE);
        }
        try {
            if ($officialResult->competition_part === OfficialResultCompetitionPart::LEAGUE) {
                ['result' => $officialResult] = $presentation->leagueDetail($category, $officialResult, loadProjections: false);
            } else {
                ['result' => $officialResult] = $presentation->cupDetail($category, $officialResult, loadProjections: false);
            }
        } catch (OfficialResultSourceIntegrityException $error) {
            report($error);

            return $this->integrityError($category);
        }
        abort_unless($officialResult->status === OfficialResultStatus::OFFICIAL, 404);
        $category->loadMissing('championship.season');

        return view('admin.categories.official-results.reopen', [
            'category' => $category,
            'officialResult' => $officialResult,
        ]);
    }

    public function reopen(
        ReopenOfficialResultRequest $request,
        Category $category,
        CategoryOfficialResult $officialResult,
        ReopenLeagueResultService $leagueService,
        CupOfficialResultWorkflow $cupService,
    ): RedirectResponse {
        $this->assertCurrentOfficialResult($category, $officialResult);

        try {
            $result = match ($officialResult->competition_part) {
                OfficialResultCompetitionPart::LEAGUE => $leagueService->reopen(
                    $category,
                    $request->user(),
                    $request->validated('reason'),
                    $officialResult,
                ),
                OfficialResultCompetitionPart::CUP => $cupService->reopen(
                    $category,
                    $request->user(),
                    $request->validated('reason'),
                    $officialResult,
                ),
            };
        } catch (InvalidReopenReasonException $exception) {
            return back()
                ->withErrors(['reason' => $exception->getMessage()])
                ->withInput();
        } catch (
            NoCurrentLeagueOfficialResultException
            |NoCurrentCupOfficialResultException
            |OfficialResultConcurrencyConflictException $exception
        ) {
            return $this->error($category, $exception->getMessage());
        } catch (CupParticipationException $exception) {
            return $this->error($category, $exception->getMessage());
        } catch (CategoryArchivedException $exception) {
            return $this->error($category, $exception->getMessage());
        } catch (InvalidOfficialResultActorException) {
            return $this->error($category, 'No se ha podido identificar un administrador activo.');
        } catch (OfficialResultSourceIntegrityException|CompetitionScopeIntegrityException) {
            return $this->integrityError($category);
        } catch (CompetitionTransactionFailureException $exception) {
            return $this->transactionError($category, $exception);
        }

        return redirect()
            ->route('admin.categories.show', $category)
            ->with(
                'success',
                sprintf(
                    '%s reabierta correctamente (v%d).',
                    $this->partLabel($result->competition_part),
                    $result->version,
                ),
            );
    }

    private function assertBelongsToCategory(
        Category $category,
        CategoryOfficialResult $officialResult,
    ): void {
        abort_unless((int) $officialResult->category_id === (int) $category->id, 404);
    }

    private function assertCurrentOfficialResult(
        Category $category,
        CategoryOfficialResult $officialResult,
    ): void {
        $this->assertBelongsToCategory($category, $officialResult);

        abort_unless(
            $officialResult->status === OfficialResultStatus::OFFICIAL
                && CategoryOfficialResult::query()
                    ->whereKey($officialResult->id)
                    ->where('category_id', $category->id)
                    ->where('competition_part', $officialResult->competition_part->value)
                    ->where('status', OfficialResultStatus::OFFICIAL->value)
                    ->exists(),
            404,
        );
    }

    /** @param list<string> $issues */
    private function notReady(
        Category $category,
        string $message,
        array $issues,
    ): RedirectResponse {
        return redirect()
            ->route('admin.categories.show', $category)
            ->with('error', $message)
            ->with('official_result_issues', $issues);
    }

    private function integrityError(Category $category): RedirectResponse
    {
        return $this->error(
            $category,
            'No se ha podido completar la operación porque el histórico oficial es incoherente.',
        );
    }

    private function transactionError(Category $category, CompetitionTransactionFailureException $exception): RedirectResponse
    {
        report($exception);

        return $this->error($category, match ($exception->outcome) {
            'not_started', 'rolled_back' => 'No se completó la operación de Copa. Vuelve a consultar la categoría.',
            default => 'Consulta el estado y el historial de Copa antes de volver a actuar.',
        });
    }

    private function error(Category $category, string $message): RedirectResponse
    {
        return redirect()
            ->route('admin.categories.show', $category)
            ->with('error', $message);
    }

    private function partLabel(OfficialResultCompetitionPart $part): string
    {
        return $part === OfficialResultCompetitionPart::LEAGUE ? 'Liga' : 'Copa';
    }
}
