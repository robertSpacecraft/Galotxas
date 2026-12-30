<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\NewsArticleImage;
use App\Models\NewsBlock;
use App\Services\Media\Exceptions\MediaObjectNotFound;
use App\Services\Media\Exceptions\MediaStorageException;
use App\Services\Media\MediaDeliveryService;
use App\Services\Media\MediaObjectKeyGenerator;
use App\Services\Media\ResponsiveImageProfile;
use App\Services\Media\ResponsiveMediaResolver;
use App\Services\NewsBlockDocument;
use App\Services\PublishedNewsReader;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/** Interior images: public only while the saved content of a published article cites them. */
class NewsContentImageController extends Controller
{
    public function __construct(private readonly PublishedNewsReader $reader) {}

    public function __invoke(
        string $slug,
        string $image,
        MediaObjectKeyGenerator $keys,
        MediaDeliveryService $delivery
    ): Response|RedirectResponse {
        $key = $this->citedImage($slug, (int) $image)->image_key;
        abort_unless($keys->isValidForPurpose($key, ResponsiveImageProfile::Content->purpose()), 404);

        return $this->deliver(fn () => $delivery->deliverPublic($key));
    }

    public function variant(
        string $slug,
        string $image,
        string $width,
        ResponsiveMediaResolver $resolver,
        MediaDeliveryService $delivery
    ): Response|RedirectResponse {
        $variant = $resolver->variant(
            $this->citedImage($slug, (int) $image)->image_key,
            ResponsiveImageProfile::Content,
            (int) $width
        );
        abort_unless($variant !== null, 404);

        return $this->deliver(fn () => $delivery->deliverPublicVariant($variant));
    }

    private function citedImage(string $slug, int $id): NewsArticleImage
    {
        $article = $this->reader->find($slug);
        abort_unless($article->usesBlocks(), 404);
        $image = $article->images->find($id);
        abort_unless($image !== null, 404);

        $cited = $article->blocks->contains(
            fn (NewsBlock $block): bool => in_array($id, NewsBlockDocument::imageIds($block->type, $block->data), true)
        );
        abort_unless($cited, 404);

        return $image;
    }

    /** @param  Closure(): (Response|RedirectResponse)  $response */
    private function deliver(Closure $response): Response|RedirectResponse
    {
        try {
            return $response();
        } catch (MediaObjectNotFound) {
            abort(404);
        } catch (MediaStorageException) {
            abort(503, 'La imagen de la noticia no está disponible temporalmente.');
        }
    }
}
