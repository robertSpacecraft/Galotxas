<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreNewsArticleImageRequest;
use App\Models\NewsArticle;
use App\Models\NewsArticleImage;
use App\Services\Media\Exceptions\InvalidMediaImage;
use App\Services\Media\Exceptions\MediaObjectNotFound;
use App\Services\Media\Exceptions\MediaStorageException;
use App\Services\Media\MediaDeliveryService;
use App\Services\NewsArticleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class NewsArticleImageController extends Controller
{
    public function store(
        StoreNewsArticleImageRequest $request,
        NewsArticle $newsArticle,
        NewsArticleService $service
    ): JsonResponse {
        abort_unless($newsArticle->usesBlocks(), 404);

        try {
            $image = $service->addImage($newsArticle, $request->file('image'));
        } catch (InvalidMediaImage|MediaStorageException $exception) {
            throw ValidationException::withMessages(['image' => $exception->getMessage()]);
        }

        return response()->json([
            'id' => $image->id,
            'url' => route('admin.news-articles.images.show', [$newsArticle, $image]),
        ], 201);
    }

    public function show(
        NewsArticle $newsArticle,
        NewsArticleImage $image,
        MediaDeliveryService $delivery
    ): Response|RedirectResponse {
        try {
            return $delivery->deliver($image->image_key, privateTemporaryUrl: true);
        } catch (MediaObjectNotFound) {
            abort(404);
        } catch (MediaStorageException) {
            abort(503, 'El recurso multimedia no está disponible temporalmente.');
        }
    }
}
