<?php

namespace Tests\Concerns;

use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\GameMatch;
use App\Models\Round;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Synthetic SQL only. No domain result-revision writer is installed. */
trait CreatesResultRevisionFixtures
{
    protected function revisionMatch(?Category $category = null): GameMatch
    {
        $category ??= Category::factory()->create();
        $round = Round::factory()->create(['category_id' => $category->id, 'type' => 'league', 'phase' => 'league', 'stage' => 'matchday']);

        return GameMatch::factory()->create([
            'round_id' => $round->id,
            'home_entry_id' => CategoryEntry::factory()->playerEntry()->create(['category_id' => $category->id])->id,
            'away_entry_id' => CategoryEntry::factory()->playerEntry()->create(['category_id' => $category->id])->id,
            'scheduled_date' => null, 'venue_id' => null,
        ]);
    }

    protected function revisionRow(GameMatch $match, array $attributes = []): array
    {
        return array_replace([
            'category_id' => $match->round->category_id, 'game_match_id' => $match->id,
            'revision_sequence' => 1, 'previous_revision_sequence' => null, 'previous_revision_digest' => null,
            'coverage_kind' => 'first_observed', 'event_kind' => 'admin_set_result',
            'operation_id' => (string) Str::uuid(), 'command_digest' => hash('sha256', 'synthetic-command'),
            'generation_context' => 'legacy_unproven', 'manifest_id' => null, 'manifest_digest' => null,
            'cause_withdrawal_id' => null, 'cause_game_match_id' => null,
            'recorded_at' => '2026-11-15 10:00:00.123456', 'schema_version' => 1,
            'writer_version' => 'synthetic-sql-v1', 'actor_kind' => 'system',
            'actor_source_user_id' => null, 'actor_system_key' => 'isolated-sql-test', 'reason' => null,
            'before_state_payload' => '{"status":"scheduled"}', 'after_state_payload' => '{"status":"validated"}',
            'causal_payload' => '{"origin":"synthetic"}', 'revision_digest' => hash('sha256', (string) Str::uuid()),
        ], $attributes);
    }

    protected function insertRevision(GameMatch $match, array $attributes = []): array
    {
        $row = $this->revisionRow($match, $attributes);
        $row['id'] = DB::table('game_match_result_revisions')->insertGetId($row);

        return $row;
    }

    protected function withdrawalEvidence(GameMatch $match): array
    {
        $withdrawal = DB::table('category_entry_withdrawals')->insertGetId([
            'category_entry_id' => $match->home_entry_id, 'actor_user_id' => User::factory()->admin()->create()->id,
            'affected_player_id' => null, 'reason' => 'Synthetic fixture',
            'confirmed_digest' => hash('sha256', 'synthetic-preview'), 'withdrawn_at' => '2026-11-15 10:00:00',
        ]);
        $evidence = DB::table('category_entry_withdrawal_matches')->insertGetId([
            'withdrawal_id' => $withdrawal, 'game_match_id' => $match->id, 'action' => 'not_played',
            'previous_status' => 'scheduled',
        ]);

        return [$withdrawal, $evidence];
    }
}
