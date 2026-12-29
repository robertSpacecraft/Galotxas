<?php

namespace App\Services;

use App\Enums\NewsArticleStatus;
use App\Enums\NewsContentFormat;
use App\Models\NewsArticle;
use App\Models\NewsArticleImage;
use App\Models\User;
use App\Services\Media\ImagePreparationPolicy;
use App\Services\Media\MediaObjectKeyGenerator;
use App\Services\Media\MediaPurpose;
use App\Services\Media\ResponsiveImagePreparer;
use App\Services\Media\ResponsiveImageProfile;
use App\Services\Media\ResponsiveMediaLifecycle;
use App\Services\Media\ResponsiveMediaStorage;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;

class NewsArticleService
{
    /** Interior images per article, including the ones not saved yet. */
    public const MAX_IMAGES = 60;

    public function __construct(
        private readonly ResponsiveImagePreparer $images,
        private readonly ResponsiveMediaStorage $storage,
        private readonly MediaObjectKeyGenerator $keys,
        private readonly ResponsiveMediaLifecycle $lifecycle,
    ) {}

    /**
     * New articles always use blocks and start as an empty draft (ADR-068).
     *
     * @param  array{title: string, excerpt: string}  $attributes
     */
    public function create(array $attributes): NewsArticle
    {
        return DB::transaction(function () use ($attributes): NewsArticle {
            $article = new NewsArticle([
                'title' => $attributes['title'],
                'slug' => $this->createSlug($attributes['title']),
                'excerpt' => $attributes['excerpt'],
                'body' => $attributes['excerpt'],
                'status' => NewsArticleStatus::DRAFT->value,
            ]);
            $article->content_format = NewsContentFormat::BLOCKS;
            if (! $article->save()) {
                throw new RuntimeException('No se pudo guardar la noticia.');
            }

            return $article;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(
        NewsArticle $article,
        array $attributes,
        ?UploadedFile $image,
        User $actor,
        ?NewsBlockDocument $document = null
    ): NewsArticle {
        $removeImage = (bool) ($attributes['remove_image'] ?? false);

        if ($removeImage && $image !== null) {
            throw ValidationException::withMessages([
                'remove_image' => 'No puedes sustituir y retirar la imagen en la misma operación.',
            ]);
        }

        $set = $image === null ? null : $this->storage->store($this->images->prepare(
            $image, ResponsiveImageProfile::NewsCover, ImagePreparationPolicy::Photo,
        ));
        $newKey = $set?->masterKey;
        $normalized = $set?->manifest->master;

        return $this->lifecycle->mutate($set, function (callable $obsolete) use (
            $actor,
            $article,
            $attributes,
            $document,
            $newKey,
            $normalized,
            $removeImage
        ): NewsArticle {
            $locked = NewsArticle::query()->lockForUpdate()->findOrFail($article->getKey());
            if ($locked->usesBlocks()) {
                if ($document === null) {
                    throw new LogicException('Una noticia por bloques se guarda con su documento completo.');
                }
                $this->assertCurrentVersion($locked, $attributes);
            }
            $oldKey = $locked->image_key;
            $next = [
                ...$this->editorialAttributes($attributes),
                'slug' => $this->updatedSlug($locked, (string) $attributes['slug']),
                'status' => (string) $attributes['status'],
                'published_at' => $this->nextPublishedAt($locked, $attributes),
            ];
            if ($locked->usesBlocks()) {
                $next['body'] = $document->plainText($next['excerpt']);
            }

            if ($newKey !== null && $normalized !== null) {
                $next = [
                    ...$next,
                    ...$this->newImageAttributes(
                        $attributes,
                        $newKey,
                        $normalized->width,
                        $normalized->height,
                        $actor
                    ),
                ];
            } elseif ($removeImage) {
                if ($next['status'] !== NewsArticleStatus::DRAFT->value) {
                    throw ValidationException::withMessages([
                        'remove_image' => 'Para retirar la imagen debes guardar la noticia como borrador.',
                    ]);
                }

                $next = [...$next, ...$this->emptyImageAttributes()];
            } else {
                $next['image_alt'] = $attributes['image_alt'] ?? null;
                $next['image_credit'] = $attributes['image_credit'] ?? null;
                $next['image_source'] = $attributes['image_source'] ?? null;

                if ((bool) ($attributes['image_rights_confirmed'] ?? false)) {
                    $next['image_rights_confirmed_at'] = now();
                    $next['image_rights_confirmed_by'] = $actor->getKey();
                }
            }

            $this->assertPublishable($locked, $next, $attributes, $document);
            if ($locked->usesBlocks()) {
                $this->replaceContent($locked, $document, $actor, $obsolete);
                $locked->edit_version++;
            }
            if (! $locked->fill($next)->save()) {
                throw new RuntimeException('No se pudo guardar la noticia.');
            }
            if ($newKey !== null || $removeImage) {
                $obsolete($oldKey, ResponsiveImageProfile::NewsCover);
            }

            return $locked;
        });
    }

    public function delete(NewsArticle $article): void
    {
        $this->lifecycle->mutate(null, function (callable $obsolete) use ($article): void {
            $locked = NewsArticle::query()->lockForUpdate()->findOrFail($article->getKey());
            $obsolete($locked->image_key, ResponsiveImageProfile::NewsCover);
            foreach ($locked->images as $image) {
                $obsolete($image->image_key, ResponsiveImageProfile::Content);
                $image->delete();
            }
            if (! $locked->delete()) {
                throw new RuntimeException('No se pudo eliminar la noticia.');
            }
        });
    }

    /** The new image stays private and pending until a saved block cites it. */
    public function addImage(NewsArticle $article, UploadedFile $file): NewsArticleImage
    {
        $set = $this->storage->store($this->images->prepare(
            $file, ResponsiveImageProfile::Content, ImagePreparationPolicy::Photo,
        ));

        return $this->lifecycle->mutate($set, function () use ($article, $set): NewsArticleImage {
            $locked = NewsArticle::query()->lockForUpdate()->findOrFail($article->getKey());
            if (! $locked->usesBlocks()) {
                throw new LogicException('Las noticias de texto no admiten imágenes interiores.');
            }
            if ($locked->images()->count() >= self::MAX_IMAGES) {
                throw ValidationException::withMessages([
                    'image' => 'La noticia admite un máximo de '.self::MAX_IMAGES
                        .' imágenes. Guarda para descartar las que ya no uses.',
                ]);
            }

            return $locked->images()->create([
                'image_key' => $set->masterKey,
                'width' => $set->manifest->master->width,
                'height' => $set->manifest->master->height,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function assertCurrentVersion(NewsArticle $article, array $attributes): void
    {
        if ((int) ($attributes['edit_version'] ?? 0) !== $article->edit_version) {
            throw ValidationException::withMessages([
                'edit_version' => 'La noticia se guardó desde otra pestaña o por otra persona después de abrir esta '
                    .'página. Tus cambios no se han guardado: copia lo que necesites y recarga la página.',
            ])->status(409);
        }
    }

    /**
     * Replaces the whole document inside the article transaction. Images that the
     * new document does not cite, including abandoned uploads, are removed.
     *
     * @param  callable(mixed, ResponsiveImageProfile): void  $obsolete
     */
    private function replaceContent(
        NewsArticle $article,
        NewsBlockDocument $document,
        User $actor,
        callable $obsolete
    ): void {
        $images = $article->images()->get()->keyBy('id');
        $errors = [];
        foreach ($document->citedImages() as $id => $index) {
            if (! $images->has($id)) {
                $errors['blocks.'.$index] = 'Bloque '.($index + 1)
                    .': una imagen ya no está disponible en esta noticia. Vuelve a subirla.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        foreach ($images as $id => $image) {
            $metadata = $document->images[$id] ?? null;
            if ($metadata === null) {
                $obsolete($image->image_key, ResponsiveImageProfile::Content);
                $image->delete();

                continue;
            }

            $image->fill(Arr::only($metadata, ['alt', 'credit', 'source']));
            if (! $metadata['rights_confirmed']) {
                $image->fill(['rights_confirmed_at' => null, 'rights_confirmed_by' => null]);
            } elseif ($image->rights_confirmed_at === null) {
                $image->fill(['rights_confirmed_at' => now(), 'rights_confirmed_by' => $actor->getKey()]);
            }
            $image->save();
        }

        $article->blocks()->delete();
        foreach ($document->blocks as $order => $block) {
            $article->blocks()->create([...$block, 'sort_order' => $order]);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function editorialAttributes(array $attributes): array
    {
        return Arr::only($attributes, [
            'title',
            'excerpt',
            'body',
            'seo_title',
            'seo_description',
        ]);
    }

    private function createSlug(string $title): string
    {
        $base = Str::limit(Str::slug($title), 240, '') ?: 'noticia';
        $base = rtrim($base, '-');
        $slug = $base;
        $suffix = 2;

        while (NewsArticle::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }

    private function updatedSlug(NewsArticle $article, string $requested): string
    {
        if (! $article->isSlugEditable()) {
            if ($requested !== $article->slug) {
                throw ValidationException::withMessages([
                    'slug' => 'El slug queda bloqueado desde que la noticia se programa o publica.',
                ]);
            }

            return $article->slug;
        }

        $exists = NewsArticle::withTrashed()
            ->where('slug', $requested)
            ->whereKeyNot($article->getKey())
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'slug' => 'El slug ya está en uso, incluso por una noticia eliminada.',
            ]);
        }

        return $requested;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function nextPublishedAt(
        NewsArticle $article,
        array $attributes
    ): ?CarbonImmutable {
        $status = (string) $attributes['status'];
        $requested = $this->parseDate($attributes['published_at'] ?? null);

        if ($article->hasBeenEffectivelyPublished()) {
            return $article->published_at;
        }

        if ($status === NewsArticleStatus::DRAFT->value) {
            if ($article->published_at === null) {
                return null;
            }

            return $requested?->isFuture() === true ? $requested : $article->published_at;
        }

        return $requested?->isFuture() === true ? $requested : CarbonImmutable::now();
    }

    private function parseDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return CarbonImmutable::createFromFormat(
            'Y-m-d\TH:i',
            $value,
            (string) config('app.timezone')
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function newImageAttributes(
        array $attributes,
        string $key,
        int $width,
        int $height,
        User $actor
    ): array {
        $confirmed = (bool) ($attributes['image_rights_confirmed'] ?? false);

        return [
            'image_key' => $key,
            'image_width' => $width,
            'image_height' => $height,
            'image_alt' => $attributes['image_alt'] ?? null,
            'image_credit' => $attributes['image_credit'] ?? null,
            'image_source' => $attributes['image_source'] ?? null,
            'image_rights_confirmed_at' => $confirmed ? now() : null,
            'image_rights_confirmed_by' => $confirmed ? $actor->getKey() : null,
        ];
    }

    /**
     * @return array<string, null>
     */
    private function emptyImageAttributes(): array
    {
        return [
            'image_key' => null,
            'image_width' => null,
            'image_height' => null,
            'image_alt' => null,
            'image_credit' => null,
            'image_source' => null,
            'image_rights_confirmed_at' => null,
            'image_rights_confirmed_by' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $next
     * @param  array<string, mixed>  $requestAttributes
     */
    private function assertPublishable(
        NewsArticle $article,
        array $next,
        array $requestAttributes,
        ?NewsBlockDocument $document
    ): void {
        if (($next['status'] ?? null) !== NewsArticleStatus::PUBLISHED->value) {
            return;
        }

        $errors = $document?->publicationErrors() ?? [];
        $imageKey = $next['image_key'] ?? $article->image_key;

        if (! is_string($imageKey)
            || ! $this->keys->isValidForPurpose($imageKey, MediaPurpose::News)) {
            $errors['image'] = 'La imagen principal es obligatoria para publicar.';
        }

        if (! is_string($next['image_alt'] ?? null) || $next['image_alt'] === '') {
            $errors['image_alt'] = 'El texto alternativo es obligatorio para publicar.';
        }

        if (! is_string($next['image_source'] ?? null) || $next['image_source'] === '') {
            $errors['image_source'] = 'La procedencia de la imagen es obligatoria para publicar.';
        }

        if (! (bool) ($requestAttributes['image_rights_confirmed'] ?? false)) {
            $errors['image_rights_confirmed'] = 'Debes confirmar que ya has verificado los derechos y autorizaciones aplicables.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
