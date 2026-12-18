<?php

namespace Tests\Feature;

use App\Exceptions\LeagueOfficializationNotReadyException;
use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Models\CategoryEntry;
use App\Models\CategoryEntryWithdrawal;
use App\Models\CategoryEntryWithdrawalMatch;
use App\Models\GameMatch;
use App\Models\Round;
use App\Services\EvaluateLeagueOfficializationReadinessService;
use App\Services\EvaluateLegacyLeagueOfficializationReadinessService;
use App\Services\OfficializeLeagueResultService;
use App\Services\OfficialResultSourceDigestService;
use App\Services\ReopenLeagueResultService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\TestCase;

class LeagueOfficializationWithdrawalTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesOfficialLeagueFixture;
    use DatabaseTruncation;

    #[DataProvider('withdrawalStates')]
    public function test_readiness_and_direct_officialization_reject_withdrawals_without_changing_evidence(string $type, string $state): void
    {
        $fixture = $type === 'singles' ? $this->createReadySinglesLeague() : $this->createReadyDoublesLeague();
        $category = $fixture['category'];
        $entry = $fixture['entries']->first();
        $actor = $this->createActiveAdmin();
        $match = $fixture['matches']->first();

        if ($state === 'status alone') {
            $entry->update(['status' => 'withdrawn']);
        } elseif ($state === 'unscheduled withdrawn entrant') {
            // The other three still form a complete v1 league: this was a bypass.
            CategoryEntry::factory()->playerEntry()->create(['category_id' => $category->id, 'status' => 'withdrawn']);
        } elseif (in_array($state, ['before scheduling', 'record before scheduling'], true)) {
            foreach ($fixture['rounds'] as $round) {
                $round->delete();
            }
            if ($state === 'before scheduling') {
                $entry->update(['status' => 'withdrawn']);
            }
            $this->withdrawal($entry->id, $actor->id);
        } elseif ($state === 'record alone') {
            $this->withdrawal($entry->id, $actor->id);
        } else {
            // Foreign ownership deliberately prevents a local-entry-only guard
            // from finding this record. Neither FK nor CHECK forbids this.
            $foreign = $this->createReadySinglesLeague();
            $withdrawal = $this->withdrawal($foreign['entries']->first()->id, $actor->id);
            if ($state === 'cup fixture') {
                $round = Round::factory()->create([
                    'category_id' => $category->id, 'type' => 'cup', 'phase' => 'cup', 'stage' => 'semifinal',
                ]);
                $match = GameMatch::factory()->create([
                    'round_id' => $round->id, 'home_entry_id' => $entry->id,
                    'away_entry_id' => $fixture['entries']->last()->id,
                ]);
            }
            if ($state === 'previous winner in foreign evidence') {
                $match = $foreign['matches']->first();
                CategoryEntryWithdrawalMatch::create([
                    'withdrawal_id' => $withdrawal->id, 'game_match_id' => $match->id,
                    'action' => 'legacy_annulled', 'previous_status' => 'validated',
                    'previous_home_score' => 10, 'previous_away_score' => 0,
                    'previous_winner_entry_id' => $entry->id,
                ]);
            } else {
                CategoryEntryWithdrawalMatch::create([
                    'withdrawal_id' => $withdrawal->id, 'game_match_id' => $match->id,
                    'action' => 'not_played', 'previous_status' => 'scheduled',
                ]);
                // Restored validated fixtures and scheduled fixtures with
                // evidence are both inconsistent and must still fail closed.
                if ($state !== 'restored validated fixture') {
                    $match->update([
                        'status' => $state === 'scheduled fixture' ? 'scheduled' : 'cancelled',
                        'home_score' => null, 'away_score' => null, 'winner_entry_id' => null,
                        'submitted_by' => null, 'validated_by' => null,
                    ]);
                }
            }
        }

        $before = $this->evidence();
        $legacy = app(EvaluateLegacyLeagueOfficializationReadinessService::class)->evaluate($category);
        $this->assertFalse($legacy->isReady());
        $this->assertContains('withdrawals_require_v2', $legacy->reasonCodes());
        $readiness = app(EvaluateLeagueOfficializationReadinessService::class)->evaluate($category);
        $this->assertFalse($readiness->isReady());
        $this->assertNull($readiness->payload);
        $this->mock(OfficialResultSourceDigestService::class)->shouldNotReceive('leagueDigest');

        try {
            app(OfficializeLeagueResultService::class)->officialize($category, $actor);
            $this->fail('La Liga no puede emitir sin procedencia válida.');
        } catch (LeagueOfficializationNotReadyException $error) {
            $this->assertSame('insufficient_provenance', $readiness->status);
            $this->assertSame($readiness->reasonCodes(), $error->reasonCodes());
            $this->assertContains('league_manifest_missing', $error->reasonCodes());
        } catch (OfficialResultSourceIntegrityException) {
            $this->assertSame('technical_failure', $readiness->status);
        }

        $this->assertSame($before, $this->evidence());
        $this->assertDatabaseCount('category_official_results', 0);
        $this->assertDatabaseCount('category_official_league_rows', 0);
        $this->assertDatabaseCount('category_official_result_match_snapshots', 0);
    }

    public static function withdrawalStates(): array
    {
        $cases = [];
        foreach (['singles', 'doubles'] as $type) {
            foreach (['status alone', 'unscheduled withdrawn entrant', 'before scheduling', 'record before scheduling', 'record alone', 'scheduled fixture', 'cancelled fixture', 'restored validated fixture', 'cup fixture', 'previous winner in foreign evidence'] as $state) {
                $cases[$type.' / '.$state] = [$type, $state];
            }
        }

        return $cases;
    }

    public function test_unrelated_withdrawals_do_not_prevent_an_ordinary_v2_league(): void
    {
        $foreign = $this->createReadySinglesLeague();
        $actor = $this->createActiveAdmin();
        $entry = $foreign['entries']->first();
        $entry->update(['status' => 'withdrawn']);
        $withdrawal = $this->withdrawal($entry->id, $actor->id);
        CategoryEntryWithdrawalMatch::create([
            'withdrawal_id' => $withdrawal->id, 'game_match_id' => $foreign['matches']->first()->id,
            'action' => 'not_played', 'previous_status' => 'scheduled',
        ]);
        foreach ([$this->createReadySinglesLeague(instrumented: true), $this->createReadyDoublesLeague(instrumented: true)] as $fixture) {
            $readiness = app(EvaluateLeagueOfficializationReadinessService::class)->evaluate($fixture['category']);
            $this->assertTrue($readiness->isReady());
            $result = app(OfficializeLeagueResultService::class)->officialize($fixture['category'], $actor);
            $this->assertSame(1, $result->version);
            $this->assertCount(3, $result->leagueRows);
            $this->assertCount(3, $result->matchSnapshots);
        }
    }

    public function test_admin_post_rechecks_withdrawal_record_after_a_ready_page(): void
    {
        $fixture = $this->createReadySinglesLeague(instrumented: true);
        $actor = $this->createActiveAdmin();
        $this->actingAs($actor)->get(route('admin.categories.show', $fixture['category']))
            ->assertOk()->assertSee('Lista para oficializar');
        $this->withdrawal($fixture['entries']->first()->id, $actor->id);

        $message = 'Hay retiradas cuya procedencia es insuficiente para oficializar la Liga.';
        $this->actingAs($actor)->post(route('admin.categories.official-results.league.officialize', $fixture['category']))
            ->assertRedirect(route('admin.categories.show', $fixture['category']))
            ->assertSessionHas('official_result_issues', fn (array $issues): bool => in_array($message, $issues, true));
        $this->actingAs($actor)->get(route('admin.categories.show', $fixture['category']))
            ->assertOk()->assertSee($message);
        $this->assertDatabaseCount('category_official_results', 0);
    }

    public function test_rejection_after_reopening_preserves_the_original_v1_digest_and_snapshots(): void
    {
        $fixture = $this->createReadySinglesLeague();
        $actor = $this->createActiveAdmin();
        $original = $this->seedHistoricalLeagueResult($fixture['category'], $actor);
        $digest = $original->source_digest;
        $rows = $original->leagueRows->map->getAttributes()->all();
        $matches = $original->matchSnapshots->map->getAttributes()->all();
        app(ReopenLeagueResultService::class)->reopen($fixture['category'], $actor, 'Revisión administrativa');
        $this->withdrawal($fixture['entries']->first()->id, $actor->id);

        try {
            app(OfficializeLeagueResultService::class)->officialize($fixture['category'], $actor);
            $this->fail('La reapertura no debe permitir otra fuente v1 con retiradas.');
        } catch (LeagueOfficializationNotReadyException $exception) {
            $this->assertContains('league_unproven_withdrawal', $exception->reasonCodes());
        }
        $original->refresh();
        $this->assertSame($digest, $original->source_digest);
        $this->assertSame($rows, $original->leagueRows->map->getAttributes()->all());
        $this->assertSame($matches, $original->matchSnapshots->map->getAttributes()->all());
        $this->assertDatabaseCount('category_official_results', 1);
    }

    private function withdrawal(int $entryId, int $actorId): CategoryEntryWithdrawal
    {
        return CategoryEntryWithdrawal::create([
            'category_entry_id' => $entryId, 'actor_user_id' => $actorId,
            'reason' => 'Evidencia de retirada', 'confirmed_digest' => str_repeat('a', 64), 'withdrawn_at' => now(),
        ]);
    }

    private function evidence(): array
    {
        $evidence = [];
        foreach (['category_entries', 'game_matches', 'category_entry_withdrawals', 'category_entry_withdrawal_matches'] as $table) {
            $evidence[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
        }

        return $evidence;
    }
}
