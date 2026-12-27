<?php

namespace Tests\Feature;

use App\Enums\NotificationType;
use App\Models\CategoryEntry;
use App\Models\Championship;
use App\Models\ChampionshipRegistrationRequest;
use App\Models\GameMatch;
use App\Models\Player;
use App\Models\Round;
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

    public function test_a_registration_belongs_to_whoever_requested_it(): void
    {
        [$mine, $foreign] = Player::factory()->count(2)->create();
        $requests = array_map(fn (Player $player) => ChampionshipRegistrationRequest::query()->create(['championship_id' => Championship::factory()->privatelyVisible()->create()->id,
            'user_id' => $player->user_id, 'player_id' => $player->id, 'status' => 'approved', 'payment_status' => 'pending', 'comment' => 'Comentario privado']), [$mine, $foreign]);
        foreach ($requests as $i => $request) {
            $this->deliver($mine->user, "evento-{$i}", 0, ['registration_request_id' => $request->id], NotificationType::REGISTRATION_APPROVED);
        }
        $items = $this->itemsOf($mine->user);
        $this->assertSame([
            'context' => ['registration' => ['championship_name' => $requests[0]->championship->name]],
            'target' => ['type' => 'championship_registration', 'id' => $requests[0]->id],
        ], $items[0]);
        $this->assertSame(['context' => null, 'target' => null], $items[1]);
    }

    public function test_a_withdrawal_names_the_participant_only_in_a_public_category(): void
    {
        $f = $this->writerFixture();
        $f['players'][0]->update(['nickname' => 'Alias retirado', 'birth_date' => '1990-01-01']);
        $this->withdraw($this->withdrawalPayload($f));
        [$withdrawn, $member] = [$f['players'][0]->user, $f['players'][2]->user];
        $names = ['category_name' => $f['category']->name, 'championship_name' => $f['category']->championship->name];
        $private = fn (bool $own): array => ['context' => ['withdrawal' => ['own' => $own, 'participant_name' => null, ...$names]], 'target' => null];
        $public = fn (bool $own, string $name): array => ['context' => ['withdrawal' => ['own' => $own, 'participant_name' => $name, ...$names]],
            'target' => ['type' => 'category', 'id' => $f['category']->id]];

        $this->assertFalse($f['category']->isEffectivelyPublic());
        $this->assertSame([$private(false)], $this->itemsOf($member));
        $this->assertSame([$private(true)], $this->itemsOf($withdrawn));
        $this->assertStringNotContainsString('Alias retirado', $this->getJson(self::URL)->getContent());

        // Visibility and identity rules are the current ones, and the reason never appears.
        foreach ([$f['category'], $f['category']->championship, $f['category']->championship->season] as $model) {
            $model->forceFill(['is_public' => true])->save();
        }
        $this->assertSame([$public(false, 'Alias retirado')], $this->itemsOf($member));
        $f['players'][0]->update(['birth_date' => now()->subYears(12)]);
        $this->assertSame([$public(false, 'Participante')], $this->itemsOf($member));
        $this->assertSame([$public(true, 'Participante')], $this->itemsOf($withdrawn));
        $this->assertStringNotContainsString('Abandono comunicado', $this->getJson(self::URL)->getContent());

        // Somebody who is no longer in the category learns nothing.
        CategoryEntry::query()->whereKey($f['entries'][2]->id)->update(['player_id' => Player::factory()->create()->id]);
        $this->assertSame([['context' => null, 'target' => null]], $this->itemsOf($member));
    }

    public function test_calendar_and_cup_contexts_follow_the_current_fixtures(): void
    {
        $f = $this->writerFixture('doubles');
        $user = $f['entries'][0]->fresh()->team->players->firstWhere('id', '!=', $f['players'][0]->id)->user;
        $category = $f['category'];
        $this->deliver($user, 'calendario', 0, ['category_id' => $category->id], NotificationType::LEAGUE_CALENDAR_AVAILABLE);
        $this->deliver($user, 'final', 0, ['category_id' => $category->id, 'stage' => 'final'], NotificationType::CUP_PHASE_QUALIFIED);
        $names = ['category_name' => $category->name, 'championship_name' => $category->championship->name];
        $calendar = ['context' => ['calendar' => $names], 'target' => ['type' => 'category_calendar', 'id' => $category->id]];
        $hidden = ['context' => null, 'target' => null];
        $this->assertSame([$calendar, $hidden], $this->itemsOf($user));

        $rounds = array_map(fn (string $stage) => Round::factory()->create(['category_id' => $category->id, 'type' => 'cup', 'phase' => 'cup', 'stage' => $stage])->id, ['final', 'third_place']);
        $drawn = fn (int $round) => GameMatch::factory()->create(['round_id' => $round, 'home_entry_id' => $f['entries'][0]->id,
            'away_entry_id' => $f['entries'][1]->id, 'scheduled_date' => '2027-09-10 19:00:00']);
        $drawn($rounds[1]);
        $this->assertSame([$calendar, $hidden], $this->itemsOf($user));
        $drawn($rounds[0])->delete();
        $final = $drawn($rounds[0]);
        $this->assertSame([$calendar, [
            'context' => ['cup' => ['stage' => 'final'], 'match' => ['scheduled_date' => '2027-09-10T19:00:00+02:00',
                'home_name' => $f['entries'][0]->team->name, 'away_name' => $f['entries'][1]->team->name, ...$names]],
            'target' => ['type' => 'match', 'id' => $final->id],
        ]], $this->itemsOf($user));

        // Members who are not drawn, and calendars no longer offered in the personal area.
        $other = $f['players'][2]->user;
        $this->deliver($other, 'calendario', 0, ['category_id' => $category->id], NotificationType::LEAGUE_CALENDAR_AVAILABLE);
        $this->deliver($other, 'final', 0, ['category_id' => $category->id, 'stage' => 'final'], NotificationType::CUP_PHASE_QUALIFIED);
        $this->assertSame([$hidden, $hidden], $this->itemsOf($other));
        $category->forceFill(['archived_at' => now()])->save();
        $this->assertSame($hidden, $this->itemsOf($user)[0]);
    }

    public function test_every_kind_together_keeps_a_constant_number_of_queries(): void
    {
        $queries = [];
        foreach ([1, 3] as $count) {
            $user = User::factory()->create(['active' => true]);
            $player = Player::factory()->create(['user_id' => $user->id]);
            for ($i = 0; $i < $count; $i++) {
                $f = $this->writerFixture(withMatch: false);
                $league = Round::factory()->create(['category_id' => $f['category']->id, 'type' => 'league', 'phase' => 'league', 'stage' => 'matchday']);
                $f['match'] = GameMatch::factory()->create(['round_id' => $league->id, 'home_entry_id' => $f['entries'][0]->id, 'away_entry_id' => $f['entries'][1]->id]);
                CategoryEntry::query()->whereKey($f['entries'][1]->id)->update(['player_id' => $player->id]);
                $cup = Round::factory()->create(['category_id' => $f['category']->id, 'type' => 'cup', 'phase' => 'cup', 'stage' => 'final']);
                GameMatch::factory()->create(['round_id' => $cup->id, 'home_entry_id' => $f['entries'][0]->id, 'away_entry_id' => $f['entries'][1]->id]);
                $request = ChampionshipRegistrationRequest::query()->create(['championship_id' => $f['category']->championship_id, 'user_id' => $user->id,
                    'player_id' => $player->id, 'status' => 'approved', 'payment_status' => 'pending']);
                $withdrawal = DB::table('category_entry_withdrawals')->insertGetId(['category_entry_id' => $f['entries'][0]->id, 'actor_user_id' => $f['admin']->id,
                    'reason' => 'Motivo', 'confirmed_digest' => str_repeat('a', 64), 'withdrawn_at' => now()]);
                $category = $f['category']->id;
                foreach ([[['match_id' => $f['match']->id], NotificationType::MATCH_CANCELLED], [['registration_request_id' => $request->id], NotificationType::REGISTRATION_REJECTED],
                    [['withdrawal_id' => $withdrawal], NotificationType::LEAGUE_ENTRY_WITHDRAWN], [['category_id' => $category], NotificationType::LEAGUE_CALENDAR_AVAILABLE],
                    [['category_id' => $category, 'stage' => 'final'], NotificationType::CUP_PHASE_QUALIFIED]] as $k => [$data, $type]) {
                    $this->deliver($user, "{$i}-{$k}", 0, $data, $type);
                }
            }
            $this->actingAs($user->fresh());
            $queries[] = $this->queriesOf(function () use ($count): void {
                $response = $this->getJson(self::URL)->assertOk()->assertJsonCount($count * 5, 'data');
                $this->assertNotContains(null, $response->json('data.*.context'));
            });
        }
        $this->assertSame($queries[0], $queries[1]);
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

        $this->getJson(self::URL.'/unread-count')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['message' => null, 'data' => ['unread_count' => 1, 'has_new_club_updates' => false]]);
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

    private function deliver(User $user, string $event, int $matchId, array $extra = [], NotificationType $type = NotificationType::MATCH_RESULT_RECORDED): void
    {
        app(NotificationDispatcher::class)->afterCommit($type, $event, $matchId === 0 ? $extra : ['match_id' => $matchId, ...$extra], fn () => [$user->id]);
    }

    /** @return list<array{context: ?array, target: ?array}> oldest first */
    private function itemsOf(User $user): array
    {
        return collect($this->actingAs($user->fresh())->getJson(self::URL)->assertOk()->json('data'))->reverse()
            ->map(fn (array $item): array => ['context' => $item['context'], 'target' => $item['target']])->values()->all();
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
