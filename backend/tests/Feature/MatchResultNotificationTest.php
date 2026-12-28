<?php

namespace Tests\Feature;

use App\Models\GameMatch;
use App\Models\Player;
use App\Models\User;
use App\Notifications\InternalNotification;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use App\Services\ProfilePhotoService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\AssertsNotifications;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\LegacyResultFlow;
use Tests\TestCase;

/** 6.D.3-a: generation, recipients and guarantees. Truncation keeps every commit real. */
class MatchResultNotificationTest extends TestCase
{
    use AssertsNotifications;
    use CleansTruncatedDatabase;
    use CreatesWithdrawalWriterFixtures;
    use DatabaseTruncation;

    private const RECORDED = 'match.result_recorded';

    private const DISPUTED = 'match.result_disputed';

    private const RESOLVED = 'match.dispute_resolved';

    public static function types(): array
    {
        return ['singles' => ['singles'], 'doubles' => ['doubles']];
    }

    #[DataProvider('types')]
    public function test_result_dispute_and_resolution_notify_everyone_but_the_actor(string $type): void
    {
        $f = $this->writerFixture($type);
        [$author, $rival] = [$f['players'][0]->user, $f['players'][1]->user];
        $all = $this->participants($f);
        $this->assertCount($type === 'singles' ? 2 : 4, $all);

        $this->reports()->submitReport($f['match'], $author, ...$this->score($type), confirmed: true);
        $this->assertDelivered([self::RECORDED => array_diff($all, [$author->id])]);

        $this->reports()->disputeResult($f['match'], $rival, ...array_reverse($this->score($type)));
        $this->assertDelivered([self::RECORDED => array_diff($all, [$author->id]), self::DISPUTED => array_diff($all, [$rival->id])]);

        app(MatchResultService::class)->resolveConflict($f['match'], ...[...$this->score($type), $f['admin'], AdministrativeMatchPrecondition::for($f['match'])]);
        $this->assertDelivered([self::RECORDED => array_diff($all, [$author->id]), self::DISPUTED => array_diff($all, [$rival->id]), self::RESOLVED => $all]);

        // The identity is the journal's own operation_id and the payload is minimal.
        $operations = DB::table('game_match_result_revisions')->orderBy('revision_sequence')->pluck('operation_id', 'event_kind');
        foreach (['report_submitted' => self::RECORDED, 'reports_disagreed' => self::DISPUTED, 'conflict_resolved' => self::RESOLVED] as $event => $name) {
            foreach (DB::table('notifications')->where('type', $name)->get() as $row) {
                $this->assertSame(InternalNotification::idFor($operations[$event], (int) $row->notifiable_id), $row->id);
                $this->assertSame(['version' => 1, 'match_id' => $f['match']->id, ...($name === self::RESOLVED ? ['resolution_status' => 'validated'] : [])],
                    json_decode($row->data, true));
                $this->assertSame(User::class, $row->notifiable_type);
                $this->assertNull($row->read_at);
            }
        }
    }

    public static function administrativeResolutions(): array
    {
        return ['validated' => ['validated', 10, 3], 'provisional' => ['submitted', 10, 3], 'reopened' => ['scheduled', null, null],
            'postponed' => ['postponed', null, null], 'cancelled' => ['cancelled', null, null]];
    }

    #[DataProvider('administrativeResolutions')]
    public function test_the_match_editor_reports_the_state_it_really_left(string $status, ?int $home, ?int $away): void
    {
        $f = $this->disputed();
        $this->edit($f, 'under_review', date: '2027-07-05 17:00:00');
        $this->assertDatabaseCount('notifications', 0);

        $this->edit($f, $status, $home, $away);
        $this->assertDelivered([self::RESOLVED => $this->participants($f)]);
        $this->assertSame([$status], DB::table('notifications')->pluck('data')->map(fn ($data) => json_decode($data, true)['resolution_status'])->unique()->all());
    }

    #[DataProvider('types')]
    public function test_postponing_and_cancelling_notify_only_the_effective_transition(string $type): void
    {
        $f = $this->writerFixture($type);
        $all = $this->participants($f);
        $this->edit($f, 'postponed');
        $this->assertDelivered(['match.postponed' => $all]);
        // Same state again, also with another date.
        $this->edit($f, 'postponed');
        $this->edit($f, 'postponed', date: '2027-07-05 17:00:00');
        $this->assertDelivered(['match.postponed' => $all]);

        $this->edit($f, 'cancelled');
        $this->assertDelivered(['match.postponed' => $all, 'match.cancelled' => $all]);
        $operation = DB::table('game_match_result_revisions')->orderByDesc('revision_sequence')->value('operation_id');
        $row = DB::table('notifications')->where('type', 'match.cancelled')->where('notifiable_id', $all[0])->sole();
        $this->assertSame(InternalNotification::idFor($operation, $all[0]), $row->id);
        $this->assertSame(['version' => 1, 'match_id' => $f['match']->id], json_decode($row->data, true));

        // Postponing again after rescheduling is a new event.
        $this->edit($f, 'scheduled');
        $this->edit($f, 'postponed');
        $this->assertDelivered(['match.postponed' => [...$all, ...$all], 'match.cancelled' => $all]);
    }

    public function test_events_out_of_scope_do_not_notify(): void
    {
        $f = $this->writerFixture();
        $this->edit($f, 'scheduled', date: '2027-07-05 17:00:00');
        $this->edit($f, 'validated', 10, 3);
        $this->edit($f, 'validated', 10, 4);
        $this->edit($f, 'submitted', 10, 4);
        $this->edit($f, 'scheduled');
        $this->assertDatabaseCount('notifications', 0);
    }

    #[DataProvider('legacyAnswers')]
    public function test_the_former_flow_notifies_its_real_outcome(int $home, int $away, string $type): void
    {
        $f = $this->writerFixture('doubles');
        LegacyResultFlow::pending($f['match'], $f['players'][0]->user, 12, 3);
        $this->reports()->submitReport($f['match'], $f['players'][1]->user, $home, $away);
        $this->assertDelivered([$type => array_diff($this->participants($f), [$f['players'][1]->user_id])]);
    }

    public static function legacyAnswers(): array
    {
        return ['agreement' => [12, 3, self::RECORDED], 'disagreement' => [3, 12, self::DISPUTED]];
    }

    public function test_inactive_accounts_and_an_administrator_who_plays_are_not_notified(): void
    {
        $f = $this->disputed('doubles');
        $all = $this->participants($f);
        User::query()->whereKey($all[0])->update(['active' => false]);
        // An inactive player with an active account still takes part.
        Player::query()->where('user_id', $all[2])->update(['active' => false]);
        $playing = User::query()->findOrFail($all[1]);
        $playing->forceFill(['role' => 'admin'])->save();

        app(MatchResultService::class)->resolveConflict($f['match'], 12, 3, $playing, AdministrativeMatchPrecondition::for($f['match']));
        $this->assertDelivered([self::RESOLVED => [$all[2], $all[3]]]);
    }

    public function test_rejected_and_reverted_operations_do_not_notify(): void
    {
        $f = $this->writerFixture();
        [$author, $rival] = [$f['players'][0]->user, $f['players'][1]->user];
        $this->assertThrows(fn () => $this->reports()->submitReport($f['match'], $author, 10, 10, confirmed: true), InvalidArgumentException::class);
        $this->assertThrows(fn () => $this->reports()->disputeResult($f['match'], $rival, 3, 10), InvalidArgumentException::class);
        $this->assertDatabaseCount('notifications', 0);

        // The outer owner decides: nothing exists before its commit nor after its rollback.
        $this->assertThrows(function () use ($f, $author): void {
            DB::transaction(function () use ($f, $author): void {
                $this->reports()->submitReport($f['match'], $author, 10, 3, confirmed: true);
                $this->assertDatabaseCount('notifications', 0);
                throw new RuntimeException('Reversión exterior.');
            });
        }, RuntimeException::class);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame('scheduled', $f['match']->fresh()->status->value);

        DB::transaction(function () use ($f, $author): void {
            $this->reports()->submitReport($f['match'], $author, 10, 3, confirmed: true);
            $this->assertDatabaseCount('notifications', 0);
        });
        $this->assertDelivered([self::RECORDED => [$rival->id]]);

        // Same score and repeated operations change nothing.
        $this->assertThrows(fn () => $this->reports()->disputeResult($f['match'], $rival, 10, 3), InvalidArgumentException::class);
        $this->assertThrows(fn () => $this->reports()->submitReport($f['match'], $author, 10, 3, confirmed: true), InvalidArgumentException::class);
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_a_persistence_failure_never_reaches_the_confirmed_operation(): void
    {
        $f = $this->writerFixture();
        Log::spy();
        Schema::rename('notifications', 'notifications_unavailable');
        try {
            $this->actingAs($f['players'][0]->user)
                ->postJson("/api/v1/matches/{$f['match']->id}/submit-result", ['home_score' => 10, 'away_score' => 3, 'confirmed' => true])
                ->assertOk()->assertJsonPath('data.match.status', 'validated');
        } finally {
            Schema::rename('notifications_unavailable', 'notifications');
        }

        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame('validated', $f['match']->fresh()->status->value);
        $operation = DB::table('game_match_result_revisions')->sole()->operation_id;
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => array_keys($context) === ['type', 'event_id', 'exception', 'driver_code']
            && $context['type'] === self::RECORDED && $context['event_id'] === $operation && $context['driver_code'] === 1146);

        // The next operation is not affected.
        $this->reports()->disputeResult($f['match'], $f['players'][1]->user, 3, 10);
        $this->assertDelivered([self::DISPUTED => [$f['players'][0]->user_id]]);
    }

    public function test_one_failing_recipient_or_logger_does_not_stop_the_others(): void
    {
        $f = $this->writerFixture('doubles');
        [$failing, $second, $third] = array_values(array_diff($this->participants($f), [$f['players'][0]->user_id]));
        DB::unprepared("CREATE TRIGGER notifications_test_failure BEFORE INSERT ON notifications FOR EACH ROW
            BEGIN IF NEW.notifiable_id = {$failing} THEN SIGNAL SQLSTATE '45000'; END IF; END");
        Log::shouldReceive('error')->once()->andThrow(new RuntimeException('Log no disponible.'));
        try {
            $this->reports()->submitReport($f['match'], $f['players'][0]->user, 12, 3, confirmed: true);
        } finally {
            DB::unprepared('DROP TRIGGER notifications_test_failure');
        }
        $this->assertDelivered([self::RECORDED => [$second, $third]]);
    }

    public function test_only_the_identity_collision_counts_as_already_delivered(): void
    {
        [$user, $other] = User::factory()->count(2)->create(['active' => true]);
        $this->deliver('evento', $user->id);
        $row = (array) DB::table('notifications')->sole();
        Log::spy();
        $this->deliver('evento', $user->id);
        $this->assertSame($row, (array) DB::table('notifications')->sole());
        Log::shouldNotHaveReceived('error');

        // The same id owned by somebody else is a real integrity error.
        DB::table('notifications')->update(['notifiable_id' => $other->id]);
        $this->deliver('evento', $user->id);
        Log::shouldHaveReceived('error')->once();
        $this->assertNotSame(InternalNotification::idFor('evento', $user->id), InternalNotification::idFor('evento', $other->id));
        $this->assertNotSame(InternalNotification::idFor('evento', $user->id), InternalNotification::idFor('otro', $user->id));
    }

    public function test_concurrent_deliveries_of_the_same_event_store_one_notification(): void
    {
        $user = User::factory()->create(['active' => true]);
        $this->raceFor('users', $user->id, ['event' => 'carrera', 'user' => $user->id], 2, fn () => null);
        $this->assertSame([$user->id], DB::table('notifications')->pluck('notifiable_id')->all());
    }

    public function test_a_delivery_waiting_for_a_deleted_or_deactivated_account_stores_nothing(): void
    {
        foreach (['delete', 'deactivate'] as $change) {
            $user = User::factory()->create(['active' => true]);
            $this->raceFor('users', $user->id, ['event' => 'carrera', 'user' => $user->id], 1, fn () => $change === 'delete'
                ? $user->delete() : $user->update(['active' => false]));
            $this->assertDatabaseCount('notifications', 0);
        }
        $this->deliver('cuenta inexistente', 999999);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_a_blocked_account_does_not_hold_the_response_indefinitely(): void
    {
        $user = User::factory()->create(['active' => true]);
        $blocker = $this->blockAccounts([$user->id]);
        Log::spy();
        $start = hrtime(true);
        $this->deliver('bloqueada', $user->id);
        $seconds = (hrtime(true) - $start) / 1_000_000_000;
        $blocker->rollBack();

        // InnoDB follows the wall clock, which jumps under WSL: only the bound matters, far below its default 50 s.
        $this->assertLessThan(20, $seconds);
        $this->assertDatabaseCount('notifications', 0);
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $context['driver_code'] === 1205);
    }

    public function test_deleting_an_account_deletes_only_its_notifications(): void
    {
        [$user, $other] = User::factory()->count(2)->create(['active' => true]);
        $this->deliver('uno', $user->id);
        $this->deliver('dos', $user->id);
        $this->deliver('uno', $other->id);

        app(ProfilePhotoService::class)->deleteUser($user);
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertSame([$other->id], DB::table('notifications')->pluck('notifiable_id')->all());

        // A rejected deletion keeps them.
        $player = Player::factory()->create();
        $this->deliver('uno', $player->user_id);
        $this->actingAs(User::factory()->admin()->create())->delete(route('admin.users.destroy', $player->user_id));
        $this->assertDatabaseHas('users', ['id' => $player->user_id]);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $player->user_id]);
    }

    private function disputed(string $type = 'singles'): array
    {
        $f = $this->writerFixture($type);
        $this->reports()->submitReport($f['match'], $f['players'][0]->user, ...$this->score($type), confirmed: true);
        $this->reports()->disputeResult($f['match'], $f['players'][1]->user, ...array_reverse($this->score($type)));
        DB::table('notifications')->delete();

        return $f;
    }

    private function edit(array $f, string $status, ?int $home = null, ?int $away = null, string $date = '2027-07-02 17:00:00'): void
    {
        app(MatchResultService::class)->updateFromAdmin($f['match']->fresh(), $f['category']->id, CarbonImmutable::parse($date),
            $f['venue']->id, $status, $home, $away, $f['admin'], AdministrativeMatchPrecondition::for($f['match']));
    }

    private function reports(): MatchResultReportService
    {
        return app(MatchResultReportService::class);
    }

    /** @return array{int, int} */
    private function score(string $type): array
    {
        return $type === 'doubles' ? [12, 3] : [10, 3];
    }

    /** @return list<int> */
    private function participants(array $f): array
    {
        $match = GameMatch::query()->with(['homeEntry.player', 'homeEntry.team.players', 'awayEntry.player', 'awayEntry.team.players'])->findOrFail($f['match']->id);

        return collect([$match->homeEntry, $match->awayEntry])
            ->flatMap(fn ($entry) => $entry->team?->players ?? [$entry->player])->pluck('user_id')->sort()->values()->all();
    }
}
