<?php

namespace Tests\Unit;

use App\Services\GameMatchResultRevisionWriter;
use App\Services\LeagueCompetition\LeagueProvenance;
use App\Services\OfficialResultActorSnapshotService;
use App\Services\UnicodeTextService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ResultRevisionClassificationTest extends TestCase
{
    #[DataProvider('boundaries')]
    public function test_final_exclusive_predicates(array $before, array $after, ?string $event): void
    {
        $empty = ['home_entry_id' => 1, 'away_entry_id' => 2, 'status' => 'scheduled', 'home_score' => null, 'away_score' => null, 'winner_entry_id' => null, 'submitted_by' => null, 'validated_by' => null];
        $provenance = new LeagueProvenance(new OfficialResultActorSnapshotService(new UnicodeTextService));
        $this->assertSame($event, (new GameMatchResultRevisionWriter($provenance))->classify(array_replace($empty, $before), array_replace($empty, $after)));
    }

    public static function boundaries(): iterable
    {
        $score = ['home_score' => 10, 'away_score' => 0];
        $validated = [...$score, 'winner_entry_id' => 1, 'status' => 'validated', 'submitted_by' => 3, 'validated_by' => 4];
        yield 'no-op' => [[], [], null];
        yield 'attribution' => [[], ['submitted_by' => 3], 'admin_attribution_changed'];
        yield 'same attribution' => [['submitted_by' => 3], ['submitted_by' => 3], null];
        yield 'already validated attribution' => [$validated, array_replace($validated, ['validated_by' => 5]), 'admin_attribution_changed'];
        yield 'already validated unchanged' => [$validated, $validated, null];
        yield 'set and validate' => [[], $validated, 'admin_set_result'];
        yield 'set submitted zero' => [[], [...$score, 'status' => 'submitted'], 'admin_set_result'];
        yield 'derive winner' => [[...$score, 'status' => 'submitted'], $validated, 'admin_validate_result'];
        yield 'same winner validate' => [[...$score, 'winner_entry_id' => 1, 'status' => 'submitted'], $validated, 'admin_validate_result'];
        yield 'correct wrong winner validate' => [[...$score, 'winner_entry_id' => 2, 'status' => 'submitted'], $validated, 'admin_correct_result'];
        yield 'correct score validate' => [[...$score, 'away_score' => 1, 'status' => 'submitted'], $validated, 'admin_correct_result'];
        yield 'correct validated' => [$validated, array_replace($validated, ['away_score' => 1]), 'admin_correct_result'];
        yield 'reset validated' => [$validated, [], 'admin_reset_result'];
        yield 'reset pending' => [[...$score, 'status' => 'submitted'], [], 'admin_reset_result'];
        yield 'zero removal' => [['away_score' => 0], [], 'admin_reset_result'];
        yield 'winner removal' => [['winner_entry_id' => 1], [], 'admin_reset_result'];
        yield 'partial nullable removal' => [['home_score' => 10], ['away_score' => 0], 'admin_reset_result'];
        yield 'nullable home and existing zero is correction' => [['away_score' => 0, 'status' => 'submitted'], $validated, 'admin_correct_result'];
        yield 'nullable away and existing home is correction' => [['home_score' => 10, 'status' => 'submitted'], $validated, 'admin_correct_result'];
        foreach (['scheduled', 'submitted', 'under_review', 'postponed', 'cancelled'] as $from) {
            foreach (['scheduled', 'submitted', 'under_review', 'postponed', 'cancelled'] as $to) {
                yield "$from empty to $to" => [['status' => $from, 'submitted_by' => 3], ['status' => $to], $from === $to ? 'admin_attribution_changed' : 'admin_status_changed'];
            }
        }
    }
}
