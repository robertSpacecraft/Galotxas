<?php

namespace Tests\Feature;

use App\Enums\NotificationType;
use App\Models\CategoryEntry;
use App\Models\GameMatch;
use App\Models\Player;
use App\Models\User;
use App\Notifications\InternalNotification;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\TestCase;

/** 6.D.3-a: personal API, isolation and read state. */
class MyNotificationsApiTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesWithdrawalWriterFixtures;
    use DatabaseTruncation;

    private const URL = '/api/v1/me/notifications';

    public static function endpoints(): array
    {
        $id = '00000000-0000-5000-8000-000000000001';

        return ['list' => ['GET', self::URL], 'count' => ['GET', self::URL.'/unread-count'],
            'read' => ['PATCH', self::URL."/{$id}/read"], 'read all' => ['POST', self::URL.'/read-all']];
    }

    #[DataProvider('endpoints')]
    public function test_every_endpoint_requires_an_active_account(string $method, string $url): void
    {
        $this->json($method, $url)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['active' => false]))->json($method, $url)->assertForbidden();
    }

    public function test_the_listing_publishes_a_controlled_projection(): void
    {
        $f = $this->writerFixture();
        $user = $f['players'][1]->user;
        // A minor without authorization keeps the neutral label.
        $f['players'][0]->update(['birth_date' => now()->subYears(12), 'nickname' => 'Alias privado']);
        $f['players'][1]->update(['birth_date' => now()->subYears(30), 'nickname' => 'Mi alias']);
        $this->deliver($user, 'evento', $f['match']->id, ['resolution_status' => 'cancelled']);
        $row = DB::table('notifications')->sole();

        $response = $this->actingAs($user)->getJson(self::URL)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $response->assertExactJson([
            'message' => null,
            'data' => [[
                'id' => $row->id,
                'type' => 'match.result_recorded',
                'created_at' => str_replace(' ', 'T', $row->created_at).'Z',
                'read_at' => null,
                'context' => [
                    'match' => [
                        'scheduled_date' => '2027-07-02T17:00:00+02:00',
                        'home_name' => 'Participante',
                        'away_name' => 'Mi alias',
                        'category_name' => $f['category']->name,
                        'championship_name' => $f['category']->championship->name,
                    ],
                    'resolution_status' => 'cancelled',
                ],
                'target' => ['type' => 'match', 'id' => $f['match']->id],
            ]],
            'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 20, 'total' => 1, 'has_more' => false],
        ]);
        $this->assertStringNotContainsString('Alias privado', $response->getContent());
    }

    public function test_unavailable_resources_keep_a_generic_notification(): void
    {
        $f = $this->writerFixture();
        $user = $f['players'][1]->user;
        $this->deliver($user, 'disponible', $f['match']->id);
        $this->deliver($user, 'inexistente', 999999);
        $this->deliver($user, 'ajeno', GameMatch::factory()->create(['round_id' => $f['match']->round_id,
            'home_entry_id' => $f['entries'][2]->id, 'away_entry_id' => $f['entries'][3]->id])->id);
        $this->deliver($user, 'corrupto', $f['match']->id);
        DB::table('notifications')->where('id', $this->idOf($user, 'corrupto'))->update(['data' => '{"version":99,"match_id":'.$f['match']->id.'}']);

        $items = collect($this->actingAs($user)->getJson(self::URL)->assertOk()->json('data'))->keyBy('id');
        $this->assertCount(4, $items);
        foreach (['disponible' => true, 'inexistente' => false, 'ajeno' => false, 'corrupto' => false] as $event => $available) {
            $item = $items[$this->idOf($user, $event)];
            $this->assertSame([$available, $available], [$item['context'] !== null, $item['target'] !== null], $event);
        }

        // The permission is the current one: another player takes the place.
        CategoryEntry::query()->whereKey($f['entries'][1]->id)->update(['player_id' => Player::factory()->create()->id]);
        $this->getJson(self::URL)->assertJsonPath('meta.total', 4)->assertJsonMissing(['type' => 'match']);
    }

    public function test_pages_are_stable_and_do_not_add_queries_per_item(): void
    {
        $f = $this->writerFixture('doubles');
        $user = $f['players'][0]->user;
        $this->assertSame(0, $this->actingAs($user)->getJson(self::URL)->assertOk()->json('meta.total'));
        $this->deliver($user, 'evento-0', $f['match']->id);
        $queries = $this->queriesOf(fn () => $this->getJson(self::URL)->assertOk());
        for ($i = 1; $i < 23; $i++) {
            $match = GameMatch::factory()->create(['round_id' => $f['match']->round_id,
                'home_entry_id' => $f['entries'][0]->id, 'away_entry_id' => $f['entries'][1 + $i % 3]->id]);
            $this->deliver($user, "evento-{$i}", $match->id);
        }
        // Identical instants: only the id can break the tie.
        DB::table('notifications')->update(['created_at' => '2027-01-01 10:00:00.123456']);
        $expected = DB::table('notifications')->orderByDesc('id')->pluck('id')->all();

        $this->assertSame($queries, $this->queriesOf(fn () => $this->getJson(self::URL)->assertOk()));
        $first = $this->getJson(self::URL)->assertJsonPath('meta.has_more', true)->assertJsonPath('meta.last_page', 2)->json('data.*.id');
        $second = $this->getJson(self::URL.'?page=2')->assertJsonPath('meta.has_more', false)->json('data.*.id');
        $this->assertCount(20, $first);
        $this->assertSame($expected, [...$first, ...$second]);
    }

    public function test_accounts_are_isolated_and_marking_as_read_is_idempotent(): void
    {
        $f = $this->writerFixture();
        [$user, $other] = [$f['players'][0]->user, $f['players'][1]->user];
        $this->deliver($user, 'evento', $f['match']->id);
        $this->deliver($other, 'evento', $f['match']->id);
        $own = $this->idOf($user, 'evento');
        $foreign = $this->idOf($other, 'evento');

        $this->actingAs($user)->getJson(self::URL)->assertJsonPath('data.*.id', [$own]);
        $missing = $this->patchJson(self::URL.'/'.Str::uuid().'/read')->assertNotFound();
        $denied = $this->patchJson(self::URL."/{$foreign}/read")->assertNotFound();
        $this->assertSame($missing->getContent(), $denied->getContent());
        $this->assertSame($missing->getContent(), $this->patchJson(self::URL.'/no-es-un-uuid/read')->assertNotFound()->getContent());
        $this->assertNull(DB::table('notifications')->where('id', $foreign)->value('read_at'));

        $this->getJson(self::URL.'/unread-count')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['message' => null, 'data' => ['unread_count' => 1]]);
        $read = $this->patchJson(self::URL."/{$own}/read")->assertOk()->assertJsonPath('data.target.id', $f['match']->id)->json('data.read_at');
        $this->assertNotNull($read);
        $this->travel(1)->hours();
        $this->patchJson(self::URL."/{$own}/read")->assertOk()->assertJsonPath('data.read_at', $read);
        $this->getJson(self::URL.'/unread-count')->assertJsonPath('data.unread_count', 0);
        $this->actingAs($other)->getJson(self::URL.'/unread-count')->assertJsonPath('data.unread_count', 1);
    }

    public function test_read_all_respects_the_exact_limit_and_other_accounts(): void
    {
        $f = $this->writerFixture();
        [$user, $other] = [$f['players'][0]->user, $f['players'][1]->user];
        foreach (['vieja', 'vista', 'nueva'] as $event) {
            $this->deliver($user, $event, $f['match']->id);
        }
        $this->deliver($other, 'vieja', $f['match']->id);
        // Same second: only the microsecond separates seen from unseen.
        foreach (['vieja' => '10:00:00.000001', 'vista' => '10:00:00.123456', 'nueva' => '10:00:00.123457'] as $event => $time) {
            DB::table('notifications')->whereIn('id', [$this->idOf($user, $event), $this->idOf($other, $event)])->update(['created_at' => "2027-01-01 {$time}"]);
        }

        $until = $this->actingAs($user)->getJson(self::URL)->json('data.1.created_at');
        $this->assertSame('2027-01-01T10:00:00.123456Z', $until);
        for ($i = 0; $i < 2; $i++) {
            $this->postJson(self::URL.'/read-all', ['until' => $until])->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['message' => null, 'data' => ['unread_count' => 1]]);
        }
        $this->assertSame([$this->idOf($user, 'nueva')], $user->unreadNotifications()->pluck('id')->all());
        $this->assertSame(1, $other->unreadNotifications()->count());

        foreach ([null, '', 'ayer', '2027-01-01', '2027-01-01T10:00:00.123Z', '2027-01-01T10:00:00.123456+01:00', '2027-02-31T10:00:00.123456Z', ['x']] as $invalid) {
            $this->postJson(self::URL.'/read-all', ['until' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('until');
        }
        $this->assertSame(1, $user->unreadNotifications()->count());
    }

    public function test_deliveries_keep_microseconds_and_order(): void
    {
        $user = User::factory()->create(['active' => true]);
        for ($i = 0; $i < 5; $i++) {
            $this->deliver($user, "evento-{$i}", 1);
        }
        $expected = array_map(fn ($i) => $this->idOf($user, "evento-{$i}"), [4, 3, 2, 1, 0]);
        $this->assertSame($expected, $this->actingAs($user)->getJson(self::URL)->json('data.*.id'));
        $this->assertSame(5, DB::table('notifications')->distinct()->count('created_at'));
    }

    public function test_writes_are_rate_limited_per_account_and_reads_are_not(): void
    {
        $this->app['cache']->flush();
        [$user, $other] = User::factory()->count(2)->create(['active' => true]);
        $url = self::URL.'/'.Str::uuid().'/read';
        $this->actingAs($user);
        for ($i = 0; $i < 60; $i++) {
            $this->patchJson($url)->assertNotFound();
        }
        $this->patchJson($url)->assertTooManyRequests()->assertJsonPath('data', null);
        $this->getJson(self::URL.'/unread-count')->assertOk();
        $this->actingAs($other)->patchJson($url)->assertNotFound();
    }

    private function deliver(User $user, string $event, int $matchId, array $extra = []): void
    {
        app(NotificationDispatcher::class)->afterCommit(NotificationType::MATCH_RESULT_RECORDED, $event, ['match_id' => $matchId, ...$extra], fn () => [$user->id]);
    }

    private function idOf(User $user, string $event): string
    {
        return InternalNotification::idFor($event, $user->id);
    }

    private function queriesOf(callable $request): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
