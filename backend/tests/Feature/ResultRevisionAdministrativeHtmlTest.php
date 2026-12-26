<?php

namespace Tests\Feature;

use App\Models\GameMatch;
use App\Models\Round;
use App\Services\MatchResultReportService;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\TestCase;

class ResultRevisionAdministrativeHtmlTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesWithdrawalWriterFixtures;
    use DatabaseTruncation;

    public function test_real_league_and_cup_forms_bind_their_own_tokens_and_preserve_calendar_attribution(): void
    {
        $f = $this->writerFixture();
        $cup = GameMatch::factory()->create([
            'round_id' => Round::factory()->create(['category_id' => $f['category']->id, 'type' => 'cup', 'phase' => 'cup', 'stage' => 'semifinal'])->id,
            'home_entry_id' => $f['entries'][2]->id, 'away_entry_id' => $f['entries'][3]->id,
            'scheduled_date' => '2027-07-02 18:00:00', 'venue_id' => $f['venue']->id, 'status' => 'scheduled',
        ]);
        $page = route('admin.categories.show', $f['category']);
        $leagueAction = route('admin.categories.matches.update', [$f['category'], $f['match']]);
        $cupAction = route('admin.categories.matches.update', [$f['category'], $cup]);
        $response = $this->actingAs($f['admin'])->get($page)->assertOk();
        $league = $this->form($response, $leagueAction);
        $cupForm = $this->form($response, $cupAction);
        $this->assertNotSame($league['write_precondition'], $cupForm['write_precondition']);
        $before = $this->sportingSnapshot();
        $this->from($page)->patch($cupAction, [...$cupForm, 'write_precondition' => $league['write_precondition'], 'status' => 'validated', 'home_score' => 10, 'away_score' => 0])
            ->assertRedirect($page)->assertSessionHas('error');
        $this->assertSame($before, $this->sportingSnapshot());
        foreach ([[$leagueAction, $league], [$cupAction, $cupForm]] as [$action, $payload]) {
            $this->from($page)->patch($action, [...$payload, 'status' => 'validated', 'home_score' => 10, 'away_score' => 0])
                ->assertRedirect($page)->assertSessionHas('success');
        }
        $this->assertSame(['admin_set_result', 'admin_set_result'], DB::table('game_match_result_revisions')->orderBy('id')->pluck('event_kind')->all());
        $actors = $f['match']->fresh()->only(['submitted_by', 'validated_by']);
        $fresh = $this->form($this->get($page)->assertOk(), $leagueAction);
        $this->from($page)->patch($leagueAction, [...$fresh, 'scheduled_time' => '19:00'])
            ->assertRedirect($page)->assertSessionHas('success');
        $this->assertSame($actors, $f['match']->fresh()->only(['submitted_by', 'validated_by']));
        $this->assertSame('19:00', $f['match']->fresh()->scheduled_date->format('H:i'));
        $this->assertDatabaseCount('game_match_result_revisions', 2);
    }

    public function test_real_conflict_form_resolves_with_its_rendered_token(): void
    {
        $f = $this->conflictFixture();
        $action = route('admin.match-conflicts.resolve', $f['match']);
        $payload = $this->form($this->actingAs($f['admin'])->get(route('admin.match-conflicts.show', $f['match']))->assertOk(), $action);
        $this->post($action, [...$payload, 'home_score' => 10, 'away_score' => 0])
            ->assertRedirect(route('admin.match-conflicts.index'))->assertSessionHas('success');
        $this->assertSame('validated', $f['match']->fresh()->status->value);
        $this->assertDatabaseHas('game_match_result_revisions', ['game_match_id' => $f['match']->id, 'event_kind' => 'conflict_resolved']);
        $this->assertDatabaseCount('game_match_result_revisions', 3);
        $this->assertDatabaseCount('match_result_reports', 2);
    }

    public function test_stale_real_conflict_form_shows_flash_and_writes_nothing(): void
    {
        $f = $this->conflictFixture();
        $page = route('admin.match-conflicts.show', $f['match']);
        $action = route('admin.match-conflicts.resolve', $f['match']);
        $payload = $this->form($this->actingAs($f['admin'])->get($page)->assertOk(), $action);
        // A legitimate calendar edit from a second rendered form invalidates it.
        $categoryPage = route('admin.categories.show', $f['category']);
        $edit = route('admin.categories.matches.update', [$f['category'], $f['match']]);
        $calendar = $this->form($this->get($categoryPage)->assertOk(), $edit);
        $this->from($categoryPage)->patch($edit, [...$calendar, 'scheduled_time' => '18:00'])->assertSessionHas('success');
        $before = $this->sportingSnapshot();
        $this->from($page)->post($action, [...$payload, 'home_score' => 10, 'away_score' => 0])
            ->assertRedirect($page)->assertSessionHas('error');
        $this->get($page)->assertOk()->assertSee('El partido ha cambiado.')->assertSee('role="alert"', false);
        $this->assertSame($before, $this->sportingSnapshot());
    }

    #[DataProvider('invalidTokens')]
    public function test_invalid_real_conflict_form_displays_precondition_validation_and_writes_nothing(?string $token): void
    {
        $f = $this->conflictFixture();
        $page = route('admin.match-conflicts.show', $f['match']);
        $action = route('admin.match-conflicts.resolve', $f['match']);
        $payload = $this->form($this->actingAs($f['admin'])->get($page)->assertOk(), $action);
        if ($token === null) {
            unset($payload['write_precondition']);
        } else {
            $payload['write_precondition'] = $token;
        }
        $before = $this->sportingSnapshot();
        $this->from($page)->post($action, [...$payload, 'home_score' => 10, 'away_score' => 0])
            ->assertRedirect($page)->assertSessionHasErrors('write_precondition');
        $this->get($page)->assertOk()->assertSee('Recarga el formulario:')->assertSee('precondición de escritura')->assertSee('role="alert"', false);
        $this->assertSame($before, $this->sportingSnapshot());
    }

    public static function invalidTokens(): array
    {
        return [[null], ['invalid-token']];
    }

    public function test_broken_chain_gets_are_explicit_409_without_redirect_loops_or_fabricated_tokens(): void
    {
        $f = $this->conflictFixture();
        $other = $this->writerFixture(withMatch: false);
        DB::table('game_match_result_revisions')->where('game_match_id', $f['match']->id)->where('revision_sequence', 2)->update(['revision_digest' => str_repeat('f', 64)]);
        $before = $this->sportingSnapshot();
        foreach ([route('admin.categories.show', $f['category']), route('admin.match-conflicts.show', $f['match'])] as $page) {
            $this->actingAs($f['admin'])->from($page)->get($page)->assertStatus(409)
                ->assertHeaderMissing('Location')->assertSee('revisión técnica')->assertSee('role="alert"', false)
                ->assertDontSee('name="write_precondition"', false);
            $this->from($page)->head($page)->assertStatus(409)->assertHeaderMissing('Location');
        }
        foreach (['/api/v1/admin/matches/under-review', '/api/v1/admin/matches/'.$f['match']->id.'/conflict'] as $page) {
            $this->getJson($page)->assertConflict()->assertJsonPath('data', null)->assertHeaderMissing('Location');
        }
        $this->get(route('admin.categories.show', $other['category']))->assertOk();
        $this->assertSame($before, $this->sportingSnapshot());
    }

    private function conflictFixture(): array
    {
        $f = $this->writerFixture();
        app(MatchResultReportService::class)->submitReport($f['match'], $f['players'][0]->user, 10, 0, confirmed: true);
        app(MatchResultReportService::class)->disputeResult($f['match'], $f['players'][1]->user, 0, 10);

        return $f;
    }

    /** Extract only the actual form fields, including HTML form= associations. */
    private function form(TestResponse $response, string $action): array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($document);
        $forms = $xpath->query('//form[@action="'.$action.'"]');
        $this->assertCount(1, $forms);
        $form = $forms->item(0);
        $selector = './/input[@name] | .//select[@name]';
        if ($form->getAttribute('id') !== '') {
            $selector .= ' | //input[@form="'.$form->getAttribute('id').'"] | //select[@form="'.$form->getAttribute('id').'"]';
        }
        $payload = [];
        foreach ($xpath->query($selector, $form) as $field) {
            $name = $field->getAttribute('name');
            if ($field->nodeName === 'select') {
                $selected = $xpath->query('.//option[@selected]', $field)->item(0) ?? $xpath->query('.//option', $field)->item(0);
                $payload[$name] = $selected->getAttribute('value');
            } else {
                $this->assertArrayNotHasKey($name, $payload);
                $payload[$name] = $field->getAttribute('value');
            }
        }
        $this->assertMatchesRegularExpression('/^gmrs1\.[0-9a-f]{64}$/D', $payload['write_precondition']);

        return $payload;
    }

    private function sportingSnapshot(): array
    {
        return [...$this->writerSnapshot(), 'revisions' => DB::table('game_match_result_revisions')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()];
    }
}
