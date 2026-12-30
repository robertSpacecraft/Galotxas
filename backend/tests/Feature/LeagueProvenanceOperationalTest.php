<?php

namespace Tests\Feature;

use App\Exceptions\CategoryEntryIntegrityException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\CompetitiveHistoryDeletionBlockedException;
use App\Models\CategoryEntry;
use App\Models\CategoryEntryWithdrawal;
use App\Models\GameMatch;
use App\Models\Player;
use App\Models\Round;
use App\Models\Venue;
use App\Services\CategoryArchiveService;
use App\Services\CategoryEntryService;
use App\Services\CategoryEntryWithdrawalService;
use App\Services\CategoryMutationService;
use App\Services\GameMatchResultRevisionWriter;
use App\Services\GenerateCupService;
use App\Services\GenerateLeagueScheduleService;
use App\Services\LeagueCompetition\LeagueProvenance;
use App\Services\LeagueCompetition\LoadLeagueCompetitionSource;
use App\Services\MatchResultService;
use App\Services\ResultRevisionCanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\ScheduleMutationFaultPdo;
use Tests\TestCase;

class LeagueProvenanceOperationalTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesWithdrawalWriterFixtures;
    use DatabaseTruncation;

    public function test_new_category_genesis_and_rollback_are_one_unit(): void
    {
        $fixture = $this->writerFixture(withMatch: false);
        $parent = $fixture['category']->championship;
        $attributes = ['name' => 'Nova categoria', 'gender' => 'female', 'age_group' => 'open', 'status' => 'active', 'is_public' => false];
        $service = app(CategoryMutationService::class);
        $category = $service->create($parent, $attributes, actor: $fixture['admin']);
        $row = DB::table('league_category_geneses')->sole();
        $this->assertSame([$category->id, 'empty_instrumented', 'category_creation', $fixture['admin']->id],
            [$row->category_id, $row->boundary_kind, $row->boundary_origin, $row->actor_source_user_id]);
        $this->assertSame(hash('sha256', $row->genesis_payload), $row->genesis_digest);
        DB::beginTransaction();
        try {
            $rolledBack = $service->create($parent, array_replace($attributes, ['name' => 'No es conserva']));
        } finally {
            DB::rollBack();
        }
        $this->assertDatabaseMissing('categories', ['id' => $rolledBack->id]);
        $this->assertDatabaseMissing('league_category_geneses', ['category_id' => $rolledBack->id]);
    }

    public function test_regenerates_with_new_manifest_and_rejects_a_stale_withdrawal_preview(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $category = $f['category'];
        $this->courts();
        $generator = app(GenerateLeagueScheduleService::class);
        $generator->generate($category->championship);
        $old = (array) DB::table('league_generation_manifests')->sole();
        $preview = app(CategoryEntryWithdrawalService::class)->preview($category->id, $f['entries'][0]->id);
        $this->assertSame(3, $preview['version']);
        $this->assertSame($old['id'], $preview['provenance']['manifest_id']);
        $this->assertSame('legacy_boundary', $preview['provenance']['boundary_kind']);
        $generator->generate($category->championship);
        $rows = DB::table('league_generation_manifests')->orderBy('generation_sequence')->get();
        $this->assertSame($old, (array) $rows[0]);
        $this->assertSame(2, $rows[1]->generation_sequence);
        $this->assertSame($old['manifest_digest'], $rows[1]->previous_manifest_digest);
        $this->assertNotSame($old['generation_run_id'], $rows[1]->generation_run_id);

        try {
            app(CategoryEntryWithdrawalService::class)->confirm($category->id, $f['entries'][0]->id, $f['admin'],
                'Abandono comunicado', $preview['digest'], true, array_column($preview['proposed_not_played'], 'id'));
            $this->fail('A previous generation cannot authorize the next');
        } catch (CategoryEntryIntegrityException $error) {
            $this->assertStringContainsString('caducado', $error->getMessage());
        }
        $this->assertDatabaseCount('category_entry_withdrawals', 0);
        $this->assertDatabaseCount('category_entry_withdrawal_observations', 0);
    }

    public function test_manifested_withdrawal_preserves_exact_cause_when_opponent_then_withdraws(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $this->courts();
        $category = $f['category'];
        app(GenerateLeagueScheduleService::class)->generate($category->championship);
        $manifest = DB::table('league_generation_manifests')->sole();
        $service = app(CategoryEntryWithdrawalService::class);
        $confirm = function (int $id) use ($service, $category, $f): array {
            $p = $service->preview($category->id, $id);
            $confirmation = [$category->id, $id, $f['admin'], 'Abandono', $p['digest'], true,
                array_column($p['proposed_not_played'], 'id')];
            $withdrawal = $service->confirm(...$confirmation);

            return [$withdrawal, $confirmation];
        };
        [$first, $confirmation] = $confirm($f['entries'][0]->id);
        [$second] = $confirm($f['entries'][1]->id);
        $this->assertSame($first->id, $service->confirm(...$confirmation)->id);
        $overlap = GameMatch::query()
            ->whereIn('home_entry_id', [$f['entries'][0]->id, $f['entries'][1]->id])
            ->whereIn('away_entry_id', [$f['entries'][0]->id, $f['entries'][1]->id])->sole();
        $this->assertSame($first->id, DB::table('category_entry_withdrawal_matches')->where('game_match_id', $overlap->id)->sole()->withdrawal_id);
        $this->assertSame([$first->id, $second->id], DB::table('category_entry_withdrawal_observations')->orderBy('id')->pluck('withdrawal_id')->all());
        $revision = app(GameMatchResultRevisionWriter::class)->head($overlap, app(GameMatchResultRevisionWriter::class)->state($overlap, false), false);
        $this->assertSame($manifest->id, $revision['manifest_id']);

        $source = app(LoadLeagueCompetitionSource::class)->read($category->id);
        $whole = array_map(fn ($entry) => $entry->id, $f['entries']);
        $this->assertSame('sporting_blocker', $source->status);
        $this->assertSame(['S' => $whole, 'A' => $whole, 'E' => array_slice($whole, 2), 'P' => $whole], $source->sets);
        $this->assertTrue($source->competition->hasMinimumEligibleEntries());

        DB::table('category_entry_withdrawal_observations')->where('withdrawal_id', $first->id)->delete();
        $this->assertSame('technical_failure', app(LoadLeagueCompetitionSource::class)->read($category->id)->status);
    }

    public function test_change_adds_a_cohort_member_and_replaces_the_calendar_in_the_same_root(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $category = $f['category'];
        $this->courts();
        $generator = app(GenerateLeagueScheduleService::class);
        $generator->generate($category->championship);
        $old = DB::table('league_generation_manifests')->sole();
        $notYetEntered = $this->registeredPlayer($category);
        $entries = app(CategoryEntryService::class);
        $new = $generator->changeComposition($category, fn ($lock) => $entries->createForPlayer($lock, $notYetEntered->id),
            $f['admin'], newPlayerIds: [$notYetEntered->id]);
        $source = app(LoadLeagueCompetitionSource::class)->read($category->id);
        $this->assertContains($new->id, $source->sets['A']);
        $this->assertSame($source->sets['S'], $source->sets['A']);
        $this->assertSame($old->manifest_digest, $source->evidence['current_manifest']['previous_manifest_digest']);
        $this->assertDatabaseCount('game_matches', 10);
    }

    public function test_withdrawal_before_first_generation_is_accredited_outside_the_manifest_cohort(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $category = $f['category'];
        $this->courts();
        DB::transaction(fn () => app(LeagueProvenance::class)->establish(
            $category->id, $category->championship_id, 'singles', 'empty_instrumented', $f['admin'],
        ));
        $service = app(CategoryEntryWithdrawalService::class);
        $entry = $f['entries'][0];
        $preview = $service->preview($category->id, $entry->id);
        $this->assertSame('before_first_generation', $preview['provenance']['generation_context']);
        $args = [$category->id, $entry->id, $f['admin'], 'Confirmación', $preview['digest'], true, []];
        $withdrawal = $service->confirm(...$args);
        $this->assertDatabaseCount('league_generation_manifests', 0);
        app(GenerateLeagueScheduleService::class)->generate($category->championship);
        $this->assertSame($withdrawal->id, $service->confirm(...$args)->id);
        $source = app(LoadLeagueCompetitionSource::class)->read($category->id);
        $this->assertSame('sporting_blocker', $source->status);
        $all = array_map(fn ($entry) => $entry->id, $f['entries']);
        $remaining = array_slice($all, 1);
        $this->assertSame(['S' => $remaining, 'A' => $remaining, 'E' => $remaining, 'P' => $all], $source->sets);
        $this->assertSame($withdrawal->id, $source->evidence['observations'][0]['withdrawal_id']);
    }

    public function test_legacy_replay_preserves_the_original_digest_and_requires_the_legacy_contract(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $entry = $f['entries'][0];
        $fingerprint = str_repeat('b', 64);
        $entry->update(['status' => 'withdrawn']);
        $withdrawal = CategoryEntryWithdrawal::query()->create([
            'category_entry_id' => $entry->id, 'actor_user_id' => $f['admin']->id, 'reason' => 'Retirada histórica',
            'affected_player_id' => null, 'confirmed_digest' => $fingerprint, 'withdrawn_at' => '2025-01-05 12:00:00',
        ]);
        $service = app(CategoryEntryWithdrawalService::class);
        $arguments = [$f['category']->id, $entry->id, $f['admin'], $withdrawal->reason, $fingerprint, true, []];
        $this->assertSame($withdrawal->id, $service->confirm(...$arguments)->id);
        $this->assertSame($withdrawal->id, $service->confirm(...$arguments, confirmationVersion: 2)->id);
        $this->assertDatabaseCount('category_entry_withdrawal_observations', 0);
        $this->assertDatabaseCount('category_entry_withdrawal_confirmation_versions', 0);
        $this->assertSame($fingerprint, $withdrawal->fresh()->confirmed_digest);
        $this->expectException(CategoryEntryIntegrityException::class);
        $service->confirm(...$arguments, confirmationVersion: 3);
    }

    public function test_second_manifest_failure_rolls_back_the_whole_championship(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $other = $this->writerFixture(withMatch: false);
        $other['category']->update(['championship_id' => $f['category']->championship_id]);
        $this->courts();
        $generation = app(GenerateLeagueScheduleService::class);
        $generation->generate($f['category']->championship);
        $tables = ['league_category_geneses', 'league_generation_manifests', 'rounds', 'game_matches', 'category_entries'];
        $snapshot = static fn () => array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), $tables);
        $before = $snapshot();
        $this->assertSame([$f['category']->id, $other['category']->id], array_column($before[1], 'category_id'));
        $this->assertCount(1, array_unique(array_column($before[1], 'generation_run_id')));
        $new = $this->registeredPlayer($f['category']);
        $entries = app(CategoryEntryService::class);
        $pdo = new ScheduleMutationFaultPdo;
        $writes = 0;
        $pdo->afterStatement = static function (string $sql) use (&$writes): void {
            if (str_starts_with($sql, 'insert into `league_generation_manifests`') && ++$writes === 2) {
                throw new \RuntimeException('Manifest insert fault');
            }
        };
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        try {
            $generation->changeComposition($f['category'], fn ($lock) => $entries->createForPlayer($lock, $new->id),
                $f['admin'], newPlayerIds: [$new->id]);
            $this->fail('Manifest fault must abort the run and its new entry');
        } catch (CompetitionTransactionFailureException $error) {
            $this->assertSame('rolled_back', $error->outcome);
            $causes = [];
            for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
                $causes[] = $cause->getMessage();
            }
            $this->assertContains('Manifest insert fault', $causes);
        }
        $this->assertSame([2, 1, 0, 1], [$writes, $pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertSame($before, $snapshot());
    }

    public function test_archive_revisions_keep_manifest_and_administrative_cause(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $this->courts();
        $category = $f['category'];
        app(GenerateLeagueScheduleService::class)->generate($category->championship);
        $manifest = (array) DB::table('league_generation_manifests')->sole();
        $archive = app(CategoryArchiveService::class);
        $preview = $archive->preview($category, 'archived', $f['admin']);
        $archive->confirm($category, 'archived', $f['admin'], 'Archivo de prueba', $preview['digest']);
        $event = DB::table('category_archive_events')->sole();
        $this->assertSame($manifest, (array) DB::table('league_generation_manifests')->sole());
        $revisions = DB::table('game_match_result_revisions')->orderBy('id')->get();
        $this->assertCount(6, $revisions);
        foreach ($revisions as $revision) {
            $this->assertSame([$manifest['id'], $manifest['manifest_digest'], 'admin_status_changed'],
                [$revision->manifest_id, $revision->manifest_digest, $revision->event_kind]);
            $this->assertSame($event->id, json_decode($revision->causal_payload, true)['details']['archive_event_id']);
        }
    }

    public function test_doubles_composition_is_a_pair_and_first_validation_survives_reset(): void
    {
        $f = $this->writerFixture('doubles', withMatch: false);
        $category = $f['category'];
        $this->courts();
        $new = $this->doublesTeam($category);
        $generator = app(GenerateLeagueScheduleService::class);
        $entries = app(CategoryEntryService::class);
        $generator->generate($category->championship);
        $generator->changeComposition($category, fn ($lock) => $entries->createForTeam($lock, $new['team']->id),
            $f['admin'], newPlayerIds: [$new['front']->id, $new['back']->id]);
        $this->assertDatabaseCount('game_matches', 10);
        $generator->changeComposition($category, fn ($lock) => $entries->deleteForTeam($lock, $new['team']->id), $f['admin']);
        $this->assertDatabaseCount('game_matches', 6);

        $fixture = GameMatch::query()->orderBy('id')->firstOrFail();
        $this->validateThenReset($fixture, $f);
        $this->assertDatabaseHas('game_matches', ['id' => $fixture->id, 'status' => 'scheduled', 'home_score' => null]);
        $this->assertDatabaseCount('league_generation_manifests', 3);
        try {
            $generator->changeComposition($category, fn ($lock) => $entries->createForTeam($lock, $new['team']->id), $f['admin']);
            $this->fail('A validated result closes the cohort even after reset');
        } catch (CategoryEntryIntegrityException $error) {
            $this->assertStringContainsString('primer resultado validado', $error->getMessage());
        }
        $this->assertDatabaseMissing('category_entries', ['team_id' => $new['team']->id]);
        $this->assertDatabaseCount('league_generation_manifests', 3);
    }

    public function test_composition_routes_regenerate_an_existing_league(): void
    {
        $singles = $this->writerFixture(withMatch: false);
        $category = $singles['category'];
        $this->courts();
        $generate = fn ($category) => $this->actingAs($singles['admin'])
            ->post(route('admin.championships.generate-league', $category->championship))->assertSessionHas('success');
        $matches = fn ($category): int => GameMatch::query()->whereIn('round_id', $category->rounds()->select('id'))->count();
        $generate($category);
        $this->assertSame(6, $matches($category));

        $registered = Player::factory()->create();
        $this->withApprovedChampionshipRequest($category, $registered);
        $this->post(route('admin.categories.registrations.store', $category), ['player_id' => $registered->id])
            ->assertRedirect()->assertSessionHas('success')->assertSessionMissing('error');
        $this->assertSame(10, $matches($category));
        $registration = $category->registrations()->where('player_id', $registered->id)->sole();
        $this->delete(route('admin.categories.registrations.destroy', [$category, $registration]))
            ->assertRedirect()->assertSessionHas('success')->assertSessionMissing('error');
        $this->assertSame(6, $matches($category));
        $this->assertDatabaseMissing('category_entries', ['player_id' => $registered->id]);

        $api = $this->registeredPlayer($category);
        Sanctum::actingAs($singles['admin']);
        $this->postJson("/api/v1/admin/categories/{$category->id}/entries", ['entry_type' => 'player', 'player_id' => $api->id])
            ->assertSuccessful();
        $this->assertSame(10, $matches($category));

        $doubles = $this->writerFixture('doubles', withMatch: false)['category'];
        $generate($doubles);
        [$front, $back] = [$this->registeredPlayer($doubles), $this->registeredPlayer($doubles)];
        $this->post(route('admin.categories.teams.store', $doubles), [
            'name' => '', 'front_player_id' => $front->id, 'back_player_id' => $back->id,
        ])
            ->assertRedirect()->assertSessionHas('success')->assertSessionMissing('error');
        $this->assertSame(10, $matches($doubles));
        $team = $doubles->teams()->whereHas('players', fn ($query) => $query->whereKey($front->id))->sole();
        $this->delete(route('admin.categories.teams.destroy', [$doubles, $team]))
            ->assertRedirect()->assertSessionHas('success')->assertSessionMissing('error');
        $this->assertSame(6, $matches($doubles));
    }

    public function test_protected_sibling_prevents_a_partial_composition_change(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $other = $this->writerFixture(withMatch: false);
        $category = $f['category'];
        $other['category']->update(['championship_id' => $category->championship_id]);
        $this->courts();
        $generator = app(GenerateLeagueScheduleService::class);
        $generator->generate($category->championship);
        $fixture = GameMatch::query()->whereIn('round_id', $other['category']->rounds()->select('id'))->orderBy('id')->firstOrFail();
        $this->validateThenReset($fixture, $other);
        $new = $this->registeredPlayer($category);
        $entries = app(CategoryEntryService::class);
        $before = DB::table('league_generation_manifests')->orderBy('id')->get()->toJson();
        try {
            $generator->changeComposition($category, fn ($lock) => $entries->createForPlayer($lock, $new->id), $f['admin'],
                newPlayerIds: [$new->id]);
            $this->fail('The sibling revision must also protect the replacement');
        } catch (CategoryEntryIntegrityException $error) {
            $this->assertStringContainsString('historia protegida', $error->getMessage());
        }
        $this->assertSame($before, DB::table('league_generation_manifests')->orderBy('id')->get()->toJson());
        $this->assertDatabaseMissing('category_entries', ['player_id' => $new->id]);
        $this->assertDatabaseCount('game_matches', 12);
    }

    public function test_late_registration_is_rejected_with_the_closed_composition_message(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $category = $f['category'];
        $this->courts();
        app(GenerateLeagueScheduleService::class)->generate($category->championship);
        $match = $this->firstGeneratedMatch($category->id);
        $service = app(MatchResultService::class);
        $service->updateFromAdmin($match, $category->id, CarbonImmutable::parse($match->scheduled_date), $match->venue_id,
            'validated', $service->getTargetScore($match), 0, $f['admin'], AdministrativeMatchPrecondition::for($match));
        $late = Player::factory()->create();
        $this->withApprovedChampionshipRequest($category, $late);
        $before = DB::table('game_matches')->orderBy('id')->get()->toJson();

        $this->actingAs($f['admin'])->post(route('admin.categories.registrations.store', $category), ['player_id' => $late->id])
            ->assertRedirect()->assertSessionMissing('success')
            ->assertSessionHas('error', GenerateLeagueScheduleService::COMPOSITION_CLOSED);
        $this->assertDatabaseMissing('category_registrations', ['player_id' => $late->id]);
        $this->assertDatabaseMissing('category_entries', ['player_id' => $late->id]);
        $this->assertSame($before, DB::table('game_matches')->orderBy('id')->get()->toJson());
        // The command that does regenerate the League keeps its own wording.
        $this->post(route('admin.championships.generate-league', $category->championship))
            ->assertSessionHas('error', GenerateLeagueScheduleService::PROTECTED_RESULTS);

        $withdrawals = app(CategoryEntryWithdrawalService::class);
        $entry = collect([$match->home_entry_id, $match->away_entry_id])->first();
        $preview = $withdrawals->preview($category->id, $entry);
        $withdrawals->confirm($category->id, $entry, $f['admin'], 'Prueba', $preview['digest'], true,
            array_column($preview['proposed_not_played'], 'id'));
        $this->post(route('admin.categories.registrations.store', $category), ['player_id' => $late->id])
            ->assertRedirect()->assertSessionHas('error', GenerateLeagueScheduleService::COMPOSITION_CLOSED);
        $this->assertDatabaseMissing('category_registrations', ['player_id' => $late->id]);
    }

    public function test_two_eligible_entries_make_a_complete_source_after_validation(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $category = $f['category'];
        $this->courts();
        CategoryEntry::query()->whereKey([$f['entries'][2]->id, $f['entries'][3]->id])->delete();
        app(GenerateLeagueScheduleService::class)->generate($category->championship);
        $match = $this->firstGeneratedMatch($f['category']->id);
        $service = app(MatchResultService::class);
        $service->updateFromAdmin($match, $category->id, CarbonImmutable::parse($match->scheduled_date), $match->venue_id,
            'validated', $service->getTargetScore($match), 0, $f['admin'], AdministrativeMatchPrecondition::for($match));
        $source = app(LoadLeagueCompetitionSource::class)->read($category->id);
        $ids = [$f['entries'][0]->id, $f['entries'][1]->id];
        $this->assertSame('ready', $source->status);
        $this->assertSame(['S' => $ids, 'A' => $ids, 'E' => $ids, 'P' => $ids], $source->sets);
        $this->assertSame([$match->id], array_column($source->competition->rankingMatches, 'id'));
        $this->assertDatabaseCount('category_official_results', 0);
    }

    public function test_loader_rejects_a_validated_instrumented_fixture_without_revisions(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $this->courts();
        CategoryEntry::query()->whereKey([$f['entries'][2]->id, $f['entries'][3]->id])->delete();
        app(GenerateLeagueScheduleService::class)->generate($f['category']->championship);
        $match = $this->firstGeneratedMatch($f['category']->id);
        $service = app(MatchResultService::class);
        $service->updateFromAdmin($match, $f['category']->id, CarbonImmutable::parse($match->scheduled_date), $match->venue_id,
            'validated', $service->getTargetScore($match), 0, $f['admin'], AdministrativeMatchPrecondition::for($match));
        $this->assertSame('ready', app(LoadLeagueCompetitionSource::class)->read($f['category']->id)->status);

        DB::table('game_match_result_revisions')->where('game_match_id', $match->id)->delete();

        $this->assertSame('technical_failure', app(LoadLeagueCompetitionSource::class)->read($f['category']->id)->status);
    }

    public function test_loader_rejects_legacy_revision_coverage_on_a_manifested_fixture(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $this->courts();
        CategoryEntry::query()->whereKey([$f['entries'][2]->id, $f['entries'][3]->id])->delete();
        app(GenerateLeagueScheduleService::class)->generate($f['category']->championship);
        $match = $this->firstGeneratedMatch($f['category']->id);
        $service = app(MatchResultService::class);
        $service->updateFromAdmin($match, $f['category']->id, CarbonImmutable::parse($match->scheduled_date), $match->venue_id,
            'validated', $service->getTargetScore($match), 0, $f['admin'], AdministrativeMatchPrecondition::for($match));
        $this->assertSame('ready', app(LoadLeagueCompetitionSource::class)->read($f['category']->id)->status);

        $revision = (array) DB::table('game_match_result_revisions')->where('game_match_id', $match->id)->sole();
        $revision['generation_context'] = 'legacy_unproven';
        $revision['manifest_id'] = null;
        $revision['manifest_digest'] = null;
        unset($revision['id'], $revision['revision_digest']);
        DB::table('game_match_result_revisions')->where('game_match_id', $match->id)->update([
            'generation_context' => 'legacy_unproven', 'manifest_id' => null, 'manifest_digest' => null,
            'revision_digest' => ResultRevisionCanonicalJson::digest($revision),
        ]);

        $this->assertSame('technical_failure', app(LoadLeagueCompetitionSource::class)->read($f['category']->id)->status);
    }

    public function test_loader_rejects_revision_chain_that_does_not_start_at_generated_fixture_state(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $this->courts();
        CategoryEntry::query()->whereKey([$f['entries'][2]->id, $f['entries'][3]->id])->delete();
        app(GenerateLeagueScheduleService::class)->generate($f['category']->championship);
        $match = $this->firstGeneratedMatch($f['category']->id);
        DB::table('game_matches')->where('id', $match->id)->update(['status' => 'postponed']);
        $service = app(MatchResultService::class);
        $service->updateFromAdmin($match->fresh(), $f['category']->id, CarbonImmutable::parse($match->scheduled_date), $match->venue_id,
            'scheduled', null, null, $f['admin'], AdministrativeMatchPrecondition::for($match->fresh()));

        $this->assertSame('technical_failure', app(LoadLeagueCompetitionSource::class)->read($f['category']->id)->status);
    }

    public function test_loader_keeps_ambiguous_rounds_and_recognizes_exact_cup_metadata(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $this->courts();
        $category = $f['category'];
        app(GenerateLeagueScheduleService::class)->generate($category->championship);
        app(GenerateCupService::class)->generateSemifinals($category);
        $loader = app(LoadLeagueCompetitionSource::class);
        $source = $loader->read($category->id);
        $this->assertCount(4, $source->snapshot->rounds);
        $this->assertCount(6, $source->snapshot->matches);
        $this->assertTrue($source->competition->structurallyComplete);
        $round = Round::factory()->create(['category_id' => $category->id, 'type' => 'cup', 'phase' => null, 'stage' => null, 'order' => 17]);
        $source = $loader->read($category->id);
        $this->assertSame('sporting_blocker', $source->status);
        $this->assertContains($round->id, array_column($source->snapshot->rounds, 'id'));
        $this->assertFalse($source->competition->structurallyComplete);
    }

    public function test_legacy_boundary_must_precede_v3_preview_and_does_not_accredit_history(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $category = $f['category'];
        $entry = $f['entries'][0];
        $this->courts();
        $service = app(CategoryEntryWithdrawalService::class);
        $initial = $service->preview($category->id, $entry->id);
        $this->assertTrue($initial['requires_boundary']);
        $this->assertDatabaseCount('league_category_geneses', 0);
        $service->establishLegacyBoundary($category->id, $f['admin']);
        $preview = $service->preview($category->id, $entry->id);
        $this->assertFalse($preview['requires_boundary']);
        $this->assertNotSame($initial['digest'], $preview['digest']);
        foreach ([[3, $initial['digest']], [2, $preview['digest']]] as [$version, $digest]) {
            try {
                $service->confirm($category->id, $entry->id, $f['admin'], 'Justificación', $digest, true, [], confirmationVersion: $version);
                $this->fail('A stale context or a v2 contract cannot authorize a new withdrawal');
            } catch (CategoryEntryIntegrityException) {
                $this->assertDatabaseCount('category_entry_withdrawals', 0);
            }
        }
        $withdrawal = $service->confirm($category->id, $entry->id, $f['admin'], 'Justificación', $preview['digest'], true, []);
        $this->assertDatabaseHas('category_entry_withdrawal_observations', [
            'withdrawal_id' => $withdrawal->id, 'generation_context' => 'legacy_unproven', 'manifest_id' => null,
        ]);
        app(GenerateLeagueScheduleService::class)->generate($category->championship);
        $source = app(LoadLeagueCompetitionSource::class)->read($category->id);
        $this->assertSame('insufficient_provenance', $source->status);
        $this->assertSame([$withdrawal->id], $source->diagnostics['unproven_withdrawal_ids']);
        $this->assertNotContains($entry->id, $source->sets['P']);
    }

    public function test_global_player_deletion_preserves_a_league_entry_until_coordinated_removal(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $this->courts();
        $category = $f['category'];
        $generator = app(GenerateLeagueScheduleService::class);
        $generator->generate($category->championship);
        $player = $this->registeredPlayer($category);
        $entry = CategoryEntry::factory()->playerEntry()->create([
            'category_id' => $category->id, 'player_id' => $player->id, 'status' => 'approved',
        ]);
        $delete = route('admin.players.destroy', $player);
        $this->actingAs($f['admin'])->delete($delete)->assertSessionHas('error', CompetitiveHistoryDeletionBlockedException::MESSAGE);
        $this->assertModelExists($player);
        $this->assertModelExists($entry);
        $this->assertDatabaseCount('league_generation_manifests', 1);

        $entries = app(CategoryEntryService::class);
        $generator->changeComposition($category, fn ($lock) => $entries->deleteForPlayer($lock, $player->id), $f['admin']);
        $this->assertModelMissing($entry);
        $this->assertDatabaseCount('league_generation_manifests', 2);
        $this->delete($delete)->assertSessionHas('success');
        $this->assertModelMissing($player);
    }

    private function validateThenReset(GameMatch $fixture, array $f): void
    {
        $service = app(MatchResultService::class);
        foreach (['validated', 'scheduled'] as $status) {
            $match = $fixture->fresh();
            $service->updateFromAdmin($match, $f['category']->id, CarbonImmutable::parse($match->scheduled_date), $match->venue_id,
                $status, $status === 'validated' ? $service->getTargetScore($match) : null, $status === 'validated' ? 0 : null,
                $f['admin'], AdministrativeMatchPrecondition::for($match));
        }
    }

    private function courts(): void
    {
        foreach ([3, 4, 5] as $court) {
            Venue::factory()->create(['court_number' => $court]);
        }
    }

    private function firstGeneratedMatch(int $categoryId): GameMatch
    {
        $roundIds = DB::table('rounds')->where('category_id', $categoryId)->where('type', 'league')->pluck('id');

        return GameMatch::query()->whereIn('round_id', $roundIds)->orderBy('id')->firstOrFail();
    }
}
