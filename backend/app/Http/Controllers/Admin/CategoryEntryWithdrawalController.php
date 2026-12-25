<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\CategoryEntryIntegrityException;
use App\Exceptions\InvalidOfficialResultActorException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\LeagueWithdrawalRequest;
use App\Models\Category;
use App\Services\Admin\CategoryEntryAdminLabels;
use App\Services\CategoryEntryWithdrawalService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use InvalidArgumentException;

/** G0.4: administrative League withdrawal over the G0.2b/G0.3 engine. */
final class CategoryEntryWithdrawalController extends Controller
{
    private const PAGE = 'admin.categories.league-withdrawals.index';

    public function __construct(
        private readonly CategoryEntryWithdrawalService $withdrawals,
        private readonly CategoryEntryAdminLabels $labels,
    ) {}

    public function index(Category $category): View
    {
        return view('admin.categories.league-withdrawals', [
            'category' => $category,
            'entries' => $this->labels->forCategory($category),
            'records' => $this->records($category),
            'hasLeague' => $category->rounds()->where('type', 'league')->exists(),
            'hasCup' => $category->rounds()->where(fn ($query) => $query->where('type', 'cup')->orWhere('phase', 'cup'))->exists(),
        ]);
    }

    public function preview(LeagueWithdrawalRequest $request, Category $category): View|RedirectResponse
    {
        [$entryId, $affected, $legacy] = $this->command($request);
        try {
            $preview = $this->withdrawals->preview($category->id, $entryId, $affected, $legacy);
        } catch (CategoryEntryIntegrityException|OfficialResultMutationBlockedException|InvalidArgumentException $exception) {
            return redirect()->route(self::PAGE, $category)->withInput()->with('error', $exception->getMessage());
        }

        return view('admin.categories.league-withdrawal-preview', [
            'category' => $category, 'preview' => $preview, 'reason' => $request->validated('reason'),
            'entries' => $this->labels->forCategory($category),
            'rounds' => DB::table('rounds')->where('category_id', $category->id)->pluck('name', 'id')->all(),
        ]);
    }

    public function confirm(LeagueWithdrawalRequest $request, Category $category): RedirectResponse
    {
        [$entryId, $affected, $legacy] = $this->command($request);
        try {
            $this->withdrawals->confirm($category->id, $entryId, $request->user(), $request->validated('reason'),
                $request->validated('digest'), $request->boolean('confirm_all_not_played'), $request->ids('not_played_ids'),
                $affected, $legacy, $request->boolean('attest_past_or_undated'));
        } catch (CategoryEntryIntegrityException|OfficialResultMutationBlockedException|InvalidOfficialResultActorException|InvalidArgumentException $exception) {
            return redirect()->route(self::PAGE, $category)->with('error', $exception->getMessage());
        }

        return redirect()->route(self::PAGE, $category)->with('success', 'Retirada registrada.');
    }

    private function command(LeagueWithdrawalRequest $request): array
    {
        return [
            (int) $request->validated('entry_id'),
            $request->filled('affected_player_id') ? (int) $request->validated('affected_player_id') : null,
            $request->ids('legacy_annulled_ids'),
        ];
    }

    /** Internal audit trail: administrative context only, never public. */
    private function records(Category $category): array
    {
        return DB::table('category_entry_withdrawals as withdrawal')
            ->join('category_entries as entry', 'entry.id', '=', 'withdrawal.category_entry_id')
            ->leftJoin('users as actor', 'actor.id', '=', 'withdrawal.actor_user_id')
            ->where('entry.category_id', $category->id)->orderBy('withdrawal.id')
            ->get(['withdrawal.category_entry_id', 'withdrawal.affected_player_id', 'withdrawal.reason', 'withdrawal.withdrawn_at',
                'actor.name as actor_name', 'actor.lastname as actor_lastname'])
            ->keyBy('category_entry_id')->all();
    }
}
