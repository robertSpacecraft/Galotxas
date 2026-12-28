<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Models\Championship;
use App\Models\NewsArticle;
use App\Models\Player;
use App\Models\Season;
use App\Models\User;
use App\Services\ClubUpdateViewService;
use App\Services\ProfilePhotoService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\AssertsNotifications;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;

/** 6.D.4-c: one reference per account decides the general indicator. */
class ClubUpdateViewTest extends TestCase
{
    use AssertsNotifications;
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    private const NOW = '2026-10-01 10:00:00';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(self::NOW);
        $this->user = User::factory()->create(['active' => true]);
    }

    public function test_confirming_requires_an_active_account_and_an_unmodified_date(): void
    {
        $url = '/api/v1/updates/seen';
        $until = ['until' => '2026-10-01T09:00:00.000000Z'];
        $this->postJson($url, $until)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['active' => false]))->postJson($url, $until)->assertForbidden();
        $this->actingAs($this->user);
        foreach ([null, '', 'ayer', '2026-10-01', '2026-10-01T09:00:00Z', '2026-10-01T09:00:00.000Z', '2026-10-01T09:00:00.5Z', '2026-02-30T09:00:00.000000Z',
            '2026-10-01T09:00:00.000000+02:00', ['2026-10-01T09:00:00.000000Z']] as $invalid) {
            $this->postJson($url, ['until' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('until');
        }
        $this->assertDatabaseCount('club_update_views', 0);
    }

    public function test_an_account_without_reference_sees_the_indicator_only_when_there_is_something(): void
    {
        $player = Player::factory()->create()->user;
        $player->forceFill(['active' => true])->save();
        foreach ([$this->user, $player] as $account) {
            $this->assertFalse($this->hasNew($account));
        }
        $this->news('2026-01-01 08:00:00');
        foreach ([$this->user, $player] as $account) {
            $this->assertTrue($this->hasNew($account));
        }
        // Reading the indicator or the list confirms nothing.
        $this->actingAs($this->user)->getJson('/api/v1/updates')->assertOk();
        $this->assertDatabaseCount('club_update_views', 0);

        $this->consult($this->user)->assertExactJson(['message' => null, 'data' => ['has_new_club_updates' => false]])
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertFalse($this->hasNew($this->user));
        $this->assertTrue($this->hasNew($player));
        $this->assertSame([[$this->user->id, '2026-01-01 08:00:00']], $this->references());
    }

    public function test_each_source_turns_it_on_again_once_per_later_event(): void
    {
        $season = Season::factory()->publiclyVisible()->create();
        $championship = Championship::factory()->publiclyVisible()->create(['season_id' => $season->id]);
        $category = Category::factory()->publiclyVisible()->create(['championship_id' => $championship->id]);
        $this->assertFalse($this->hasNew(), 'Sin fecha de publicación no hay novedad.');

        foreach ([
            fn () => $this->news(now()),
            fn () => $championship->forceFill(['published_at' => now()])->save(),
            fn () => $category->forceFill(['published_at' => now()])->save(),
            fn () => CategoryOfficialResult::factory()->create(['category_id' => $category->id, 'officialized_at' => now()]),
            fn () => CategoryOfficialResult::factory()->cup()->create(['category_id' => $category->id, 'officialized_at' => now()]),
        ] as $publish) {
            $this->travel(1)->minutes();
            $publish();
            $this->assertTrue($this->hasNew());
            $this->consult();
            $this->assertFalse($this->hasNew());
        }
    }

    public function test_a_scheduled_article_turns_it_on_at_its_time(): void
    {
        $this->news('2026-10-01 09:00:00');
        $this->news('2026-10-01 12:00:00');
        $this->consult();
        $this->assertSame('2026-10-01 09:00:00', $this->references()[0][1]);
        $this->travelTo('2026-10-01 11:59:59');
        $this->assertFalse($this->hasNew());
        $this->travelTo('2026-10-01 12:00:00');
        $this->assertTrue($this->hasNew());
    }

    public function test_hidden_updates_do_not_count_and_an_already_consulted_date_never_comes_back(): void
    {
        $season = Season::factory()->publiclyVisible()->create();
        $championship = Championship::factory()->publiclyVisible()->create(['season_id' => $season->id, 'published_at' => now()]);
        $category = Category::factory()->publiclyVisible()->create(['championship_id' => $championship->id]);
        $this->assertTrue($this->hasNew());
        $season->forceFill(['is_public' => false])->save();
        $this->assertFalse($this->hasNew());
        $season->forceFill(['is_public' => true])->save();
        $this->consult();

        // Same original date once republished (ADR-066).
        foreach ([false, true] as $visible) {
            $championship->forceFill(['is_public' => $visible])->save();
            $this->assertFalse($this->hasNew());
        }

        // A reopened result disappears; making it official again is a later event.
        $this->travel(1)->minutes();
        $result = CategoryOfficialResult::factory()->create(['category_id' => $category->id, 'officialized_at' => now()]);
        $this->assertTrue($this->hasNew());
        $result->forceFill(['status' => 'reopened', 'reopened_at' => now(), 'reopened_by_name_snapshot' => 'A', 'reopen_reason' => 'B'])->save();
        $this->assertFalse($this->hasNew());
        $this->travel(1)->minutes();
        CategoryOfficialResult::factory()->create(['category_id' => $category->id, 'version' => 2, 'officialized_at' => now()]);
        $this->assertTrue($this->hasNew());
    }

    public function test_only_the_loaded_content_is_confirmed_and_the_reference_never_goes_back(): void
    {
        $this->news('2026-10-01 09:00:00');
        $loaded = $this->newest();
        $this->news('2026-10-01 09:00:01');
        $later = $this->newest();
        // Published between the load and the confirmation.
        $this->confirm($loaded)->assertJsonPath('data.has_new_club_updates', true);
        $this->confirm($later)->assertJsonPath('data.has_new_club_updates', false);
        foreach ([$loaded, $later] as $repeated) {
            $this->confirm($repeated)->assertJsonPath('data.has_new_club_updates', false);
        }
        $this->assertSame([[$this->user->id, '2026-10-01 09:00:01']], $this->references());

        // A date in the future cannot silence what is still to come.
        $this->confirm('2999-01-01T00:00:00.000000Z')->assertOk();
        $this->assertSame(self::NOW, $this->references()[0][1]);

        // Tie: the reference includes its whole second.
        $this->news(self::NOW);
        $this->assertFalse($this->hasNew());
    }

    public function test_concurrent_confirmations_keep_the_latest_reference_in_any_order(): void
    {
        [$older, $newer] = ['2026-09-01 10:00:00', '2026-09-01 10:00:01'];
        foreach ([[$older, $newer], [$newer, $older]] as [$waiting, $committed]) {
            $account = User::factory()->create(['active' => true]);
            $this->raceFor('users', $account->id, ['seen' => $waiting, 'user' => $account->id], 1,
                fn () => app(ClubUpdateViewService::class)->markSeen($account, CarbonImmutable::parse($committed, 'UTC')));
            $this->assertSame($newer, DB::table('club_update_views')->where('user_id', $account->id)->value('seen_at'));
        }
    }

    public function test_the_reference_is_independent_of_personal_notifications_and_other_accounts(): void
    {
        $this->news('2026-10-01 09:00:00');
        $other = User::factory()->create(['active' => true]);
        DB::table('notifications')->insert(['id' => '00000000-0000-5000-8000-000000000001', 'type' => 'match.postponed', 'notifiable_type' => $this->user->getMorphClass(),
            'notifiable_id' => $this->user->id, 'data' => '{}', 'created_at' => now(), 'updated_at' => now()]);

        // An account in the payload is ignored.
        $this->actingAs($this->user)->postJson('/api/v1/updates/seen', ['until' => $this->newest(), 'user_id' => $other->id])->assertOk();
        $this->assertSame([$this->user->id], DB::table('club_update_views')->pluck('user_id')->all());
        $this->getJson('/api/v1/me/notifications/unread-count')->assertExactJson(['message' => null, 'data' => ['unread_count' => 1, 'has_new_club_updates' => false]]);

        $this->travel(1)->minutes();
        $this->news(now());
        $this->postJson('/api/v1/me/notifications/read-all', ['until' => '2026-12-31T00:00:00.000000Z'])->assertExactJson(['message' => null, 'data' => ['unread_count' => 0]]);
        $this->getJson('/api/v1/me/notifications/unread-count')->assertExactJson(['message' => null, 'data' => ['unread_count' => 0, 'has_new_club_updates' => true]]);
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_the_indicator_does_not_load_the_updates_and_its_cost_is_bounded(): void
    {
        $this->news(now()->subDay());
        $this->consult();
        foreach (range(1, 25) as $minute) {
            $this->news(now()->subDay()->subMinutes($minute));
        }
        $this->actingAs($this->user);
        DB::enableQueryLog();
        $this->getJson('/api/v1/me/notifications/unread-count')->assertJsonPath('data.has_new_club_updates', false);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        // Personal count, reference and, at worst, one existence check per source.
        $this->assertCount(6, $queries);
        $this->assertCount(4, array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select exists(')));
    }

    public function test_deleting_an_account_deletes_only_its_reference_even_with_a_confirmation_waiting(): void
    {
        $this->news('2026-10-01 09:00:00');
        $other = User::factory()->create(['active' => true]);
        $this->consult($this->user);
        $this->consult($other);
        app(ProfilePhotoService::class)->deleteUser($this->user);
        $this->assertSame([$other->id], DB::table('club_update_views')->pluck('user_id')->all());

        $this->raceFor('users', $other->id, ['seen' => self::NOW, 'user' => $other->id], 1, fn () => $other->delete());
        $this->assertDatabaseCount('club_update_views', 0);
    }

    public function test_the_migration_is_additive_dates_nobody_and_can_be_applied_again(): void
    {
        $this->assertSame('galotxas_testing', DB::connection()->getDatabaseName());
        $migration = require database_path('migrations/2026_12_27_000002_create_club_update_views_table.php');
        $before = (array) DB::table('users')->where('id', $this->user->id)->sole();
        try {
            foreach ([1, 2] as $application) {
                $migration->down();
                $this->assertFalse(Schema::hasTable('club_update_views'));
                $migration->up();
                $this->assertDatabaseCount('club_update_views', 0);
                $this->consultAt('2026-10-01 09:00:00');
                $this->assertSame($before, (array) DB::table('users')->where('id', $this->user->id)->sole());
            }
        } finally {
            if (! Schema::hasTable('club_update_views')) {
                $migration->up();
            }
        }
    }

    private function news(mixed $publishedAt): void
    {
        NewsArticle::factory()->create(['status' => 'published', 'published_at' => $publishedAt]);
    }

    private function hasNew(?User $user = null): bool
    {
        return $this->actingAs($user ?? $this->user)->getJson('/api/v1/me/notifications/unread-count')->assertOk()->json('data.has_new_club_updates');
    }

    private function newest(?User $user = null): string
    {
        return $this->actingAs($user ?? $this->user)->getJson('/api/v1/updates')->assertOk()->json('data.0.occurred_at');
    }

    private function confirm(string $until, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->user)->postJson('/api/v1/updates/seen', ['until' => $until]);
    }

    private function consult(?User $user = null): TestResponse
    {
        return $this->confirm($this->newest($user), $user)->assertOk();
    }

    private function consultAt(string $until): void
    {
        app(ClubUpdateViewService::class)->markSeen($this->user, CarbonImmutable::parse($until, 'UTC'));
    }

    /** @return list<array{int, string}> */
    private function references(): array
    {
        return DB::table('club_update_views')->orderBy('user_id')->get()->map(fn ($row): array => [$row->user_id, $row->seen_at])->all();
    }
}
