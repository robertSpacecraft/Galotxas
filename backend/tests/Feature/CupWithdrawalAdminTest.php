<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\CategoryCupParticipationController;
use App\Http\Middleware\IsAdmin;
use App\Models\User;
use App\Services\GenerateCupService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesAccreditedCupFixture;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\TestCase;

class CupWithdrawalAdminTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesAccreditedCupFixture;
    use CreatesOfficialLeagueFixture;
    use DatabaseTruncation;

    public function test_b42_has_no_operational_routes_and_legacy_generator_cannot_ignore_a_renunciation(): void
    {
        [$category, $admin, $entries] = $this->accreditedCup(count: 5, draw: false);
        foreach (['index', 'preview', 'confirm'] as $action) {
            $this->assertFalse(Route::has('admin.categories.cup-participation.'.$action));
        }
        $this->registerAdminActions();
        $url = route('admin.categories.cup-participation.index', $category);
        $this->get($url)->assertRedirect();
        $this->actingAs(User::factory()->create(['active' => true]))->get($url)->assertForbidden();
        $this->actingAs($admin)->get($url)->assertOk()->assertSee('Las renuncias anteriores a generar Copa son irrevocables.');
        $form = ['operation' => 'renunciation', 'entry_id' => $entries[0]->id, 'reason' => 'Lesión'];
        $preview = $this->post(route('admin.categories.cup-participation.preview', $category), $form)
            ->assertOk()->assertSee('Clasificados tras la renuncia')->assertSee('4 participantes disponibles');
        $this->assertDatabaseCount('cup_renunciations', 0);
        $this->post(route('admin.categories.cup-participation.confirm', $category), $form)
            ->assertSessionHasErrors('digest');
        $this->post(route('admin.categories.cup-participation.confirm', $category), [...$form, 'digest' => $preview->viewData('preview')['digest']])
            ->assertRedirect($url)->assertSessionHas('success', 'Renuncia registrada.');
        $this->assertDatabaseHas('cup_renunciations', ['category_entry_id' => $entries[0]->id]);
        $this->post(route('admin.categories.cup-participation.preview', $category), [...$form, 'entry_id' => $entries[1]->id])
            ->assertOk()->assertSee('Con menos de cuatro participantes disponibles no se podrá generar la Copa.');
        $this->post(route('admin.categories.generate-cup', $category))->assertSessionHas('error');
        $this->assertDatabaseMissing('rounds', ['category_id' => $category->id, 'type' => 'cup']);
        app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $admin);
        $this->get($url)->assertOk()->assertSee('Las retiradas de Copa no afectan a la clasificación oficial de Liga.');
    }

    public function test_pending_report_preview_and_confirmation_of_cup_withdrawal_use_existing_admin_auth(): void
    {
        [$category, $admin, $first, $second] = $this->accreditedCup();
        $this->registerAdminActions();
        $this->actingAs($admin);
        $previewUrl = route('admin.categories.cup-participation.preview', $category);
        $confirmUrl = route('admin.categories.cup-participation.confirm', $category);
        $index = route('admin.categories.cup-participation.index', $category);
        $form = ['operation' => 'withdrawal', 'entry_id' => $first->home_entry_id, 'reason' => 'Lesión & viaje'];
        $this->cupResult($category, $first, $admin, 'submitted');
        $this->post($previewUrl, $form)->assertOk()
            ->assertSee('Valida o rechaza primero el reporte')->assertDontSee('Confirmar retirada');
        $this->cupResult($category, $first->fresh(), $admin, 'scheduled');
        $this->cupResult($category, $second, $admin);
        $preview = $this->post($previewUrl, $form)->assertOk()->assertSee('Resolución por retirada');
        $form['digest'] = $preview->viewData('preview')['digest'];
        $this->assertDatabaseCount('cup_withdrawals', 0);
        $this->post($confirmUrl, $form)->assertRedirect($index)->assertSessionHas('success', 'Retirada registrada.');
        $this->assertDatabaseHas('cup_withdrawals', ['category_entry_id' => $first->home_entry_id, 'reason' => $form['reason']]);
        $this->get($index)->assertOk()->assertSee('Resolución por retirada')->assertSee('Resultado de partido disputado');
    }

    private function registerAdminActions(): void
    {
        Route::middleware(['web', 'auth', IsAdmin::class])
            ->prefix('admin/categories/{category}/cup-participation')->name('admin.categories.cup-participation.')
            ->group(function (): void {
                Route::get('/', [CategoryCupParticipationController::class, 'index'])->name('index');
                Route::post('/preview', [CategoryCupParticipationController::class, 'preview'])->name('preview');
                Route::post('/confirm', [CategoryCupParticipationController::class, 'confirm'])->name('confirm');
            });
        Route::getRoutes()->refreshNameLookups();
    }
}
