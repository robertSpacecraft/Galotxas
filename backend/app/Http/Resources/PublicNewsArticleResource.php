<?php

namespace App\Http\Resources;

use App\Enums\NewsBlockType;
use App\Models\NewsArticleImage;
use App\Services\Media\ResponsiveImageProfile;
use App\Services\Media\ResponsiveMediaResolver;
use App\Services\NewsSocialImage;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class PublicNewsArticleResource extends PublicNewsArticleSummaryResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'content_format' => $this->content_format->value,
            'body' => $this->body,
            'blocks' => $this->usesBlocks() ? $this->publicBlocks() : [],
            'seo_title' => $this->seo_title,
            'seo_description' => $this->seo_description,
            'social_image' => $this->socialImage(),
        ];
    }

    /** @return array{url: string, width: int, height: int}|null */
    private function socialImage(): ?array
    {
        $version = app(NewsSocialImage::class)->version($this->resource);

        return $version === null ? null : [
            'url' => route('api.v1.news.social-image', ['slug' => $this->slug, 'version' => $version]),
            'width' => NewsSocialImage::WIDTH,
            'height' => NewsSocialImage::HEIGHT,
        ];
    }

    /**
     * Closed projection by type: stored data is never passed through as it is.
     *
     * @return list<array{type: string, data: array<string, mixed>}>
     */
    private function publicBlocks(): array
    {
        $images = $this->images->keyBy('id');
        $blocks = [];
        foreach ($this->blocks as $block) {
            $data = $block->data;
            $public = match ($block->type) {
                NewsBlockType::HEADING => Arr::only($data, ['level', 'text']),
                NewsBlockType::TEXT => ['paragraphs' => array_map(
                    static fn (array $fragments): array => array_map(
                        static fn (array $fragment): array => Arr::only($fragment, ['text', 'bold', 'italic', 'href']),
                        $fragments
                    ),
                    $data['paragraphs']
                )],
                NewsBlockType::LIST => Arr::only($data, ['ordered', 'items']),
                NewsBlockType::BUTTON, NewsBlockType::DOCUMENT_LINK => Arr::only($data, ['label', 'url']),
                NewsBlockType::IMAGE => $this->publicImage($images->get($data['image_id']), $data['caption']),
                NewsBlockType::GALLERY => ['images' => array_values(array_filter(array_map(
                    fn (array $item): ?array => $this->publicImage($images->get($item['image_id']), $item['caption']),
                    $data['images']
                )))],
            };
            if ($public !== null) {
                $blocks[] = ['type' => $block->type->value, 'data' => $public];
            }
        }

        return $blocks;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function publicImage(?NewsArticleImage $image, ?string $caption): ?array
    {
        if ($image === null) {
            return null;
        }
        $parameters = ['slug' => $this->slug, 'image' => $image->id];

        return [
            ...app(ResponsiveMediaResolver::class)->image(
                $image->image_key,
                ResponsiveImageProfile::Content,
                route('api.v1.news.content-image', $parameters),
                static fn (int $width): string => route('api.v1.news.content-image.variant', [...$parameters, 'width' => $width]),
                $image->width,
                $image->height,
            ),
            'alt' => $image->alt,
            'credit' => $image->credit,
            'caption' => $caption,
        ];
    }
}
