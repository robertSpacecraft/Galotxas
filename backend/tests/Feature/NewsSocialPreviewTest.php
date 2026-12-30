<?php

namespace Tests\Feature;

use App\Models\NewsArticle;
use App\Models\User;
use App\Services\Media\Exceptions\MediaStorageException;
use App\Services\Media\MediaStorageService;
use App\Services\NewsSocialImage;
use GdImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\TestCase;

class NewsSocialPreviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('media_local');
        config()->set('media.disk', 'media_local');
    }

    public function test_both_formats_deliver_a_small_jpeg_without_touching_the_cover(): void
    {
        foreach ([NewsArticle::factory(), NewsArticle::factory()->blocks()] as $factory) {
            $article = $this->withCover($factory->published()->create());
            $before = [$article->fresh()->getAttributes(), Storage::disk('media_local')->allFiles()];

            $response = $this->get($this->url($article))->assertOk()
                ->assertHeader('Content-Type', 'image/jpeg')
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeaderMissing('X-Robots-Tag');
            $this->assertSocialJpeg($response);
            $this->assertStringNotContainsString($article->image_key, implode(' ', $response->headers->all('cache-control')).$this->url($article));
            $this->assertSame($before, [$article->fresh()->getAttributes(), Storage::disk('media_local')->allFiles()]);
        }
    }

    public function test_noisy_covers_stay_under_the_limit_and_portraits_are_not_cropped(): void
    {
        $article = NewsArticle::factory()->published()->create();
        $noise = imagecreatetruecolor(1200, 630);
        mt_srand(1);
        for ($x = 0; $x < 1200; $x++) {
            for ($y = 0; $y < 630; $y++) {
                imagesetpixel($noise, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }
        $this->storeCover($article, $noise);
        $this->assertSocialJpeg($this->get($this->url($article))->assertOk());

        // A red poster with a green top edge: the edge survives and the sides are filled.
        $poster = imagecreatetruecolor(400, 800);
        imagefill($poster, 0, 0, 0xFF0000);
        imagefilledrectangle($poster, 0, 0, 399, 80, 0x00FF00);
        $this->storeCover($article, $poster);
        $jpeg = $this->assertSocialJpeg($this->get($this->url($article))->assertOk());
        $this->assertSame('green', $this->colour($jpeg, 600, 20));
        $this->assertSame('red', $this->colour($jpeg, 600, 600));
        $this->assertSame('blue', $this->colour($jpeg, 50, 300));
    }

    public function test_replacing_the_cover_changes_the_url_and_retires_the_previous_one(): void
    {
        $article = $this->withCover(NewsArticle::factory()->published()->create());
        $old = $this->getJson('/api/v1/news/'.$article->slug)->json('data.social_image.url');
        $this->get($old)->assertOk();

        $this->withCover($article);

        $new = $this->getJson('/api/v1/news/'.$article->slug)->json('data.social_image.url');
        $this->assertNotSame($old, $new);
        $this->get($new)->assertOk();
        $this->get($old)->assertNotFound();
    }

    public function test_unpublished_missing_and_failing_covers_reveal_nothing(): void
    {
        foreach (['draft', 'scheduled'] as $state) {
            $article = $this->withCover(NewsArticle::factory()->{$state}()->create());
            $this->get($this->url($article))->assertNotFound();
        }
        $deleted = $this->withCover(NewsArticle::factory()->published()->create());
        $deleted->delete();
        $this->get($this->url($deleted))->assertNotFound();

        $article = NewsArticle::factory()->published()->create();
        $this->get($this->url($article))->assertNotFound();
        $this->get('/api/v1/news/'.$article->slug.'/social/'.str_repeat('0', 16))->assertNotFound();
        $this->get('/api/v1/news/'.$article->slug.'/social/x')->assertNotFound();

        Storage::disk('media_local')->put($article->image_key, 'not-an-image');
        $this->get($this->url($article))->assertStatus(503);
        $storage = Mockery::mock(MediaStorageService::class);
        $storage->shouldReceive('exists')->andThrow(new MediaStorageException('SECRET-KEY-DO-NOT-LEAK'));
        $this->app->instance(MediaStorageService::class, $storage);
        $this->get($this->url($article))->assertStatus(503)->assertDontSee('SECRET-KEY-DO-NOT-LEAK');
    }

    public function test_admin_previews_a_saved_draft_that_stays_private(): void
    {
        config()->set('app.frontend_url', 'https://web.example.test');
        $article = $this->withCover(NewsArticle::factory()->blocks()->draft()->create([
            'title' => 'Título <b>visible</b>', 'excerpt' => 'Resumen visible', 'image_source' => 'PRIVATE-SOURCE',
        ]));
        $image = $article->images()->create([
            'image_key' => 'cms/'.Str::uuid().'.png', 'width' => 40, 'height' => 30, 'source' => 'PRIVATE-SOURCE',
        ]);
        foreach ([
            ['heading', ['level' => 3, 'text' => 'Parte']],
            ['text', ['paragraphs' => [[['text' => 'Hola <i> '], ['text' => 'club', 'bold' => true, 'italic' => true, 'href' => '/club']]]]],
            ['image', ['image_id' => $image->id, 'caption' => 'Pie']],
            ['gallery', ['images' => [['image_id' => $image->id, 'caption' => 'Pie de galería']]]],
            ['list', ['ordered' => true, 'items' => ['<script>alert(1)</script>']]],
            ['button', ['label' => 'Escribir', 'url' => 'mailto:club@example.test']],
            ['document_link', ['label' => 'Bases', 'url' => 'https://example.test/b.pdf']],
        ] as $order => [$type, $data]) {
            $article->blocks()->create(['sort_order' => $order, 'type' => $type, 'data' => $data]);
        }
        $preview = route('admin.news-articles.preview', $article);
        $social = route('admin.news-articles.social-image', $article);

        $this->get($preview)->assertRedirect(route('admin.login'));
        $this->get($social)->assertRedirect(route('admin.login'));
        $this->actingAs(User::factory()->create())->get($preview)->assertForbidden();
        $this->actingAs(User::factory()->create())->get($social)->assertForbidden();

        $this->actingAs(User::factory()->admin()->create());
        $this->get($preview)->assertOk()
            ->assertSee('Título <b>visible</b>')
            ->assertSeeInOrder([
                '<h3>Parte</h3>',
                '<p>Hola &lt;i&gt; <a href="https://web.example.test/club" target="_blank" rel="noopener noreferrer"><strong><em>club</em></strong></a></p>',
                route('admin.news-articles.images.show', [$article, $image]), 'Pie de galería', '<ol>',
                '&lt;script&gt;alert(1)&lt;/script&gt;', 'href="mailto:club@example.test"', 'href="https://example.test/b.pdf"',
            ], false)
            ->assertDontSee('PRIVATE-SOURCE')->assertDontSee($article->image_key)->assertDontSee('/api/v1/news/');
        $this->assertSocialJpeg($this->get($social)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow'));

        $this->get(route('admin.news-articles.edit', $article))->assertOk()
            ->assertSee($preview, false)->assertSee($social, false)
            ->assertSee('web.example.test')->assertSee('Resumen visible');
        $article->update(['seo_title' => 'Título SEO', 'seo_description' => 'Descripción SEO']);
        $this->get(route('admin.news-articles.edit', $article))
            ->assertSee('<strong>Título SEO</strong>', false)->assertSee('<span>Descripción SEO</span>', false);

        $this->getJson('/api/v1/news/'.$article->slug)->assertNotFound();
        $this->get($this->url($article))->assertNotFound();
    }

    public function test_text_articles_keep_their_form_and_have_no_preview(): void
    {
        $article = $this->withCover(NewsArticle::factory()->published()->create());
        $this->actingAs(User::factory()->admin()->create());

        $this->get(route('admin.news-articles.preview', $article))->assertNotFound();
        $this->get(route('admin.news-articles.social-image', $article))->assertNotFound();
        $this->get(route('admin.news-articles.edit', $article))->assertOk()
            ->assertDontSee('Vista previa</a>', false)->assertDontSee('Al compartir el enlace');
    }

    private function withCover(NewsArticle $article): NewsArticle
    {
        $image = imagecreatetruecolor(320, 180);
        imagefill($image, 0, 0, 0xFF0000);

        return $this->storeCover($article, $image);
    }

    private function storeCover(NewsArticle $article, GdImage $image): NewsArticle
    {
        ob_start();
        imagepng($image);
        $key = 'news/'.Str::uuid().'.png';
        Storage::disk('media_local')->put($key, ob_get_clean());
        $article->update(['image_key' => $key, 'image_width' => imagesx($image), 'image_height' => imagesy($image)]);

        return $article;
    }

    private function url(NewsArticle $article): string
    {
        return route('api.v1.news.social-image', [$article->slug, app(NewsSocialImage::class)->version($article)]);
    }

    private function assertSocialJpeg(TestResponse $response): GdImage
    {
        $bytes = $response->getContent();
        $size = getimagesizefromstring($bytes);
        $this->assertSame([1200, 630, 'image/jpeg'], [$size[0], $size[1], $size['mime']]);
        $this->assertLessThan(600_000, strlen($bytes));

        return imagecreatefromstring($bytes);
    }

    private function colour(GdImage $image, int $x, int $y): string
    {
        $rgb = imagecolorsforindex($image, imagecolorat($image, $x, $y));

        return array_search(max($rgb['red'], $rgb['green'], $rgb['blue']), array_slice($rgb, 0, 3), true);
    }
}
