<?php

namespace Tests\Feature;

use App\Models\CategoryEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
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

    public function test_operational_draw_uses_the_next_eligible_entry_after_renunciation(): void
    {
        [$category, $admin, $entries] = $this->accreditedCup(count: 5, draw: false);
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
        $this->post(route('admin.categories.generate-cup', $category))->assertSessionHas('success');
        $semifinals = $this->cupFixtures($category, 'semifinal');
        $selected = collect($semifinals)->flatMap(fn ($match) => [$match->home_entry_id, $match->away_entry_id]);
        $this->assertCount(4, $selected);
        $this->assertNotContains($entries[0]->id, $selected);
        $this->assertDatabaseCount('cup_draw_sources', 1);
        $this->get($url)->assertOk()->assertSee('Las retiradas de Copa no afectan a la clasificación oficial de Liga.');
    }

    public function test_pending_report_preview_and_confirmation_of_cup_withdrawal_use_existing_admin_auth(): void
    {
        [$category, $admin, $first, $second] = $this->accreditedCup();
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

    public function test_foreign_participant_and_stale_preview_cannot_confirm_a_withdrawal(): void
    {
        [$category, $admin, $first] = $this->accreditedCup();
        $this->actingAs($admin);
        $preview = route('admin.categories.cup-participation.preview', $category);
        $confirm = route('admin.categories.cup-participation.confirm', $category);
        $foreign = CategoryEntry::factory()->create();
        $form = ['operation' => 'withdrawal', 'entry_id' => $first->home_entry_id, 'reason' => 'Lesión'];
        $initial = $this->post($preview, $form)->assertOk()->assertSee('Confirmar retirada');
        $digest = $initial->viewData('preview')['digest'];
        $this->post($preview, [...$form, 'entry_id' => $foreign->id])->assertOk()->assertDontSee('Confirmar retirada');
        $this->post($confirm, [...$form, 'entry_id' => $foreign->id, 'digest' => $digest])->assertSessionHas('error');
        $this->cupResult($category, $first, $admin, 'submitted');
        $this->post($confirm, [...$form, 'digest' => $digest])
            ->assertSessionHas('error', 'La previsualización ha caducado; vuelve a previsualizar.');
        $this->assertDatabaseCount('cup_withdrawals', 0);
    }
}
