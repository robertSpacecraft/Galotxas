<?php

namespace App\Services\LeagueCompetition;

use App\Enums\ChampionshipType;
use App\Services\LeagueIncident\LeagueIncidentEvidence;

/**
 * Explicit read boundary, NOT a loader or proof of historical cohort ownership.
 * Rows use raw persisted column names and scalar values (no models/relations).
 * All lists are complete, including evidence with discordant references.
 *
 * A future loader must acquire category first, then official/competition locks,
 * participants and evidence, using current reads throughout. It must not reuse
 * an earlier REPEATABLE READ view or follow foreign references into other locks.
 */
final readonly class CompetitionSnapshot
{
    /**
     * Required domain projection, not a duplicate of the full database schema.
     * ? means nullable VALUE, never an optional key. Extra raw columns are allowed.
     * Strings deliberately retain legacy values for classification, not coercion.
     */
    public const SHAPES = [
        'entries' => ['category_id' => 'int', 'status' => 'string', 'entry_type' => 'string', 'player_id' => '?int', 'team_id' => '?int'],
        'rounds' => ['category_id' => 'int', 'name' => 'string', 'type' => 'string', 'phase' => '?string', 'stage' => '?string', 'order' => 'int'],
        'matches' => ['round_id' => 'int', 'venue_id' => '?int', 'scheduled_date' => '?string', 'home_entry_id' => '?int', 'away_entry_id' => '?int', 'status' => 'string', 'home_score' => '?int', 'away_score' => '?int', 'winner_entry_id' => '?int', 'submitted_by' => '?int', 'validated_by' => '?int'],
        'withdrawals' => ['category_entry_id' => 'int', 'actor_user_id' => 'int', 'affected_player_id' => '?int', 'reason' => 'string', 'confirmed_digest' => 'string', 'withdrawn_at' => 'string'],
        'withdrawalMatches' => ['withdrawal_id' => 'int', 'game_match_id' => 'int', 'action' => 'string', 'previous_status' => 'string', 'previous_home_score' => '?int', 'previous_away_score' => '?int', 'previous_winner_entry_id' => '?int', 'previous_submitted_by' => '?int', 'previous_validated_by' => '?int'],
        'teams' => ['category_id' => '?int', 'name' => 'string'],
        'members' => ['team_id' => 'int', 'player_id' => 'int', 'role_in_team' => '?string'],
        'players' => ['user_id' => '?int'],
        'reports' => ['game_match_id' => 'int', 'user_id' => 'int', 'player_id' => 'int', 'side' => 'string', 'home_score' => 'int', 'away_score' => 'int', 'status' => 'string', 'comment' => '?string'],
        'requests' => ['game_match_id' => 'int', 'user_id' => 'int', 'player_id' => 'int', 'side' => 'string', 'requested_scheduled_date' => 'string', 'requested_venue_id' => 'int', 'status' => 'string', 'comment' => '?string'],
        'incidentResolutions' => LeagueIncidentEvidence::ROW,
    ];

    /**
     * @param  list<array{id: int, category_id: int, status: string, entry_type: string, player_id: ?int, team_id: ?int}>  $entries
     * @param  list<array{id: int, category_id: int, name: string, type: string, phase: ?string, stage: ?string, order: int}>  $rounds  All category rounds, including recognized Cup and ambiguous metadata
     * @param  list<array{id: int, round_id: int, venue_id: ?int, scheduled_date: ?string, home_entry_id: ?int, away_entry_id: ?int, status: string, home_score: ?int, away_score: ?int, winner_entry_id: ?int, submitted_by: ?int, validated_by: ?int}>  $matches
     * @param  list<array<string, int|string|null>>  $withdrawals
     * @param  list<array<string, int|string|null>>  $withdrawalMatches
     * @param  list<array<string, int|string|null>>  $teams
     * @param  list<array<string, int|string|null>>  $members
     * @param  list<array<string, int|string|null>>  $players
     * @param  list<array<string, int|string|null>>  $reports
     * @param  list<array<string, int|string|null>>  $requests
     * @param  list<array<string, int|string|null>>  $incidentResolutions  G0.4 audited closures touching these fixtures
     */
    public function __construct(
        public int $categoryId,
        public ChampionshipType $type,
        public array $entries,
        public array $rounds,
        public array $matches,
        public array $withdrawals,
        public array $withdrawalMatches,
        public array $teams,
        public array $members,
        public array $players,
        public array $reports,
        public array $requests,
        public array $incidentResolutions = [],
    ) {
        foreach (self::SHAPES as $group => $shape) {
            self::validateRows($group, $this->$group, ['id' => 'int'] + $shape);
        }
    }

    /** @param array<string, string> $shape */
    private static function validateRows(string $group, array $rows, array $shape): void
    {
        if (! array_is_list($rows)) {
            throw new InvalidCompetitionSnapshot('snapshot_invalid_list', ['group' => $group]);
        }
        $ids = [];
        foreach ($rows as $index => $row) {
            $context = ['group' => $group, 'row_index' => $index];
            if (! is_array($row)) {
                throw new InvalidCompetitionSnapshot('snapshot_invalid_row', $context);
            }
            foreach ($shape as $column => $expected) {
                $fieldContext = $context + ['column' => $column, 'expected_type' => $expected];
                if (! array_key_exists($column, $row)) {
                    throw new InvalidCompetitionSnapshot('snapshot_missing_column', $fieldContext);
                }
                $value = $row[$column];
                $nullable = str_starts_with($expected, '?');
                $type = ltrim($expected, '?');
                if (! (($value === null && $nullable) || ($type === 'int' && is_int($value)) || ($type === 'string' && is_string($value)))) {
                    throw new InvalidCompetitionSnapshot('snapshot_invalid_column_type', $fieldContext + ['actual_type' => get_debug_type($value)]);
                }
            }
            if (isset($ids[$row['id']])) {
                throw new InvalidCompetitionSnapshot('snapshot_duplicate_id', $context + ['column' => 'id', 'id' => $row['id']]);
            }
            $ids[$row['id']] = true;
            foreach ($row as $column => $value) {
                if (! is_int($value) && ! is_string($value) && $value !== null) {
                    throw new InvalidCompetitionSnapshot('snapshot_invalid_scalar', $context + ['column' => (string) $column]);
                }
            }
        }
    }
}
