<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ConfirmCategoryArchiveRequest;
use App\Models\Category;
use App\Services\CategoryArchiveService;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class CategoryArchiveController extends Controller
{
    public function preview(Request $request, Category $category, string $action, CategoryArchiveService $archive)
    {
        try {
            $preview = $archive->preview($category, $action, $request->user());
        } catch (CompetitionScopeIntegrityException|InvalidArgumentException $exception) {
            return redirect()->route('admin.categories.show', $category)->with('error', $exception->getMessage());
        }

        return view('admin.categories.archive', compact('category', 'preview'));
    }

    public function confirm(ConfirmCategoryArchiveRequest $request, Category $category, string $action, CategoryArchiveService $archive)
    {
        try {
            $archive->confirm($category, $action, $request->user(), $request->validated('reason'), $request->validated('digest'));
        } catch (CompetitionScopeIntegrityException|InvalidArgumentException $exception) {
            return redirect()->route('admin.categories.archive.preview', [$category, $action])->with('error', $exception->getMessage());
        } catch (CompetitionTransactionFailureException $exception) {
            report($exception);

            return redirect()->route('admin.categories.show', $category)->with('error', match ($exception->outcome) {
                'rolled_back', 'not_started' => 'La operación no se completó. Revisa la categoría y vuelve a previsualizar.',
                'committed' => 'La operación se guardó, pero hubo un fallo posterior. Consulta la historia de la categoría.',
                default => 'No se pudo confirmar el resultado de la operación. Consulta la historia antes de volver a actuar.',
            });
        }

        return redirect()->route('admin.categories.show', $category)->with('success',
            $action === CategoryArchiveService::ARCHIVE ? 'Categoría archivada.' : 'Categoría reactivada.');
    }
}
