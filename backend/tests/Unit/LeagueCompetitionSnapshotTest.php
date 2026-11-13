<?php

namespace Tests\Unit;

use App\Enums\ChampionshipType;
use App\Services\LeagueCompetition\CompetitionSnapshot;
use App\Services\LeagueCompetition\InvalidCompetitionSnapshot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LeagueCompetitionSnapshotTest extends TestCase
{
    #[DataProvider('columns')]
    public function test_every_required_column_is_distinct_from_a_nullable_value(string $group, string $column): void
    {
        $data = self::completeData();
        unset($data[$group][0][$column]);
        try {
            new CompetitionSnapshot(...$data);
            $this->fail('Missing columns must reject the entire snapshot.');
        } catch (InvalidCompetitionSnapshot $e) {
            $this->assertSame('snapshot_missing_column', $e->issue->code);
            $this->assertSame($group, $e->issue->context['group']);
            $this->assertSame(0, $e->issue->context['row_index']);
            $this->assertSame($column, $e->issue->context['column']);
            $this->assertSame($e->issue->code, $e->getMessage());
        }
    }

    #[DataProvider('columns')]
    public function test_every_required_column_validates_its_value_type(string $group, string $column): void
    {
        $data = self::completeData();
        $data[$group][0][$column] = true;
        try {
            new CompetitionSnapshot(...$data);
            $this->fail('Invalid types must reject the entire snapshot.');
        } catch (InvalidCompetitionSnapshot $e) {
            $this->assertSame('snapshot_invalid_column_type', $e->issue->code);
            $this->assertSame($group, $e->issue->context['group']);
            $this->assertSame($column, $e->issue->context['column']);
            $this->assertSame('bool', $e->issue->context['actual_type']);
        }
    }

    public static function columns(): iterable
    {
        foreach (self::completeData() as $group => $rows) {
            if (! is_array($rows)) {
                continue;
            }
            foreach (array_keys($rows[0]) as $column) {
                yield "$group.$column" => [$group, $column];
            }
        }
    }

    public function test_legacy_strings_nullable_values_and_extra_raw_columns_are_preserved(): void
    {
        $data = self::completeData();
        $data['entries'][0]['status'] = 'pending';
        $data['rounds'][0]['phase'] = null;
        $data['rounds'][0]['stage'] = null;
        $data['matches'][0]['validated_by'] = null;
        $data['members'][0]['role_in_team'] = null;
        $data['teams'][0]['category_id'] = null;
        $data['players'][0]['user_id'] = null;
        $data['players'][0]['legacy_extra'] = 'retained';
        $snapshot = new CompetitionSnapshot(...$data);
        foreach ($data as $key => $value) {
            $this->assertSame($value, $snapshot->$key);
        }
    }

    #[DataProvider('malformedInputs')]
    public function test_malformed_groups_and_scalars_have_structured_errors(string $case, string $code): void
    {
        $data = self::completeData();
        switch ($case) {
            case 'list': $data['entries'] = [2 => $data['entries'][0]];
                break;
            case 'row': $data['entries'][0] = null;
                break;
            case 'duplicate': $data['entries'][] = $data['entries'][0];
                break;
            case 'extra object': $data['entries'][0]['extra'] = new \stdClass;
                break;
            case 'numeric string': $data['entries'][0]['id'] = '1';
                break;
            case 'null required': $data['withdrawals'][0]['actor_user_id'] = null;
                break;
            case 'date object': $data['withdrawals'][0]['withdrawn_at'] = new \DateTimeImmutable;
                break;
            case 'score string': $data['matches'][0]['home_score'] = '10';
                break;
        }
        try {
            new CompetitionSnapshot(...$data);
            $this->fail('Malformed input must reject the entire snapshot.');
        } catch (InvalidCompetitionSnapshot $e) {
            $this->assertSame($code, $e->issue->code);
        }
    }

    public static function malformedInputs(): iterable
    {
        yield ['list', 'snapshot_invalid_list'];
        yield ['row', 'snapshot_invalid_row'];
        yield ['duplicate', 'snapshot_duplicate_id'];
        yield ['extra object', 'snapshot_invalid_scalar'];
        foreach (['numeric string', 'null required', 'date object', 'score string'] as $case) {
            yield [$case, 'snapshot_invalid_column_type'];
        }
    }

    private static function completeData(): array
    {
        return [
            'categoryId' => 1, 'type' => ChampionshipType::SINGLES,
            'entries' => [['id' => 1, 'category_id' => 1, 'entry_type' => 'player', 'player_id' => 1, 'team_id' => null, 'status' => 'approved']],
            'rounds' => [['id' => 1, 'category_id' => 1, 'name' => 'Jornada 1', 'order' => 1, 'type' => 'league', 'phase' => 'league', 'stage' => 'matchday']],
            'matches' => [['id' => 1, 'round_id' => 1, 'venue_id' => null, 'scheduled_date' => null, 'home_entry_id' => 1, 'away_entry_id' => 2, 'status' => 'validated', 'home_score' => 10, 'away_score' => 0, 'winner_entry_id' => 1, 'submitted_by' => null, 'validated_by' => null]],
            'withdrawals' => [['id' => 1, 'category_entry_id' => 1, 'actor_user_id' => 1, 'affected_player_id' => null, 'reason' => 'Retirada', 'confirmed_digest' => str_repeat('a', 64), 'withdrawn_at' => '2026-11-13 10:00:00']],
            'withdrawalMatches' => [['id' => 1, 'withdrawal_id' => 1, 'game_match_id' => 1, 'action' => 'not_played', 'previous_status' => 'scheduled', 'previous_home_score' => null, 'previous_away_score' => null, 'previous_winner_entry_id' => null, 'previous_submitted_by' => null, 'previous_validated_by' => null]],
            'teams' => [['id' => 1, 'category_id' => 1, 'name' => 'Pareja']],
            'members' => [['id' => 1, 'team_id' => 1, 'player_id' => 1, 'role_in_team' => 'front']],
            'players' => [['id' => 1, 'user_id' => 1]],
            'reports' => [['id' => 1, 'game_match_id' => 1, 'user_id' => 1, 'player_id' => 1, 'side' => 'home', 'home_score' => 10, 'away_score' => 0, 'status' => 'validated', 'comment' => null]],
            'requests' => [['id' => 1, 'game_match_id' => 1, 'user_id' => 1, 'player_id' => 1, 'side' => 'home', 'requested_scheduled_date' => '2026-11-13 10:00:00', 'requested_venue_id' => 1, 'status' => 'submitted', 'comment' => null]],
        ];
    }
}
