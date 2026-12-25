<?php

namespace Tests\Feature;

use App\Exceptions\ResultRevisionIntegrityException;
use App\Models\User;
use App\Services\GameMatchResultRevisionWriter;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesLeagueProvenanceFixtures;
use Tests\Concerns\CreatesResultRevisionFixtures;
use Tests\TestCase;

class GameMatchResultRevisionWriterTest extends TestCase
{
    use CreatesLeagueProvenanceFixtures;
    use CreatesResultRevisionFixtures;
    use RefreshDatabase;

    public function test_first_observed_and_continuous_are_atomic_and_detect_live_drift(): void
    {
        $match = $this->revisionMatch();
        $actor = User::factory()->admin()->create();
        $writer = app(GameMatchResultRevisionWriter::class);
        foreach (['postponed', 'scheduled'] as $status) {
            DB::transaction(function () use ($writer, $match, $actor, $status): void {
                $before = $writer->before($match);
                $match->update(['status' => $status]);
                $writer->append($match, $before, 'admin_status_changed', $actor);
            });
        }
        $rows = DB::table('game_match_result_revisions')->orderBy('revision_sequence')->get();
        $this->assertSame(['first_observed', 'continuous'], $rows->pluck('coverage_kind')->all());
        $this->assertSame($rows[0]->revision_digest, $rows[1]->previous_revision_digest);
        $this->assertSame($rows[0]->after_state_payload, $rows[1]->before_state_payload);
        $match->update(['status' => 'cancelled']);
        $this->expectException(ResultRevisionIntegrityException::class);
        $writer->before($match);
    }

    public function test_failed_insert_rolls_back_live_write(): void
    {
        $match = $this->revisionMatch();
        $actor = User::factory()->admin()->create();
        $writer = app(GameMatchResultRevisionWriter::class);
        try {
            DB::transaction(function () use ($writer, $match, $actor): void {
                $before = $writer->before($match);
                $match->update(['status' => 'postponed']);
                $writer->append($match, $before, 'admin_status_changed', $actor, operationId: 'invalid');
            });
            $this->fail('Expected SQL rejection');
        } catch (QueryException) {
            $this->assertSame('scheduled', $match->fresh()->status->value);
            $this->assertDatabaseCount('game_match_result_revisions', 0);
        }
    }

    public function test_bad_digest_blocks_before_mutation(): void
    {
        $match = $this->revisionMatch();
        $this->insertRevision($match);
        $this->expectException(ResultRevisionIntegrityException::class);
        app(GameMatchResultRevisionWriter::class)->before($match);
    }

    public function test_unverifiable_manifest_cannot_be_used_to_append_a_fixture_revision(): void
    {
        $match = $this->revisionMatch();
        $this->manifest($this->genesis($match->round->category));
        $writer = app(GameMatchResultRevisionWriter::class);
        $before = $writer->before($match);
        $this->expectException(ResultRevisionIntegrityException::class);
        try {
            DB::transaction(function () use ($match, $writer, $before): void {
                $match->update(['status' => 'postponed']);
                $writer->append($match, $before, 'admin_status_changed', User::factory()->admin()->create());
            });
        } finally {
            $this->assertDatabaseMissing('game_match_result_revisions', ['game_match_id' => $match->id]);
            $this->assertSame($before['status'], $match->fresh()->status->value);
        }
    }
}
