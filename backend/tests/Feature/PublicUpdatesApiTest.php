<?php

namespace Tests\Feature;

use App\Enums\NewsArticleStatus;
use App\Enums\PublicUpdateType;
use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Models\Championship;
use App\Models\NewsArticle;
use App\Models\Player;
use App\Models\Season;
use App\Models\User;
use App\Services\NewsArticleService;
use App\Services\OfficializeLeagueResultService;
use App\Services\PublicUpdatesService;
use App\Services\ReopenLeagueResultService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\TestCase;

/** 6.D.4: public updates are a projection of what is public right now, served to every active account. */
class PublicUpdatesApiTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesOfficialLeagueFixture;
    use DatabaseTruncation;

    private const NEWS = 'news.published';

    private const CHAMPIONSHIP = 'championship.published';

    private const CATEGORY = 'category.published';

    private const LEAGUE = 'league.result_officialized';

    private const CUP = 'cup.result_officialized';

    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-01 10:00:00');
        $this->reader = User::factory()->create(['active' => true]);
    }

    public function test_the_contract_is_minimal_and_identical_for_every_active_account(): void
    {
        $category = $this->publishedBranch();
        NewsArticle::factory()->create(['title' => 'Comunicado del club', 'slug' => 'comunicado', 'excerpt' => 'Extracto interno',
            'status' => NewsArticleStatus::PUBLISHED->value, 'published_at' => '2026-09-30 08:00:00']);
        CategoryOfficialResult::factory()->cup()->create(['category_id' => $category->id, 'officialized_at' => '2026-09-29 08:00:00',
            'officialized_by_name_snapshot' => 'Persona Administradora']);
        CategoryOfficialResult::factory()->create(['category_id' => $category->id, 'officialized_at' => '2026-09-28 08:00:00']);

        $names = ['category_name' => $category->name, 'championship_name' => $category->championship->name];
        $target = ['type' => 'category', 'id' => $category->id];
        $expected = ['message' => null, 'data' => [
            ['type' => self::CHAMPIONSHIP, 'occurred_at' => '2026-10-01T10:00:00.000000Z', 'context' => ['championship_name' => $category->championship->name],
                'target' => ['type' => 'championship', 'id' => $category->championship_id]],
            ['type' => self::CATEGORY, 'occurred_at' => '2026-10-01T10:00:00.000000Z', 'context' => $names, 'target' => $target],
            ['type' => self::NEWS, 'occurred_at' => '2026-09-30T08:00:00.000000Z', 'context' => ['title' => 'Comunicado del club'],
                'target' => ['type' => 'news', 'slug' => 'comunicado']],
            ['type' => self::CUP, 'occurred_at' => '2026-09-29T08:00:00.000000Z', 'context' => $names, 'target' => $target],
            ['type' => self::LEAGUE, 'occurred_at' => '2026-09-28T08:00:00.000000Z', 'context' => $names, 'target' => $target],
        ]];

        $this->assertFalse($this->reader->player()->exists());
        $response = $this->updates();
        $this->assertSame($expected, $response->json());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $player = Player::factory()->create()->user;
        $player->forceFill(['active' => true])->save();
        foreach ([$player, User::factory()->admin()->create(['active' => true])] as $user) {
            $this->assertSame($response->getContent(), $this->actingAs($user)->getJson('/api/v1/updates')->assertOk()->getContent());
        }
        // Every announced target opens for a visitor.
        $this->app['auth']->forgetGuards();
        foreach (['championships/'.$category->championship_id, 'categories/'.$category->id, 'news/comunicado'] as $path) {
            $this->getJson('/api/v1/'.$path)->assertOk();
        }
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_visitors_and_inactive_accounts_are_rejected_while_the_public_resources_stay_open(): void
    {
        $category = $this->publishedBranch();
        NewsArticle::factory()->create(['title' => 'Comunicado', 'slug' => 'comunicado', 'status' => 'published', 'published_at' => now()]);

        $this->assertStringNotContainsString('Comunicado', $this->getJson('/api/v1/updates')->assertUnauthorized()->getContent());
        foreach (['news', 'news/comunicado', 'championships', 'championships/'.$category->championship_id, 'categories/'.$category->id] as $path) {
            $this->getJson('/api/v1/'.$path)->assertOk();
        }

        $inactive = User::factory()->create(['active' => false]);
        $this->actingAs($inactive)->getJson('/api/v1/updates')->assertForbidden()->assertJsonPath('data', null);
    }

    public function test_news_follow_their_effective_publication(): void
    {
        $actor = User::factory()->admin()->create();
        $service = app(NewsArticleService::class);
        $save = fn (NewsArticle $article, NewsArticleStatus $status, ?string $date = null): NewsArticle => $service->update($article, [
            'title' => $article->title, 'slug' => $article->slug, 'excerpt' => $article->excerpt, 'body' => $article->body,
            'image_alt' => 'Imagen de prueba', 'image_source' => 'Prueba', 'image_rights_confirmed' => true,
            'status' => $status->value, 'published_at' => $date,
        ], null, $actor);
        $article = $save(NewsArticle::factory()->withImage()->create(), NewsArticleStatus::DRAFT);
        $this->assertSame([], $this->types());

        // Nothing runs when the time comes: only the clock changes.
        $article = $save($article, NewsArticleStatus::PUBLISHED, '2026-10-02T09:00');
        $this->travelTo('2026-10-02 08:59:59');
        $this->assertSame([], $this->types());
        $this->travelTo('2026-10-02 09:00:00');
        $this->assertSame('2026-10-02T09:00:00.000000Z', $this->updates()->json('data.0.occurred_at'));

        $this->travelTo('2026-10-03 09:00:00');
        $article = $save($article, NewsArticleStatus::DRAFT);
        $this->assertSame([], $this->types());
        $article = $save($article, NewsArticleStatus::PUBLISHED);
        $this->assertSame('2026-10-02T09:00:00.000000Z', $this->updates()->json('data.0.occurred_at'));
        $service->delete($article);
        $this->assertSame([], $this->types());
    }

    public function test_the_first_publication_is_dated_and_neither_edition_nor_republication_moves_it(): void
    {
        $admin = User::factory()->admin()->create(['active' => true]);
        $season = Season::factory()->publiclyVisible()->create();
        $this->saveChampionship($admin, $season, false);
        $championship = Championship::query()->sole();
        $this->saveCategory($admin, $championship, null, false);
        $category = Category::query()->sole();
        $this->assertSame([null, null], [$championship->published_at, $category->published_at]);
        $this->assertSame([], $this->types());

        $this->travelTo('2026-10-02 10:00:00');
        $this->saveChampionship($admin, $season, true, $championship);
        $this->travelTo('2026-10-03 10:00:00');
        $this->saveCategory($admin, $championship, $category, true);
        $published = [[self::CATEGORY, '2026-10-03T10:00:00.000000Z'], [self::CHAMPIONSHIP, '2026-10-02T10:00:00.000000Z']];
        $this->assertSame($published, $this->dated());

        $this->travelTo('2026-10-05 10:00:00');
        $this->saveChampionship($admin, $season, true, $championship);
        $this->saveCategory($admin, $championship, $category, true);
        $this->assertSame($published, $this->dated());

        // Hiding the championship hides its branch without touching the category.
        $this->saveChampionship($admin, $season, false, $championship);
        $this->assertSame([], $this->types());
        $this->saveChampionship($admin, $season, true, $championship);
        $this->assertSame($published, $this->dated());

        $this->saveCategory($admin, $championship, $category, false);
        $this->assertSame([self::CHAMPIONSHIP], $this->types());
        $this->saveCategory($admin, $championship, $category, true);
        $this->assertSame($published, $this->dated());

        foreach ([false, true] as $visible) {
            $this->actingAs($admin)->putJson('/api/v1/admin/seasons/'.$season->id, ['name' => $season->name, 'status' => $season->status->value,
                'is_public' => $visible, 'start_date' => null, 'end_date' => null])->assertOk();
            $this->assertSame($visible ? $published : [], $this->dated());
        }
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_entities_created_public_are_dated_and_a_private_parent_rejects_the_publication(): void
    {
        $admin = User::factory()->admin()->create(['active' => true]);
        $season = Season::factory()->publiclyVisible()->create();
        $this->saveChampionship($admin, $season, true);
        $championship = Championship::query()->sole();
        $this->saveCategory($admin, $championship, null, true);
        $this->assertSame([self::CHAMPIONSHIP, self::CATEGORY], $this->types());

        $hidden = Championship::factory()->create(['season_id' => $season->id]);
        $category = Category::factory()->create(['championship_id' => $hidden->id]);
        $this->actingAs($admin)->putJson('/api/v1/admin/categories/'.$category->id, $this->categoryPayload(true))->assertUnprocessable();
        $this->assertNull($category->fresh()->published_at);
    }

    public function test_entities_from_before_the_migration_are_never_dated_by_editing_or_restoring_their_branch(): void
    {
        $admin = User::factory()->admin()->create(['active' => true]);
        $season = Season::factory()->publiclyVisible()->create();
        $championship = Championship::factory()->publiclyVisible()->create(['season_id' => $season->id]);
        $category = Category::factory()->publiclyVisible()->create(['championship_id' => $championship->id]);

        $this->saveChampionship($admin, $season, true, $championship);
        $this->saveCategory($admin, $championship, $category, true);
        $season->forceFill(['is_public' => false])->save();
        $season->forceFill(['is_public' => true])->save();
        $this->assertSame([], $this->types());
        $this->getJson('/api/v1/categories/'.$category->id)->assertOk();

        // Its own later transition is the first one the system has seen.
        $this->saveCategory($admin, $championship, $category, false);
        $this->saveCategory($admin, $championship, $category, true);
        $this->assertSame([self::CATEGORY], $this->types());
    }

    public function test_an_official_league_appears_once_and_disappears_while_it_is_reopened(): void
    {
        $fixture = $this->createReadySinglesLeague(instrumented: true);
        $actor = $this->createActiveAdmin();
        $category = $fixture['category'];
        $category->forceFill(['is_public' => true])->save();
        $category->championship->forceFill(['is_public' => true])->save();
        $category->championship->season->forceFill(['is_public' => true])->save();
        // The fixture's calendar was already announced privately; nothing below may add to it.
        $private = DB::table('notifications')->count();
        // Every match is already validated, which is not an official result.
        $this->assertSame([], $this->types());

        $officialize = fn () => app(OfficializeLeagueResultService::class)->officialize($category, $actor);
        $officialize();
        $response = $this->updates();
        $this->assertSame([self::LEAGUE], $response->json('data.*.type'));
        foreach ([...$fixture['players']->pluck('nickname')->filter(), $actor->name] as $name) {
            $this->assertStringNotContainsString($name, $response->getContent());
        }

        app(ReopenLeagueResultService::class)->reopen($category, $actor, 'Motivo interno');
        $this->assertSame([], $this->types());

        $this->travelTo('2026-10-04 10:00:00');
        $officialize();
        $this->assertDatabaseCount('category_official_results', 2);
        $this->assertSame([[self::LEAGUE, '2026-10-04T10:00:00.000000Z']], $this->dated());

        $category->forceFill(['is_public' => false])->save();
        $this->assertSame([], $this->types());
        $this->assertDatabaseCount('notifications', $private);
    }

    public function test_the_order_is_total_and_the_limit_is_exact_with_a_constant_number_of_queries(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->updates();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $first = $this->publishedBranch();
        CategoryOfficialResult::factory()->create(['category_id' => $first->id]);
        NewsArticle::factory()->create(['status' => 'published', 'published_at' => now()]);
        $few = $queries();

        // Everything shares the same second.
        foreach (range(1, 12) as $i) {
            $category = $this->publishedBranch();
            CategoryOfficialResult::factory()->create(['category_id' => $category->id]);
            NewsArticle::factory()->create(['slug' => 'noticia-'.$i, 'status' => 'published', 'published_at' => now()]);
        }
        $this->assertSame($few, $queries());
        $this->assertLessThanOrEqual(8, $few);

        $updates = $this->updates();
        $this->assertCount(PublicUpdatesService::LIMIT, $updates->json('data'));
        $this->assertSame([...array_fill(0, 13, self::NEWS), ...array_fill(0, 7, self::CHAMPIONSHIP)], $updates->json('data.*.type'));
        $this->assertSame('noticia-12', $updates->json('data.0.target.slug'));
        $ids = array_column(array_slice($updates->json('data.*.target'), 13), 'id');
        $this->assertSame(Championship::query()->orderByDesc('id')->limit(7)->pluck('id')->all(), $ids);
        $this->assertSame($updates->getContent(), $this->updates()->getContent());

        // The newest item of any source enters the cut, and only once.
        CategoryOfficialResult::factory()->cup()->create(['category_id' => $first->id, 'officialized_at' => CarbonImmutable::now()->addSecond()]);
        $latest = $this->updates()->json('data');
        $this->assertCount(PublicUpdatesService::LIMIT, $latest);
        $this->assertSame(self::CUP, $latest[0]['type']);
        $this->assertCount(PublicUpdatesService::LIMIT, array_unique(array_map(json_encode(...), $latest)));
        $this->assertSame(array_column(PublicUpdateType::cases(), 'value'), [self::NEWS, self::CHAMPIONSHIP, self::CATEGORY, self::LEAGUE, self::CUP]);
    }

    private function publishedBranch(): Category
    {
        $season = Season::factory()->publiclyVisible()->create();
        $championship = Championship::factory()->publiclyVisible()->create(['season_id' => $season->id, 'published_at' => now()]);

        return Category::factory()->publiclyVisible()->create(['championship_id' => $championship->id, 'published_at' => now()]);
    }

    private function updates(): TestResponse
    {
        return $this->actingAs($this->reader)->getJson('/api/v1/updates')->assertOk();
    }

    /** @return list<string> */
    private function types(): array
    {
        return $this->updates()->json('data.*.type');
    }

    /** @return list<array{string, string}> */
    private function dated(): array
    {
        return array_map(fn (array $update): array => [$update['type'], $update['occurred_at']], $this->updates()->json('data'));
    }

    private function saveChampionship(User $admin, Season $season, bool $public, ?Championship $championship = null): void
    {
        $payload = ['season_id' => $season->id, 'name' => 'Campeonato '.$season->id, 'type' => 'singles', 'status' => 'pending',
            'is_public' => $public, 'registration_status' => 'closed'];
        $this->actingAs($admin)->json($championship === null ? 'POST' : 'PUT',
            '/api/v1/admin/championships'.($championship === null ? '' : '/'.$championship->id), $payload)->assertSuccessful();
    }

    /** Through Blade: both administrations share the same mutation service. */
    private function saveCategory(User $admin, Championship $championship, ?Category $category, bool $public): void
    {
        $payload = $this->categoryPayload($public);
        $response = $category === null
            ? $this->actingAs($admin)->post(route('admin.categories.store', $championship), $payload)
            : $this->actingAs($admin)->put(route('admin.categories.update', $category), $payload);
        $response->assertRedirect()->assertSessionHasNoErrors();
    }

    private function categoryPayload(bool $public): array
    {
        return ['name' => 'Categoría', 'gender' => 'male', 'age_group' => 'open', 'status' => 'pending', 'is_public' => $public];
    }
}
