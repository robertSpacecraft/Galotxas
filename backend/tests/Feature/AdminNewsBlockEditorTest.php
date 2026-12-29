<?php

namespace Tests\Feature;

use App\Enums\NewsArticleStatus;
use App\Models\NewsArticle;
use App\Models\NewsArticleImage;
use App\Models\NewsBlock;
use App\Models\User;
use App\Services\Media\ResponsiveImageProfile;
use App\Services\NewsArticleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Concerns\InteractsWithResponsiveMedia;
use Tests\TestCase;

class AdminNewsBlockEditorTest extends TestCase
{
    use InteractsWithResponsiveMedia;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('media_local');
        config()->set('media.disk', 'media_local');
        $this->travelTo('2026-12-29 10:00:00');
        $this->admin = User::factory()->admin()->create();
    }

    public function test_complete_document_is_saved_and_offered_back_to_the_editor(): void
    {
        $article = $this->article();
        $id = $this->upload($article)->id;
        $blocks = [
            $this->heading('Final'),
            ['type' => 'text', 'data' => ['paragraphs' => [[['text' => 'Hola '], ['text' => 'club', 'bold' => true, 'href' => '/club']]]]],
            $this->imageBlock($id),
            ['type' => 'gallery', 'data' => ['images' => [['image_id' => $id, 'caption' => 'Pie']]]],
            ['type' => 'list', 'data' => ['ordered' => false, 'items' => ['Uno']]],
            ['type' => 'button', 'data' => ['label' => 'Ver', 'url' => 'https://example.test']],
            ['type' => 'document_link', 'data' => ['label' => 'Bases', 'url' => '/bases.pdf']],
        ];

        $this->save($article, $blocks, [$id])->assertOk()
            ->assertExactJson(['redirect' => route('admin.news-articles.edit', $article)]);

        $article->refresh();
        $this->assertSame(2, $article->edit_version);
        $this->assertSame("Final\n\nHola club\n\n- Uno", $article->body);
        $this->assertSame($blocks, $article->blocks->map(fn (NewsBlock $block): array => [
            'type' => $block->type->value, 'data' => $block->data,
        ])->all());
        $this->assertSame(range(0, 6), $article->blocks->pluck('sort_order')->all());
        $image = $article->images()->sole();
        $this->assertSame(['Descripción', $this->admin->id], [$image->alt, $image->rights_confirmed_by]);

        $response = $this->actingAs($this->admin)->get(route('admin.news-articles.edit', $article))->assertOk()
            ->assertSee('id="news-editor"', false)->assertDontSee('name="body"', false)
            ->assertDontSee($image->image_key, false);
        $this->assertSame($blocks, $response->viewData('document')['blocks']);

        // Saving again replaces the document instead of adding to it.
        $this->save($article, [$this->heading('Otra')])->assertOk();
        $this->assertSame(['Otra'], $article->blocks()->get()->pluck('data.text')->all());
    }

    public function test_editor_payload_cannot_break_out_of_its_script_element(): void
    {
        $article = $this->article();
        // Not reachable through the form: escaping must not depend on validation.
        $article->blocks()->create(['type' => 'heading', 'sort_order' => 0, 'data' => ['level' => 2, 'text' => '</script><script>alert(1)</script>']]);

        $this->actingAs($this->admin)->get(route('admin.news-articles.edit', $article))->assertOk()
            ->assertDontSee('<script>alert(1)', false);
    }

    public function test_invalid_or_incomplete_requests_change_nothing(): void
    {
        $article = $this->article();
        $this->save($article, [$this->heading('Guardado')])->assertOk();

        $this->save($article, [$this->heading('Bien'), ['type' => 'button', 'data' => ['label' => 'x', 'url' => 'javascript:alert(1)']]])
            ->assertUnprocessable()->assertJsonValidationErrors('blocks.1');
        $payload = $this->payload($article, [$this->heading('x')]);
        unset($payload['document']);
        $this->send($article, $payload)->assertUnprocessable()->assertJsonValidationErrors('document');
        $payload = $this->payload($article, [$this->heading('x')]);
        unset($payload['edit_version']);
        $this->send($article, $payload)->assertUnprocessable()->assertJsonValidationErrors('edit_version');

        $this->assertSame([2, 'Guardado'], [$article->refresh()->edit_version, $article->body]);
        // The projection is never taken from the request.
        $this->save($article, [], [], ['body' => 'Falsificado'])->assertOk();
        $this->assertSame($article->excerpt, $article->refresh()->body);
    }

    public function test_stale_saves_are_rejected_without_losing_the_current_content_or_media(): void
    {
        $article = $this->article();
        $stale = NewsArticle::query()->findOrFail($article->id);
        $id = $this->upload($article)->id;
        $this->save($article, [$this->imageBlock($id)], [$id])->assertOk();
        $files = Storage::disk('media_local')->allFiles();

        $this->save($stale, [$this->heading('Antiguo')], [], [
            'image' => UploadedFile::fake()->image('cover.png', 100, 50),
        ])->assertConflict()->assertJsonValidationErrors('edit_version');

        $this->assertSame($files, Storage::disk('media_local')->allFiles());
        $this->assertSame(['image'], $article->blocks()->get()->map(fn (NewsBlock $block): string => $block->type->value)->all());
        $this->assertNull($article->refresh()->image_key);
    }

    public function test_failure_while_saving_rolls_everything_back_and_compensates_the_cover(): void
    {
        $article = $this->article();
        $kept = $this->upload($article);
        $this->save($article, [$this->heading('Uno'), $this->imageBlock($kept->id)], [$kept->id])->assertOk();
        $files = Storage::disk('media_local')->allFiles();
        $article->refresh();

        NewsArticle::updating(fn () => throw new RuntimeException('forced'));
        try {
            $this->save($article, [$this->heading('Dos')], [], [
                'image' => UploadedFile::fake()->image('cover.png', 100, 50),
            ])->assertServerError();
        } finally {
            NewsArticle::flushEventListeners();
        }

        $this->assertSame(2, $article->fresh()->edit_version);
        $this->assertSame(['Uno', null], $article->blocks()->get()->pluck('data.text')->all());
        $this->assertModelExists($kept);
        $this->assertSame($files, Storage::disk('media_local')->allFiles());
    }

    public function test_uploads_are_private_pending_and_cleaned_by_the_next_save(): void
    {
        $article = $this->article();
        $used = $this->upload($article);
        $abandoned = $this->upload($article);
        $this->assertResponsiveSet($used->image_key, ResponsiveImageProfile::Content);
        $this->assertStringStartsWith('cms/', $used->image_key);
        $this->assertNull($used->rights_confirmed_at);

        $this->save($article, [$this->imageBlock($used->id)], [$used->id])->assertOk();
        $this->assertModelMissing($abandoned);
        $this->assertOnlyResponsiveSet($used->image_key);

        $this->actingAs($this->admin)->get(route('admin.news-articles.images.show', [$article, $used]))->assertOk()
            ->assertHeader('X-Accel-Redirect', '/_private-media/'.$used->image_key)
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_images_belong_to_their_article_and_to_administrators(): void
    {
        $article = $this->article();
        $other = $this->article();
        $foreign = $this->upload($other);

        $this->save($article, [$this->heading('x'), $this->imageBlock($foreign->id)], [$foreign->id])
            ->assertUnprocessable()->assertJsonValidationErrors('blocks.1');
        $this->assertModelExists($foreign);
        $this->assertSame(1, $article->refresh()->edit_version);
        $this->actingAs($this->admin)->get(route('admin.news-articles.images.show', [$article, $foreign]))->assertNotFound();

        $text = NewsArticle::factory()->create();
        $image = fn (): array => ['image' => UploadedFile::fake()->image('a.png', 40, 40)];
        $this->postJson(route('admin.news-articles.images.store', $text), $image())->assertNotFound();
        $this->postJson(route('admin.news-articles.images.store', $article), [
            'image' => UploadedFile::fake()->createWithContent('fake.png', 'not an image'),
        ])->assertUnprocessable()->assertJsonValidationErrors('image');

        $this->actingAs(User::factory()->create());
        $this->postJson(route('admin.news-articles.images.store', $article), $image())->assertForbidden();
        $this->get(route('admin.news-articles.images.show', [$other, $foreign]))->assertForbidden();
        $this->send($article, $this->payload($article, []))->assertForbidden();
        auth()->logout();
        $this->postJson(route('admin.news-articles.images.store', $article), $image())->assertUnauthorized();
        $this->get(route('admin.news-articles.images.show', [$other, $foreign]))->assertRedirect(route('admin.login'));
        $this->assertDatabaseCount('news_article_images', 1);
    }

    public function test_upload_is_compensated_when_it_cannot_be_registered(): void
    {
        $article = $this->article();
        NewsArticleImage::creating(fn () => throw new RuntimeException('forced'));
        try {
            $this->uploadResponse($article)->assertServerError();
        } finally {
            NewsArticleImage::flushEventListeners();
        }
        $this->assertSame([], Storage::disk('media_local')->allFiles());

        for ($i = 0; $i < NewsArticleService::MAX_IMAGES; $i++) {
            $article->images()->create(['image_key' => "cms/fixture-{$i}", 'width' => 1, 'height' => 1]);
        }
        $this->uploadResponse($article)->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->assertSame([], Storage::disk('media_local')->allFiles());
    }

    public function test_publication_requires_cover_content_and_complete_interior_images(): void
    {
        $article = $this->article();
        $id = $this->upload($article)->id;

        $this->save($article, [], [], ['status' => 'published'])->assertUnprocessable()
            ->assertJsonValidationErrors(['document', 'image', 'image_alt', 'image_source', 'image_rights_confirmed']);
        $incomplete = [['id' => $id, 'alt' => '', 'credit' => '', 'source' => '', 'rights_confirmed' => false]];
        $document = json_encode(['blocks' => [$this->imageBlock($id)], 'images' => $incomplete]);
        $this->save($article, [], [], [...$this->cover(), 'document' => $document])
            ->assertUnprocessable()->assertJsonValidationErrors('blocks.0')->assertJsonMissingValidationErrors('image');
        $this->assertSame(NewsArticleStatus::DRAFT, $article->refresh()->status);

        // A draft may stay incomplete.
        $this->save($article, [], [], ['document' => $document])->assertOk();

        $this->save($article, [$this->imageBlock($id)], [$id], [...$this->cover(), 'published_at' => '2026-12-30T10:00'])->assertOk();
        $this->assertSame('scheduled', strtolower($article->refresh()->publicationState()->name));
        $this->getJson('/api/v1/news/'.$article->slug)->assertNotFound();
    }

    public function test_published_article_is_edited_in_place_without_moving_its_date_or_updates(): void
    {
        $article = $this->article();
        $first = $this->upload($article);
        $this->save($article, [$this->heading('Uno'), $this->imageBlock($first->id)], [$first->id], $this->cover())->assertOk();
        $updates = $this->updates();
        $this->assertCount(1, $updates);

        $this->travelTo('2026-12-30 12:00:00');
        $second = $this->upload($article);
        // The public keeps the saved version while the new image is pending.
        $this->getJson('/api/v1/news/'.$article->slug)->assertOk()->assertJsonPath('data.body', 'Uno')
            ->assertJsonMissingPath('data.blocks')->assertDontSee('cms/', false);

        $edit = ['status' => 'published', 'image_rights_confirmed' => '1', 'published_at' => '2026-12-29T10:00'];
        $this->save($article, [$this->heading('Dos'), $this->imageBlock($second->id)], [$second->id], $edit)->assertOk();

        $article->refresh();
        $this->assertTrue($article->isEffectivelyPublished());
        $this->assertSame('2026-12-29 10:00:00', $article->published_at->format('Y-m-d H:i:s'));
        $this->assertModelMissing($first);
        Storage::disk('media_local')->assertMissing($first->image_key);
        $this->assertResponsiveSet($second->image_key);
        $this->assertSame($updates, $this->updates());
        $this->getJson('/api/v1/news/'.$article->slug)->assertOk()->assertJsonPath('data.body', 'Dos');

        // Rights keep their first confirmation until it is withdrawn.
        $confirmed = $second->refresh()->rights_confirmed_at;
        $this->travelTo('2026-12-31 12:00:00');
        $this->save($article, [$this->imageBlock($second->id)], [$second->id], $edit)->assertOk();
        $this->assertEquals($confirmed, $second->refresh()->rights_confirmed_at);
        $document = json_encode(['blocks' => [$this->imageBlock($second->id)], 'images' => [
            ['id' => $second->id, 'alt' => 'a', 'credit' => null, 'source' => 'b', 'rights_confirmed' => false],
        ]]);
        $this->save($article, [], [], ['document' => $document])->assertOk();
        $this->assertNull($second->refresh()->rights_confirmed_by);
    }

    public function test_cleanup_waits_for_the_commit_and_tolerates_storage_failures(): void
    {
        $article = $this->article();
        $image = $this->upload($article);
        $files = Storage::disk('media_local')->allFiles();

        DB::beginTransaction();
        $this->save($article, [$this->heading('Sin imagen')])->assertOk();
        $this->assertSame($files, Storage::disk('media_local')->allFiles());
        DB::rollBack();
        $article->refresh();
        $this->assertModelExists($image);

        $this->failMediaDeletion([$image->image_key]);
        $this->save($article, [$this->heading('Sin imagen')])->assertOk();
        $this->assertModelMissing($image);
        $this->assertSame([$image->image_key], Storage::disk('media_local')->allFiles());
    }

    public function test_deleting_the_article_removes_every_object_including_pending_uploads(): void
    {
        $article = $this->article();
        $used = $this->upload($article);
        $this->save($article, [$this->imageBlock($used->id)], [$used->id], $this->cover())->assertOk();
        $this->upload($article);

        $this->actingAs($this->admin)->delete(route('admin.news-articles.destroy', $article))->assertRedirect();

        $this->assertSoftDeleted($article);
        $this->assertDatabaseCount('news_article_images', 0);
        $this->assertSame([], Storage::disk('media_local')->allFiles());
        $this->uploadResponse($article)->assertNotFound();
    }

    public function test_text_articles_keep_their_form_rules_and_body(): void
    {
        $article = NewsArticle::factory()->create(['body' => "Uno.\n\nDos."]);
        $this->actingAs($this->admin)->get(route('admin.news-articles.edit', $article))->assertOk()
            ->assertSee('name="body"', false)->assertDontSee('news-editor', false);

        $payload = [
            'title' => 'Editada', 'slug' => $article->slug, 'excerpt' => 'Resumen', 'body' => "Tres.\n\nCuatro.",
            'status' => 'draft',
            // Neither the version nor the document apply to this format.
            'edit_version' => 99, 'document' => '{"blocks":[],"images":[]}', 'content_format' => 'blocks',
        ];
        foreach ([1, 2] as $attempt) {
            $this->put(route('admin.news-articles.update', $article), $payload)->assertRedirect()->assertSessionHasNoErrors();
        }
        $article->refresh();
        $this->assertSame(["Tres.\n\nCuatro.", false, 1], [$article->body, $article->usesBlocks(), $article->edit_version]);
        $this->assertDatabaseCount('news_blocks', 0);
    }

    private function article(): NewsArticle
    {
        return NewsArticle::factory()->blocks()->create();
    }

    private function heading(string $text): array
    {
        return ['type' => 'heading', 'data' => ['level' => 2, 'text' => $text]];
    }

    private function imageBlock(int $id): array
    {
        return ['type' => 'image', 'data' => ['image_id' => $id, 'caption' => null]];
    }

    /** @return array<string, mixed> */
    private function cover(): array
    {
        return [
            'image' => UploadedFile::fake()->image('cover.png', 400, 200),
            'image_alt' => 'Portada', 'image_source' => 'Archivo', 'image_rights_confirmed' => '1', 'status' => 'published',
        ];
    }

    private function uploadResponse(NewsArticle $article): TestResponse
    {
        return $this->actingAs($this->admin)->postJson(route('admin.news-articles.images.store', $article), [
            'image' => UploadedFile::fake()->image('interior.png', 700, 400),
        ]);
    }

    private function upload(NewsArticle $article): NewsArticleImage
    {
        return NewsArticleImage::query()->findOrFail($this->uploadResponse($article)->assertCreated()->json('id'));
    }

    /** @param  list<int>  $imageIds */
    private function payload(NewsArticle $article, array $blocks, array $imageIds = [], array $overrides = []): array
    {
        return [
            'title' => $article->title, 'slug' => $article->slug, 'excerpt' => $article->excerpt, 'status' => 'draft',
            'image_alt' => $article->image_alt, 'image_source' => $article->image_source, 'edit_version' => $article->edit_version,
            'document' => json_encode(['blocks' => $blocks, 'images' => array_map(static fn (int $id): array => [
                'id' => $id, 'alt' => 'Descripción', 'credit' => null, 'source' => 'Archivo del Club', 'rights_confirmed' => true,
            ], $imageIds)], JSON_THROW_ON_ERROR),
            ...$overrides,
        ];
    }

    private function send(NewsArticle $article, array $payload): TestResponse
    {
        return $this->putJson(route('admin.news-articles.update', $article), $payload);
    }

    /** Saves from the version held by $article and leaves it up to date when accepted. */
    private function save(NewsArticle $article, array $blocks, array $imageIds = [], array $overrides = []): TestResponse
    {
        $response = $this->actingAs($this->admin)->send($article, $this->payload($article, $blocks, $imageIds, $overrides));
        if ($response->isOk()) {
            $article->refresh();
        }

        return $response;
    }

    private function updates(): array
    {
        return $this->actingAs($this->admin)->getJson('/api/v1/updates')->assertOk()->json('data');
    }
}
