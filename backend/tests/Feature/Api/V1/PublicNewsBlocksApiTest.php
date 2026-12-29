<?php

namespace Tests\Feature\Api\V1;

use App\Models\NewsArticle;
use App\Models\NewsArticleImage;
use App\Services\Media\Exceptions\MediaStorageException;
use App\Services\Media\ImagePreparationPolicy;
use App\Services\Media\MediaStorageService;
use App\Services\Media\ResponsiveImagePreparer;
use App\Services\Media\ResponsiveImageProfile;
use App\Services\Media\ResponsiveMediaStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class PublicNewsBlocksApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('media_local');
        config()->set('media.disk', 'media_local');
    }

    public function test_detail_returns_ordered_blocks_with_a_closed_projection(): void
    {
        $article = NewsArticle::factory()->blocks()->published()->create(['slug' => 'final', 'body' => 'Proyección']);
        $wide = $this->image($article, 700, 400);
        $small = $this->image($article, 200, 100);
        $pending = $this->image($article, 100, 100);
        $text = ['paragraphs' => [[['text' => 'Hola '], ['text' => 'club', 'bold' => true, 'italic' => true, 'href' => '/club']]]];
        $this->blocks($article, [
            // Stored out of order on purpose: the position decides.
            [6, 'document_link', ['label' => 'Bases', 'url' => 'https://example.test/b.pdf']],
            [0, 'heading', ['level' => 3, 'text' => 'Título', 'private' => 'PRIVATE-BLOCK-MARKER']],
            [1, 'text', $text],
            [2, 'image', ['image_id' => $wide->id, 'caption' => 'Pie']],
            [3, 'gallery', ['images' => [['image_id' => $small->id, 'caption' => null], ['image_id' => $wide->id, 'caption' => 'Otra']]]],
            [4, 'list', ['ordered' => true, 'items' => ['Uno', 'Dos']]],
            [5, 'button', ['label' => 'Ver', 'url' => '/noticias']],
        ]);

        $wideImage = fn (?string $caption): array => [
            'url' => route('api.v1.news.content-image', ['final', $wide->id]), 'width' => 700, 'height' => 400,
            'variants' => array_map(fn (int $width): array => [
                'url' => route('api.v1.news.content-image.variant', ['final', $wide->id, $width]), 'width' => $width,
                'height' => (int) round($width * 400 / 700), 'mime_type' => 'image/webp',
            ], [320, 640]),
            'alt' => 'Descripción', 'credit' => 'Autoría', 'caption' => $caption,
        ];
        $response = $this->getJson('/api/v1/news/final')->assertOk()
            ->assertJsonPath('data.content_format', 'blocks')->assertJsonPath('data.body', 'Proyección')
            ->assertJsonPath('data.blocks', [
                ['type' => 'heading', 'data' => ['level' => 3, 'text' => 'Título']],
                ['type' => 'text', 'data' => $text],
                ['type' => 'image', 'data' => $wideImage('Pie')],
                ['type' => 'gallery', 'data' => ['images' => [
                    [
                        'url' => route('api.v1.news.content-image', ['final', $small->id]), 'width' => 200, 'height' => 100,
                        'alt' => 'Descripción', 'credit' => 'Autoría', 'caption' => null,
                    ],
                    $wideImage('Otra'),
                ]]],
                ['type' => 'list', 'data' => ['ordered' => true, 'items' => ['Uno', 'Dos']]],
                ['type' => 'button', 'data' => ['label' => 'Ver', 'url' => '/noticias']],
                ['type' => 'document_link', 'data' => ['label' => 'Bases', 'url' => 'https://example.test/b.pdf']],
            ]);

        foreach ([
            'PRIVATE-', 'image_key', 'image_id', 'cms/', 'source', 'rights', 'edit_version', 'sort_order', 'status', '_at"',
            '/images/'.$pending->id,
        ] as $private) {
            $this->assertStringNotContainsString($private, str_replace('published_at"', '', $response->getContent()));
        }
        $this->assertSame(
            ['slug', 'title', 'excerpt', 'published_at', 'image'],
            array_keys($this->getJson('/api/v1/news')->assertOk()->json('data.0'))
        );
    }

    public function test_only_block_articles_query_their_content(): void
    {
        NewsArticle::factory()->published()->create(['slug' => 'texto']);
        $article = NewsArticle::factory()->blocks()->published()->create(['slug' => 'bloques']);
        $images = [$this->image($article, 40, 40), $this->image($article, 40, 40)];
        $this->blocks($article, array_map(fn (int $i): array => [
            $i, 'image', ['image_id' => $images[$i]->id, 'caption' => null],
        ], [0, 1]));

        $count = function (string $url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($url)->assertOk();

            return collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'news_'))->count();
        };
        $this->assertSame([1, 3], [$count('/api/v1/news/texto'), $count('/api/v1/news/bloques')]);
        $log = $count('/api/v1/news');
        $this->assertSame(2, $log);
    }

    public function test_master_and_variants_are_public_only_while_a_published_article_cites_them(): void
    {
        $published = NewsArticle::factory()->blocks()->published()->create(['slug' => 'publica']);
        $image = $this->image($published, 700, 400);
        $pending = $this->image($published, 700, 400);
        $this->blocks($published, [[0, 'gallery', ['images' => [['image_id' => $image->id, 'caption' => null]]]]]);

        $this->get($this->url('publica', $image))->assertOk()
            ->assertHeader('X-Accel-Redirect', '/_private-media/'.$image->image_key)
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeaderMissing('X-Robots-Tag');
        $this->get($this->url('publica', $image, 320))->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->assertHidden('publica', $pending);
        $this->get($this->url('publica', $image, 333))->assertNotFound();
        $this->get($this->url('publica', $image, 960))->assertNotFound();
        foreach (['0', '999999', '99999999999999999999', 'x'] as $id) {
            $this->get('/api/v1/news/publica/images/'.$id)->assertNotFound();
        }

        $other = NewsArticle::factory()->blocks()->published()->create(['slug' => 'otra']);
        // Even if its blocks were tampered with, the image belongs to another article.
        $this->blocks($other, [[0, 'image', ['image_id' => $image->id, 'caption' => null]]]);
        $this->assertHidden('otra', $image);
        $this->getJson('/api/v1/news/otra')->assertOk()->assertJsonPath('data.blocks', []);

        foreach (['draft', 'scheduled'] as $state) {
            $hidden = NewsArticle::factory()->blocks()->{$state}()->create(['slug' => $state]);
            $own = $this->image($hidden, 700, 400);
            $this->blocks($hidden, [[0, 'image', ['image_id' => $own->id, 'caption' => null]]]);
            $this->assertHidden($state, $own);
        }

        $published->delete();
        $this->assertHidden('publica', $image);
    }

    public function test_invalid_missing_and_failing_objects_are_sanitized(): void
    {
        $article = NewsArticle::factory()->blocks()->published()->create(['slug' => 'final']);
        $image = $this->image($article, 40, 40);
        $this->blocks($article, [[0, 'image', ['image_id' => $image->id, 'caption' => null]]]);
        $key = $image->image_key;

        $image->update(['image_key' => str_replace('cms/', 'avatars/', $key)]);
        Storage::disk('media_local')->put($image->image_key, 'private-avatar');
        $this->get($this->url('final', $image))->assertNotFound();

        $image->update(['image_key' => $key]);
        Storage::disk('media_local')->delete($key);
        $this->get($this->url('final', $image))->assertNotFound();

        $storage = Mockery::mock(MediaStorageService::class);
        $storage->shouldReceive('exists')->andThrow(new MediaStorageException('SECRET-KEY-DO-NOT-LEAK'));
        $this->app->instance(MediaStorageService::class, $storage);
        $this->get($this->url('final', $image))->assertStatus(503)->assertDontSee('SECRET-KEY-DO-NOT-LEAK');
    }

    public function test_s3_signature_only_appears_in_the_image_redirect(): void
    {
        $article = NewsArticle::factory()->blocks()->published()->create(['slug' => 'final']);
        $image = $this->image($article, 40, 40);
        $this->blocks($article, [[0, 'image', ['image_id' => $image->id, 'caption' => null]]]);
        $this->getJson('/api/v1/news/final')->assertOk();

        config()->set('media.disk', 'media_s3');
        $storage = Mockery::mock(MediaStorageService::class);
        $storage->shouldReceive('exists')->andReturnTrue();
        $storage->shouldReceive('temporaryUrl')->once()->with($image->image_key, false)
            ->andReturn('https://objects.example.test/signed');
        $this->app->instance(MediaStorageService::class, $storage);

        $this->getJson('/api/v1/news/final')->assertOk()->assertDontSee('objects.example.test');
        $this->get($this->url('final', $image))->assertRedirect('https://objects.example.test/signed')
            ->assertHeaderMissing('X-Robots-Tag');
    }

    private function image(NewsArticle $article, int $width, int $height): NewsArticleImage
    {
        $set = app(ResponsiveMediaStorage::class)->store(app(ResponsiveImagePreparer::class)->prepare(
            UploadedFile::fake()->image('interior.png', $width, $height),
            ResponsiveImageProfile::Content,
            ImagePreparationPolicy::Photo,
        ));

        return $article->images()->create([
            'image_key' => $set->masterKey, 'width' => $width, 'height' => $height, 'alt' => 'Descripción',
            'credit' => 'Autoría', 'source' => 'PRIVATE-SOURCE-MARKER', 'rights_confirmed_at' => now(),
        ]);
    }

    /** @param  list<array{int, string, array<string, mixed>}>  $blocks */
    private function blocks(NewsArticle $article, array $blocks): void
    {
        foreach ($blocks as [$order, $type, $data]) {
            $article->blocks()->create(['sort_order' => $order, 'type' => $type, 'data' => $data]);
        }
    }

    private function url(string $slug, NewsArticleImage $image, ?int $width = null): string
    {
        return $width === null
            ? route('api.v1.news.content-image', [$slug, $image->id])
            : route('api.v1.news.content-image.variant', [$slug, $image->id, $width]);
    }

    private function assertHidden(string $slug, NewsArticleImage $image): void
    {
        $this->get($this->url($slug, $image))->assertNotFound();
        $this->get($this->url($slug, $image, 320))->assertNotFound();
    }
}
