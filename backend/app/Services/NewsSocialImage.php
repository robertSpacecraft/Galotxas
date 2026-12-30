<?php

namespace App\Services;

use App\Models\NewsArticle;
use App\Services\Media\Exceptions\MediaObjectNotFound;
use App\Services\Media\Exceptions\MediaStorageException;
use App\Services\Media\MediaStorageService;
use Intervention\Image\ImageManager;
use Throwable;

/** JPEG cover for link previews, generated on demand. Stored images are never modified. */
class NewsSocialImage
{
    public const WIDTH = 1200;

    public const HEIGHT = 630;

    public const MAX_BYTES = 600_000;

    /** Change it when the output changes: social networks cache images by URL. */
    private const RECIPE = 'v1';

    /** Below this ratio a crop would lose too much of the cover (posters, portraits). */
    private const MIN_CROP_RATIO = 4 / 3;

    private const BACKGROUND = '003366';

    public function __construct(private readonly MediaStorageService $storage) {}

    /** Opaque value that changes with the cover, without revealing its storage key. */
    public function version(NewsArticle $article): ?string
    {
        return is_string($article->image_key)
            ? substr(hash('sha256', self::RECIPE.':'.$article->image_key), 0, 16)
            : null;
    }

    public function jpeg(NewsArticle $article): string
    {
        $key = $article->image_key;
        if (! is_string($key) || ! $this->storage->exists($key)) {
            throw new MediaObjectNotFound('El recurso multimedia no existe.');
        }

        $stream = $this->storage->readStream($key);
        try {
            $image = ImageManager::gd(decodeAnimation: false, strip: true)->read(stream_get_contents($stream));
            $image = $image->width() / $image->height() >= self::MIN_CROP_RATIO
                ? $image->cover(self::WIDTH, self::HEIGHT)
                : $image->contain(self::WIDTH, self::HEIGHT, self::BACKGROUND);

            foreach ([82, 65, 45] as $quality) {
                $bytes = (string) $image->toJpeg(quality: $quality, progressive: true, strip: true);
                if (strlen($bytes) < self::MAX_BYTES) {
                    return $bytes;
                }
            }
        } catch (Throwable) {
            throw new MediaStorageException('No se pudo preparar la imagen para redes.');
        } finally {
            fclose($stream);
        }

        throw new MediaStorageException('No se pudo preparar la imagen para redes.');
    }
}
