<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\NewsArticle;
use App\Services\Media\Exceptions\MediaObjectNotFound;
use App\Services\Media\Exceptions\MediaStorageException;
use App\Services\NewsSocialImage;
use Illuminate\Http\Response;

class NewsSocialImageController extends Controller
{
    public function __invoke(string $slug, string $version, NewsSocialImage $social): Response
    {
        $article = NewsArticle::query()
            ->effectivelyPublished()
            ->where('slug', $slug)
            ->firstOrFail();
        // A replaced cover leaves its previous URL without content.
        abort_unless($social->version($article) === $version, 404);

        try {
            return response($social->jpeg($article), 200, [
                'Content-Type' => 'image/jpeg',
                'Cache-Control' => 'public, max-age=60',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (MediaObjectNotFound) {
            abort(404);
        } catch (MediaStorageException) {
            abort(503, 'La imagen de la noticia no está disponible temporalmente.');
        }
    }
}
