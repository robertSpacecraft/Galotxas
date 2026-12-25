<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ChampionshipRegistrationController;
use App\Models\Championship;
use App\Models\ChampionshipRegistrationRequest;
use App\Models\User;
use App\Services\ChampionshipRegistrationPaymentService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesAncestorDeletionFixtures;
use Tests\TestCase;

class ChampionshipRegistrationPaymentRecheckTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesAncestorDeletionFixtures;
    use DatabaseTruncation;

    public function test_stale_bound_payment_request_is_typed_absence_without_success(): void
    {
        $championship = Championship::factory()->create();
        $id = $this->registrationRequest($championship->id);
        $bound = ChampionshipRegistrationRequest::findOrFail($id);
        $this->deleteAncestor($championship);
        $request = Request::create('/', 'POST', ['payment_status' => 'paid']);
        $request->setLaravelSession(session()->driver());
        try {
            app(ChampionshipRegistrationController::class)->updatePaymentStatus($request, $championship, $bound, app(ChampionshipRegistrationPaymentService::class));
            $this->fail('Stale payment must not succeed');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(ChampionshipRegistrationRequest::class, $exception->getModel());
            $this->assertSame(0, DB::transactionLevel());
            $this->assertNull(session('success'));
        }
    }

    public static function statuses(): array
    {
        return [['pending'], ['not_required'], ['paid'], ['refunded'], ['failed']];
    }

    #[DataProvider('statuses')]
    public function test_valid_payment_and_unchanged_value_succeed_under_locked_recheck(string $status): void
    {
        $championship = Championship::factory()->create();
        $id = $this->registrationRequest($championship->id);
        $this->actingAs(User::factory()->admin()->create());
        $uri = route('admin.championships.registration-requests.update-payment-status', [$championship, $id]);
        $this->freezeTime();
        foreach (range(1, 2) as $attempt) {
            $this->from(route('admin.championships.show', $championship))->post($uri, ['payment_status' => $status])
                ->assertRedirect(route('admin.championships.show', $championship))->assertSessionHas('success', 'Estado de pago actualizado correctamente.');
            $this->assertDatabaseHas('championship_registration_requests', ['id' => $id, 'payment_status' => $status]);
        }
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_wrong_parent_and_invalid_value_preserve_authorization_and_validation(): void
    {
        $championship = Championship::factory()->create();
        $id = $this->registrationRequest($championship->id);
        $other = Championship::factory()->create();
        $this->actingAs(User::factory()->admin()->create());
        $this->postJson(route('admin.championships.registration-requests.update-payment-status', [$other, $id]), ['payment_status' => 'paid'])->assertNotFound();
        $this->postJson(route('admin.championships.registration-requests.update-payment-status', [$championship, $id]), ['payment_status' => 'PAID'])->assertUnprocessable()->assertJsonValidationErrors('payment_status');
        $this->actingAs(User::factory()->create())->post(route('admin.championships.registration-requests.update-payment-status', [$championship, $id]), ['payment_status' => 'paid'])->assertForbidden();
        $this->assertDatabaseHas('championship_registration_requests', ['id' => $id, 'payment_status' => 'pending']);
        try {
            app(ChampionshipRegistrationPaymentService::class)->update($id, $other->id, 'paid');
            $this->fail('Service must recheck parent ownership');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(ChampionshipRegistrationRequest::class, $exception->getModel());
        }
    }
}
