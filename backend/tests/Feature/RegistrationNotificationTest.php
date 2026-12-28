<?php

namespace Tests\Feature;

use App\Models\Championship;
use App\Models\ChampionshipRegistrationRequest;
use App\Models\Player;
use App\Models\User;
use App\Services\ChampionshipRegistrationRequestService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\AssertsNotifications;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;

/** 6.D.3-b: decisions on registrations, with real commits. */
class RegistrationNotificationTest extends TestCase
{
    use AssertsNotifications;
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    private const APPROVED = 'registration.approved';

    private const REJECTED = 'registration.rejected';

    public function test_each_effective_transition_notifies_once_whoever_requested_it(): void
    {
        $request = $this->registration();
        $user = $request->user_id;
        $service = app(ChampionshipRegistrationRequestService::class);

        $service->approve($request);
        // A stale model still says "pending", but the stored state decides.
        $service->approve(ChampionshipRegistrationRequest::query()->findOrFail($request->id));
        $stale = $request->replicate();
        $stale->id = $request->id;
        $stale->exists = true;
        $service->approve($stale);
        $this->assertDelivered([self::APPROVED => [$user]]);
        $this->assertSame(['version' => 1, 'registration_request_id' => $request->id], json_decode(DB::table('notifications')->value('data'), true));

        $service->markAsPending($request);
        $this->assertDelivered([self::APPROVED => [$user]]);
        // Legitimate successive transitions, even within the same second.
        $service->approve($request);
        $service->reject($request);
        $service->reject($request);
        $service->approve($request);
        $this->assertDelivered([self::APPROVED => [$user, $user, $user], self::REJECTED => [$user]]);
    }

    public function test_every_administrative_route_notifies(): void
    {
        $admin = User::factory()->admin()->create(['active' => true]);
        $championship = Championship::factory()->create();
        [$web, $api, $rejected, $first, $second, $own] = array_map(fn () => $this->registration($championship), range(1, 6));
        $this->actingAs($admin)->post(route('admin.championships.registration-requests.approve', [$championship, $web]))->assertSessionHas('success');
        $this->patchJson("/api/v1/admin/championships/{$championship->id}/registration-requests/{$api->id}/status", ['status' => 'approved'])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->post(route('admin.championships.registration-requests.reject', [$championship, $rejected]))->assertSessionHas('success');
        $expected = [self::APPROVED => [$web->user_id, $api->user_id], self::REJECTED => [$rejected->user_id]];
        $this->assertDelivered($expected);

        // Bulk approval: only pending requests, not one's own action nor an inactive account.
        $own->update(['user_id' => $admin->id]);
        $inactive = $this->registration($championship);
        $inactive->user->update(['active' => false]);
        $this->post(route('admin.championships.registration-requests.approve-all', $championship))->assertSessionHas('success');
        $expected[self::APPROVED] = [...$expected[self::APPROVED], $first->user_id, $second->user_id];
        $this->assertDelivered($expected);
        $this->assertSame(6, ChampionshipRegistrationRequest::query()->where('status', 'approved')->count());
        $this->post(route('admin.championships.registration-requests.approve-all', $championship))->assertSessionHas('success');
        $this->assertDelivered($expected);
    }

    public function test_concurrent_approvals_produce_one_transition(): void
    {
        $request = $this->registration();
        $this->raceFor('championship_registration_requests', $request->id, ['approve' => $request->id], 2, fn () => null);
        $this->assertDelivered([self::APPROVED => [$request->user_id]]);
    }

    public function test_a_reverted_decision_does_not_notify_and_a_failed_delivery_does_not_revert_it(): void
    {
        $request = $this->registration();
        $service = app(ChampionshipRegistrationRequestService::class);
        $this->assertThrows(fn () => DB::transaction(function () use ($service, $request): void {
            $service->approve($request);
            throw new RuntimeException('Reversión exterior.');
        }), RuntimeException::class);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame('pending', $request->fresh()->status->value);

        Schema::rename('notifications', 'notifications_unavailable');
        try {
            $this->assertSame('approved', $service->approve($request)->status->value);
        } finally {
            Schema::rename('notifications_unavailable', 'notifications');
        }
        $this->assertSame('approved', $request->fresh()->status->value);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_a_bulk_approval_shares_one_wait_among_its_blocked_accounts(): void
    {
        $championship = Championship::factory()->create();
        $requests = array_map(fn () => $this->registration($championship), range(1, 6));
        $users = array_column($requests, 'user_id');
        $blocker = $this->blockAccounts(array_slice($users, 0, 4));
        Log::spy();
        $start = hrtime(true);
        app(ChampionshipRegistrationRequestService::class)->approveAllPending($championship);
        $seconds = (hrtime(true) - $start) / 1_000_000_000;
        $blocker->rollBack();

        $this->assertLessThan(10, $seconds, 'Cuatro esperas acumuladas serían unos veinte segundos.');
        $this->assertDelivered([self::APPROVED => array_slice($users, 4)]);
        $this->assertSame(6, ChampionshipRegistrationRequest::query()->where('status', 'approved')->count());
        Log::shouldHaveReceived('error')->times(4)->withArgs(fn (string $message, array $context): bool => $context['driver_code'] === 1205);
    }

    private function registration(?Championship $championship = null): ChampionshipRegistrationRequest
    {
        $player = Player::factory()->create();
        $player->user->update(['active' => true]);

        return ChampionshipRegistrationRequest::query()->create(['championship_id' => ($championship ?? Championship::factory()->create())->id,
            'user_id' => $player->user_id, 'player_id' => $player->id, 'status' => 'pending', 'payment_status' => 'pending', 'comment' => 'Comentario privado']);
    }
}
