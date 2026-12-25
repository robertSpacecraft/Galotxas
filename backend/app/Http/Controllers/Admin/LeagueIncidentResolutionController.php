<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\InvalidOfficialResultActorException;
use App\Exceptions\LeagueIncidentResolutionException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\LeagueIncidentResolutionRequest;
use App\Models\Category;
use App\Services\Admin\CategoryEntryAdminLabels;
use App\Services\LeagueIncident\LeagueIncidentResolutionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use InvalidArgumentException;

/** G0.4: audited closure of pending reschedule requests and orphan reports. */
final class LeagueIncidentResolutionController extends Controller
{
    private const PAGE = 'admin.categories.league-withdrawals.index';

    public function __construct(
        private readonly LeagueIncidentResolutionService $incidents,
        private readonly CategoryEntryAdminLabels $labels,
    ) {}

    public function preview(LeagueIncidentResolutionRequest $request, Category $category): View|RedirectResponse
    {
        try {
            $preview = $this->incidents->preview($category->id, (int) $request->validated('match_id'), $request->validated('type'));
        } catch (LeagueIncidentResolutionException|InvalidArgumentException $exception) {
            return redirect()->route(self::PAGE, $category)->with('error', $exception->getMessage());
        }
        $entries = $this->labels->forCategory($category);

        return view('admin.categories.league-incident-preview', [
            'category' => $category, 'preview' => $preview, 'entries' => $entries,
            'players' => collect($entries)->flatMap(fn (array $entry) => $entry['members'])->all(),
            'venues' => DB::table('venues')->pluck('name', 'id')->all(),
            'blockerMessages' => LeagueIncidentResolutionService::BLOCKERS,
        ]);
    }

    public function confirm(LeagueIncidentResolutionRequest $request, Category $category): RedirectResponse
    {
        try {
            $this->incidents->resolve($category->id, (int) $request->validated('match_id'), $request->validated('type'), $request->user(),
                $request->validated('reason'), $request->validated('digest'), array_values(array_map('intval', $request->validated('evidence_ids'))));
        } catch (LeagueIncidentResolutionException|OfficialResultMutationBlockedException|InvalidOfficialResultActorException|InvalidArgumentException $exception) {
            return redirect()->route(self::PAGE, $category)->with('error', $exception->getMessage());
        }

        return redirect()->route(self::PAGE, $category)->with('success', 'Incidencia cerrada y registrada. Vuelve a previsualizar la retirada.');
    }
}
