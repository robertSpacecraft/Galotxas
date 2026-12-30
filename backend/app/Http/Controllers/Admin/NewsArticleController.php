<?php

namespace App\Http\Controllers\Admin;

use App\Enums\NewsArticleStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreNewsArticleRequest;
use App\Http\Requests\Admin\UpdateNewsArticleRequest;
use App\Models\NewsArticle;
use App\Models\NewsArticleImage;
use App\Models\NewsBlock;
use App\Services\Media\Exceptions\InvalidMediaImage;
use App\Services\Media\Exceptions\MediaObjectNotFound;
use App\Services\Media\Exceptions\MediaStorageException;
use App\Services\Media\MediaDeliveryService;
use App\Services\NewsArticleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class NewsArticleController extends Controller
{
    public function index()
    {
        return view('admin.news-articles.index', [
            'articles' => NewsArticle::query()
                ->orderByDesc('published_at')
                ->orderByDesc('id')
                ->paginate(25),
        ]);
    }

    public function create()
    {
        return view('admin.news-articles.create');
    }

    public function store(
        StoreNewsArticleRequest $request,
        NewsArticleService $service
    ): RedirectResponse {
        $article = $service->create($request->validated());

        return redirect()
            ->route('admin.news-articles.edit', $article)
            ->with('success', 'Noticia creada como borrador. Ya puedes añadir el contenido.');
    }

    public function edit(NewsArticle $newsArticle)
    {
        $newsArticle->load('rightsConfirmedBy');
        $data = [
            'article' => $newsArticle,
            'statusOptions' => $this->statusOptions(),
            'appTimezone' => config('app.timezone'),
        ];

        if (! $newsArticle->usesBlocks()) {
            return view('admin.news-articles.edit', $data);
        }

        return view('admin.news-articles.edit-blocks', [
            ...$data,
            'document' => $this->editorDocument($newsArticle),
        ]);
    }

    public function update(
        UpdateNewsArticleRequest $request,
        NewsArticle $newsArticle,
        NewsArticleService $service
    ): RedirectResponse|JsonResponse {
        $validated = $request->validated();
        $image = $request->file('image');
        unset($validated['image']);

        try {
            $service->update($newsArticle, $validated, $image, $request->user(), $request->document());
        } catch (InvalidMediaImage|MediaStorageException $exception) {
            throw ValidationException::withMessages([
                'image' => $exception->getMessage(),
            ]);
        }

        $redirect = redirect()
            ->route('admin.news-articles.edit', $newsArticle)
            ->with('success', 'Noticia actualizada correctamente.');

        // The block editor saves with fetch, so a rejected save keeps everything on screen.
        return $request->expectsJson()
            ? response()->json(['redirect' => $redirect->getTargetUrl()])
            : $redirect;
    }

    public function destroy(
        NewsArticle $newsArticle,
        NewsArticleService $service
    ): RedirectResponse {
        $service->delete($newsArticle);

        return redirect()
            ->route('admin.news-articles.index')
            ->with('success', 'Noticia eliminada correctamente.');
    }

    public function image(
        NewsArticle $newsArticle,
        MediaDeliveryService $delivery
    ): Response|RedirectResponse {
        abort_unless(is_string($newsArticle->image_key), 404);

        try {
            return $delivery->deliver($newsArticle->image_key, privateTemporaryUrl: true);
        } catch (MediaObjectNotFound) {
            abort(404);
        } catch (MediaStorageException) {
            abort(503, 'El recurso multimedia no está disponible temporalmente.');
        }
    }

    /**
     * Last saved content. The editor only sends back the images its blocks cite.
     *
     * @return array{blocks: list<array<string, mixed>>, images: list<array<string, mixed>>}
     */
    private function editorDocument(NewsArticle $article): array
    {
        return [
            'blocks' => $article->blocks
                ->map(fn (NewsBlock $block): array => ['type' => $block->type->value, 'data' => $block->data])
                ->all(),
            'images' => $article->images
                ->map(fn (NewsArticleImage $image): array => [
                    'id' => $image->id,
                    'url' => route('admin.news-articles.images.show', [$article, $image]),
                    'alt' => $image->alt,
                    'credit' => $image->credit,
                    'source' => $image->source,
                    'rights_confirmed' => $image->rights_confirmed_at !== null,
                ])
                ->all(),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function statusOptions(): array
    {
        return [
            NewsArticleStatus::DRAFT->value => 'Borrador',
            NewsArticleStatus::PUBLISHED->value => 'Publicada o programada',
        ];
    }
}
