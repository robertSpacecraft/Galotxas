<?php

namespace Tests\Feature;

use App\Enums\NewsArticleStatus;
use App\Models\NewsArticle;
use App\Models\NewsArticleImage;
use App\Models\User;
use App\Services\Media\ImagePreparationPolicy;
use App\Services\Media\MediaStorageService;
use App\Services\Media\ResponsiveImagePreparer;
use App\Services\Media\ResponsiveImageProfile;
use App\Services\Media\ResponsiveMediaStorage;
use App\Services\NewsArticleService;
use App\Services\NewsBlockDocument;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;

/**
 * N4.2: a public read never mixes two versions of an article. The edit is committed by the real
 * service, on its own connection, right after a chosen query of the reader: no timing involved.
 */
class PublicNewsReadConsistencyTest extends TestCase
{
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    private const WRITER = 'news_writer';

    private User $admin;

    private NewsArticle $article;

    private NewsArticleImage $published;

    private NewsArticleImage $pending;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('media_local');
        config()->set('media.disk', 'media_local');
        config()->set('database.connections.'.self::WRITER, config('database.connections.'.DB::getDefaultConnection()));
        // The reader must not depend on the default isolation of the server.
        DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');

        $this->admin = User::factory()->admin()->create();
        $this->article = NewsArticle::factory()->blocks()->published()->create(['slug' => 'final']);
        $this->published = $this->image('PUBLISHED');
        $this->save(NewsArticleStatus::PUBLISHED, 'PUBLISHED', $this->published);
        $this->pending = $this->image('DRAFT');
    }

    protected function tearDown(): void
    {
        DB::purge(self::WRITER);

        parent::tearDown();
    }

    /** The reader queries the article and then its blocks and images. */
    public static function interruptions(): array
    {
        return ['after the article' => [1], 'between blocks and images' => [2]];
    }

    #[DataProvider('interruptions')]
    public function test_detail_returns_the_published_version_when_it_is_withdrawn_meanwhile(int $query): void
    {
        $before = $this->getJson('/api/v1/news/final')->assertOk()->json('data');
        $this->assertSame(['heading', 'image'], array_column($before['blocks'], 'type'));

        $this->editAfterQuery($query, NewsArticleStatus::DRAFT);
        $response = $this->getJson('/api/v1/news/final')->assertOk()->assertDontSee('DRAFT');

        $this->assertSame($before, $response->json('data'));
        $this->getJson('/api/v1/news/final')->assertNotFound();
    }

    #[DataProvider('interruptions')]
    public function test_detail_never_mixes_two_published_versions(int $query): void
    {
        $before = $this->getJson('/api/v1/news/final')->assertOk()->json('data');

        $this->editAfterQuery($query, NewsArticleStatus::PUBLISHED);
        $this->assertSame($before, $this->getJson('/api/v1/news/final')->assertOk()->json('data'));

        $after = $this->getJson('/api/v1/news/final')->assertOk()->assertDontSee('PUBLISHED')->json('data');
        $this->assertSame(['DRAFT', 'DRAFT'], [$after['body'], $after['blocks'][1]['data']['alt']]);
    }

    public static function pendingImageRequests(): array
    {
        return [
            'master, after the article' => [null, 1], 'master, after the image' => [null, 2],
            'variant, after the article' => [320, 1], 'variant, after the image' => [320, 2],
        ];
    }

    #[DataProvider('pendingImageRequests')]
    public function test_a_pending_image_first_cited_by_a_draft_is_never_delivered(?int $width, int $query): void
    {
        $this->get($this->url($this->pending, $width))->assertNotFound();

        $this->editAfterQuery($query, NewsArticleStatus::DRAFT);
        $this->get($this->url($this->pending, $width))->assertNotFound()->assertHeaderMissing('X-Accel-Redirect');

        $this->assertSame([$this->pending->id], $this->article->images()->pluck('id')->all());
        $this->get($this->url($this->pending, $width))->assertNotFound();
    }

    #[DataProvider('pendingImageRequests')]
    public function test_a_withdrawn_image_is_delivered_only_while_its_object_exists(?int $width, int $query): void
    {
        $this->get($this->url($this->published, $width))->assertOk();

        // The committed edit removes the object, so the older version can no longer be delivered.
        $this->editAfterQuery($query, NewsArticleStatus::DRAFT);
        $this->get($this->url($this->published, $width))->assertNotFound()->assertHeaderMissing('X-Accel-Redirect');
    }

    public function test_storage_is_used_without_an_open_transaction(): void
    {
        $levels = [];
        $storage = app(MediaStorageService::class);
        $this->app->instance(MediaStorageService::class, new class($storage, $levels) extends MediaStorageService
        {
            public function __construct(private readonly MediaStorageService $inner, private array &$levels) {}

            public function exists(string $key): bool
            {
                $this->levels[] = [DB::transactionLevel(), DB::connection()->getPdo()->inTransaction()];

                return $this->inner->exists($key);
            }

            public function metadata(string $key): array
            {
                return $this->inner->metadata($key);
            }
        });

        $this->get($this->url($this->published))->assertOk();
        $this->get($this->url($this->pending))->assertNotFound();
        $this->getJson('/api/v1/news/inexistente')->assertNotFound();

        $this->assertSame([[0, false]], $levels);
        $this->assertSame([0, false], [DB::transactionLevel(), DB::connection()->getPdo()->inTransaction()]);
        // The read-only mode only applied to those transactions.
        $this->article->refresh()->touch();
    }

    /** Commits a real edit from another connection when the reader finishes its nth news query. */
    private function editAfterQuery(int $target, NewsArticleStatus $status): void
    {
        $reader = DB::connection();
        $seen = 0;
        DB::listen(function (QueryExecuted $query) use ($reader, $target, $status, &$seen): void {
            if ($query->connection !== $reader || ! str_contains($query->sql, 'news_') || ++$seen !== $target) {
                return;
            }
            $readerId = $reader->selectOne('SELECT CONNECTION_ID() AS id')->id;
            $default = DB::getDefaultConnection();
            DB::setDefaultConnection(self::WRITER);
            try {
                DB::statement('SET SESSION innodb_lock_wait_timeout = 2');
                $this->assertNotSame($readerId, DB::selectOne('SELECT CONNECTION_ID() AS id')->id);
                $this->save($status, 'DRAFT', $this->pending);
                $this->assertSame(0, DB::transactionLevel());
            } finally {
                DB::setDefaultConnection($default);
            }
        });
    }

    private function save(NewsArticleStatus $status, string $marker, NewsArticleImage $image): void
    {
        $current = NewsArticle::query()->findOrFail($this->article->id);
        app(NewsArticleService::class)->update($current, [
            'title' => 'Final', 'slug' => 'final', 'excerpt' => 'Resumen', 'status' => $status->value,
            'edit_version' => $current->edit_version, 'image_alt' => 'Portada', 'image_source' => 'Archivo',
            'image_rights_confirmed' => true,
        ], null, $this->admin, NewsBlockDocument::fromJson(json_encode([
            'blocks' => [
                ['type' => 'heading', 'data' => ['level' => 2, 'text' => $marker]],
                ['type' => 'image', 'data' => ['image_id' => $image->id, 'caption' => $marker]],
            ],
            'images' => [['id' => $image->id, 'alt' => $marker, 'credit' => null, 'source' => 'Archivo', 'rights_confirmed' => true]],
        ], JSON_THROW_ON_ERROR)));
    }

    private function image(string $alt): NewsArticleImage
    {
        $set = app(ResponsiveMediaStorage::class)->store(app(ResponsiveImagePreparer::class)->prepare(
            UploadedFile::fake()->image('interior.png', 700, 400), ResponsiveImageProfile::Content, ImagePreparationPolicy::Photo,
        ));

        return $this->article->images()->create([
            'image_key' => $set->masterKey, 'width' => 700, 'height' => 400, 'alt' => $alt,
        ]);
    }

    private function url(NewsArticleImage $image, ?int $width = null): string
    {
        return $width === null
            ? route('api.v1.news.content-image', ['final', $image->id])
            : route('api.v1.news.content-image.variant', ['final', $image->id, $width]);
    }
}
