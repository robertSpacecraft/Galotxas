<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\NewsArticle;
use App\Services\Media\Exceptions\MediaObjectNotFound;
use App\Services\Media\Exceptions\MediaStorageException;
use App\Services\NewsSocialImage;
use Illuminate\Http\Response;

/** Last saved content of a block article, also as a draft. It never makes anything public. */
class NewsArticlePreviewController extends Controller
{
    public function show(NewsArticle $newsArticle)
    {
        abort_unless($newsArticle->usesBlocks(), 404);

        return view('admin.news-articles.preview', [
            'article' => $newsArticle,
            'images' => $newsArticle->images->keyBy('id'),
        ]);
    }

    public function socialImage(NewsArticle $newsArticle, NewsSocialImage $social): Response
    {
        abort_unless($newsArticle->usesBlocks(), 404);

        try {
            return response($social->jpeg($newsArticle), 200, [
                'Content-Type' => 'image/jpeg',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
                'X-Robots-Tag' => 'noindex, nofollow',
            ]);
        } catch (MediaObjectNotFound) {
            abort(404);
        } catch (MediaStorageException) {
            abort(503, 'El recurso multimedia no está disponible temporalmente.');
        }
    }
}
