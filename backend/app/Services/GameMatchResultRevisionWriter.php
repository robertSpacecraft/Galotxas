<?php

namespace App\Services;

use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\ResultRevisionIntegrityException;
use App\Models\GameMatch;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionTransactionContext;
use App\Services\LeagueCompetition\InvalidCompetitionSnapshot;
use App\Services\LeagueCompetition\LeagueProvenance;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Internal, caller owns category/match locks and the entire sporting transaction. */
class GameMatchResultRevisionWriter
{
    public const STATE_SCHEMA = 'game-match-result-state-v1';

    public const WRITER = 'game-match-result-writer-v1';

    public const RESULT = ['home_score', 'away_score', 'winner_entry_id'];

    public const ACTORS = ['submitted_by', 'validated_by'];

    public const FIELDS = ['game_match_id', 'round_id', 'home_entry_id', 'away_entry_id', 'status', 'home_score', 'away_score', 'winner_entry_id', 'submitted_by', 'validated_by'];

    public const REPORT_FIELDS = ['id', 'side', 'user_id', 'player_id', 'home_score', 'away_score', 'status'];

    public const EVENTS = ['report_submitted', 'reports_agreed', 'reports_disagreed', 'admin_set_result', 'admin_validate_result', 'admin_correct_result', 'admin_reset_result', 'admin_status_changed', 'admin_attribution_changed', 'conflict_resolved', 'withdrawal_not_played', 'withdrawal_legacy_annulled'];

    public function __construct(private readonly LeagueProvenance $provenance) {}

    public function state(GameMatch $match, bool $lock = true): array
    {
        if ($lock) {
            $this->require(DB::transactionLevel() > 0);
        }
        $query = DB::table('game_matches')->where('id', $match->id);
        $columns = array_map(fn (string $field) => $field === 'game_match_id' ? 'id' : $field, self::FIELDS);
        $row = (array) ($lock ? $query->lockForUpdate() : $query)->firstOrFail($columns);
        $state = ['schema' => self::STATE_SCHEMA];
        foreach (self::FIELDS as $field) {
            $value = $row[$field === 'game_match_id' ? 'id' : $field];
            $state[$field] = $field === 'status' || $value === null ? $value : (int) $value;
        }
        $categoryId = $this->categoryId($state['round_id'], $lock);
        $entries = DB::table('category_entries')->whereIn('id', [$state['home_entry_id'], $state['away_entry_id']])->orderBy('id');
        $entries = ($lock ? $entries->lockForUpdate() : $entries)->get(['id', 'category_id']);
        $this->require($state['home_entry_id'] !== $state['away_entry_id'] && $entries->count() === 2
            && $entries->every(fn ($entry) => (int) $entry->category_id === $categoryId));
        $reports = DB::table('match_result_reports')->where('game_match_id', $match->id)->orderBy('id');
        $state['reports'] = ($lock ? $reports->lockForUpdate() : $reports)->get(self::REPORT_FIELDS)
            ->map(function ($row): array {
                $report = (array) $row;
                foreach (['id', 'user_id', 'player_id', 'home_score', 'away_score'] as $field) {
                    $report[$field] = $report[$field] === null ? null : (int) $report[$field];
                }

                return $report;
            })->all();

        $this->decodeState(ResultRevisionCanonicalJson::encode($state));

        return $state;
    }

    /** Must run before the first sporting write, including calendar-only writes. */
    public function before(GameMatch $match): array
    {
        $state = $this->state($match);
        $this->head($match, $state);

        return $state;
    }

    public function head(GameMatch $match, array $live, bool $lock = true): ?array
    {
        $chain = $this->verifiedChain($match, $live, $lock);

        return $chain[array_key_last($chain)] ?? null;
    }

    /**
     * Report that a verified revision established directly, or null. The live
     * state equals the head's after-state, so a head that matches also proves
     * that no later sporting intervention exists.
     */
    public static function directReportId(?array $revision): ?int
    {
        if ($revision === null || $revision['event_kind'] !== 'report_submitted') {
            return null;
        }
        $after = json_decode($revision['after_state_payload'], true, 512, JSON_THROW_ON_ERROR);

        return $after['status'] === 'validated' ? self::reportId($revision) : null;
    }

    public static function reportId(array $revision): ?int
    {
        return json_decode($revision['causal_payload'], true, 512, JSON_THROW_ON_ERROR)['details']['report_id'] ?? null;
    }

    public function verifiedChain(GameMatch $match, array $live, bool $lock = true): array
    {
        $this->require(! $lock || DB::transactionLevel() > 0);
        $categoryId = $this->categoryId($live['round_id'], $lock);
        $query = DB::table('game_match_result_revisions')->where('game_match_id', $match->id)->orderBy('revision_sequence');
        $rows = ($lock ? $query->lockForUpdate() : $query)->get();

        return $this->verifyJournal($rows, $categoryId, (int) $match->id, $live, $match, $lock);
    }

    /**
     * Verify the immutable prefix that was observed when Cup v2 was issued.
     * The terminal state and coordinates come from the frozen source.
     */
    public function verifyCupV2Prefix(int $categoryId, array $state, array $references): array
    {
        $state = $this->decodeState(ResultRevisionCanonicalJson::encode($state));
        $ids = array_column($references, 'id');
        $rows = DB::table('game_match_result_revisions')->whereIntegerInRaw('id', $ids)
            ->orderBy('revision_sequence')->get();
        $chain = $this->verifyJournal($rows, $categoryId, $state['game_match_id'], $state);
        $expected = array_map(fn (array $row): array => ['id' => $row['id'], 'digest' => $row['revision_digest']], $chain);
        $this->require(ResultRevisionCanonicalJson::encode($expected) === ResultRevisionCanonicalJson::encode($references));
        if ($chain === []) {
            $this->require($state === $this->initialCupState($state));
        } else {
            $this->require($chain[0]['before_state_payload'] === ResultRevisionCanonicalJson::encode($this->initialCupState($state)));
        }

        return $chain;
    }

    private function initialCupState(array $state): array
    {
        return array_replace($state, array_fill_keys([...self::RESULT, ...self::ACTORS], null), [
            'status' => 'scheduled', 'reports' => [],
        ]);
    }

    private function verifyJournal(iterable $rows, int $categoryId, int $matchId, array $live, ?GameMatch $match = null, bool $lock = false): array
    {
        $previous = null;
        $chain = [];
        $membership = null;
        foreach ($rows as $object) {
            $row = (array) $object;
            foreach (['id', 'category_id', 'game_match_id', 'revision_sequence', 'previous_revision_sequence', 'schema_version', 'manifest_id', 'cause_withdrawal_id', 'cause_game_match_id', 'actor_source_user_id'] as $key) {
                $row[$key] = $row[$key] === null ? null : (int) $row[$key];
            }
            $this->require($row['category_id'] === $categoryId && $row['game_match_id'] === $matchId
                && $row['schema_version'] === 1 && $row['writer_version'] === self::WRITER
                && in_array($row['event_kind'], self::EVENTS, true)
                && $row['actor_kind'] === 'user' && $row['actor_source_user_id'] > 0 && $row['actor_system_key'] === null
                && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $row['operation_id']) === 1
                && $row['revision_sequence'] === ($previous['revision_sequence'] ?? 0) + 1
                && $row['previous_revision_sequence'] === ($previous['revision_sequence'] ?? null)
                && $row['previous_revision_digest'] === ($previous['revision_digest'] ?? null)
                && $row['coverage_kind'] === ($previous === null ? 'first_observed' : 'continuous'));
            $before = $this->decodeState($row['before_state_payload']);
            $after = $this->decodeState($row['after_state_payload']);
            if ($match === null) {
                // Cup v2 gets its membership from the draw and has no League
                // withdrawal events. Never resolve a live membership here.
                $this->require($row['generation_context'] === 'legacy_unproven' && $row['cause_withdrawal_id'] === null
                    && ! str_starts_with($row['event_kind'], 'withdrawal_'));
                foreach (['round_id', 'home_entry_id', 'away_entry_id'] as $field) {
                    $this->require($before[$field] === $live[$field] && $after[$field] === $live[$field]);
                }
            }
            if ($row['generation_context'] === 'manifested_generation') {
                $membership ??= $this->membership($categoryId, $live, $lock);
                $this->require($membership !== null && $row['manifest_id'] === $membership['id']
                    && $row['manifest_digest'] === $membership['manifest_digest']
                    && array_intersect_key($before, array_flip(['round_id', 'home_entry_id', 'away_entry_id'])) === array_intersect_key($after, array_flip(['round_id', 'home_entry_id', 'away_entry_id']))
                    && $before['round_id'] === $live['round_id']
                    && $before['home_entry_id'] === $live['home_entry_id'] && $before['away_entry_id'] === $live['away_entry_id']);
            } else {
                $this->require($row['generation_context'] === 'legacy_unproven' && $row['manifest_id'] === null && $row['manifest_digest'] === null);
            }
            $causal = $this->decode($row['causal_payload']);
            $this->require($before['game_match_id'] === $matchId && $after['game_match_id'] === $matchId
                && ($previous === null || $previous['after_state_payload'] === $row['before_state_payload'])
                && ($causal['schema'] ?? null) === 'game-match-result-cause-v1'
                && $row['cause_game_match_id'] === ($row['cause_withdrawal_id'] === null ? null : $matchId)
                && $row['command_digest'] === $this->commandDigest($row['event_kind'], $row['actor_source_user_id'], $after, $causal));
            $changed = array_keys(array_filter($after, fn ($value, $key) => $before[$key] !== $value, ARRAY_FILTER_USE_BOTH));
            sort($changed, SORT_STRING);
            $this->require($changed !== [] && ($causal['changed_fields'] ?? null) === $changed);
            $this->assertEvent($row['event_kind'], $before, $after, $causal, $row['actor_source_user_id'], $previous);
            $this->assertArchiveCause($before, $after, $causal['details'], $categoryId, $row['actor_source_user_id'], $row['operation_id'], $row['reason']);
            if ($match === null) {
                $this->require(! isset($causal['details']['withdrawal_id']));
            } else {
                $this->assertWithdrawalCause($match, $row['event_kind'], $before, $after, $causal, $row['cause_withdrawal_id'], $row['actor_source_user_id'], $lock);
            }
            $expected = $row;
            unset($expected['id'], $expected['revision_digest']);
            $this->require(hash_equals(ResultRevisionCanonicalJson::digest($expected), $row['revision_digest']));
            $previous = $row;
            $chain[] = $row;
        }
        $this->require($previous === null || $previous['after_state_payload'] === ResultRevisionCanonicalJson::encode($live));

        return $chain;
    }

    public function append(
        GameMatch $match,
        array $before,
        string $event,
        User $actor,
        array $details = [],
        ?string $operationId = null,
        ?CompetitionTransactionContext $archiveTransaction = null,
    ): void {
        $this->require(DB::transactionLevel() > 0 && in_array($event, self::EVENTS, true) && $actor->id > 0);
        $this->require(($archiveTransaction !== null) === isset($details['archive_event_id']));
        $archiveTransaction?->assertActive();
        // The archive root already holds this container's competition locks
        // before locking Venue. Additional projections use its pinned RC view.
        $lock = $archiveTransaction === null;
        $head = $this->head($match, $before, $lock);
        $after = $this->state($match, $lock);
        $this->require($before !== $after);
        $changed = array_keys(array_filter($after, fn ($value, $key) => $before[$key] !== $value, ARRAY_FILTER_USE_BOTH));
        sort($changed, SORT_STRING);
        $causal = ['schema' => 'game-match-result-cause-v1', 'changed_fields' => $changed, 'details' => $details];
        $this->assertEvent($event, $before, $after, $causal, (int) $actor->id, $head);
        $withdrawalId = $details['withdrawal_id'] ?? null;
        $this->assertWithdrawalCause($match, $event, $before, $after, $causal, $withdrawalId, (int) $actor->id, $lock);
        $categoryId = $this->categoryId($after['round_id'], $lock);
        $membership = $this->membership($categoryId, $after, $lock);
        $operationId ??= (string) Str::uuid();
        $reason = isset($details['archive_event_id']) ? 'Archivo administrativo #'.$details['archive_event_id'].'.' : null;
        $this->assertArchiveCause($before, $after, $details, $categoryId, (int) $actor->id, $operationId, $reason);
        $row = [
            'category_id' => $categoryId, 'game_match_id' => (int) $match->id,
            'revision_sequence' => ($head['revision_sequence'] ?? 0) + 1,
            'previous_revision_sequence' => $head['revision_sequence'] ?? null,
            'previous_revision_digest' => $head['revision_digest'] ?? null,
            'coverage_kind' => $head === null ? 'first_observed' : 'continuous', 'event_kind' => $event,
            'operation_id' => $operationId,
            'command_digest' => $this->commandDigest($event, (int) $actor->id, $after, $causal),
            'generation_context' => $membership === null ? 'legacy_unproven' : 'manifested_generation',
            'manifest_id' => $membership['id'] ?? null, 'manifest_digest' => $membership['manifest_digest'] ?? null,
            'cause_withdrawal_id' => $withdrawalId, 'cause_game_match_id' => $withdrawalId === null ? null : (int) $match->id,
            'recorded_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'), 'schema_version' => 1,
            'writer_version' => self::WRITER, 'actor_kind' => 'user', 'actor_source_user_id' => (int) $actor->id,
            'actor_system_key' => null, 'reason' => $reason,
            'before_state_payload' => ResultRevisionCanonicalJson::encode($before),
            'after_state_payload' => ResultRevisionCanonicalJson::encode($after),
            'causal_payload' => ResultRevisionCanonicalJson::encode($causal),
        ];
        $row['revision_digest'] = ResultRevisionCanonicalJson::digest($row);
        DB::table('game_match_result_revisions')->insert($row);
    }

    public function classify(array $before, array $after): ?string
    {
        $removed = collect(self::RESULT)->contains(fn ($key) => $before[$key] !== null && $after[$key] === null);
        $hasBefore = collect(self::RESULT)->contains(fn ($key) => $before[$key] !== null);
        $hasAfter = collect(self::RESULT)->contains(fn ($key) => $after[$key] !== null);
        $changedResult = collect(self::RESULT)->contains(fn ($key) => $before[$key] !== $after[$key]);
        $changedStatus = $before['status'] !== $after['status'];
        $creation = ! $removed && ! $hasBefore && $hasAfter;
        $validation = ! $removed && ! $creation && $hasBefore && $before['status'] !== 'validated' && $after['status'] === 'validated'
            && $before['home_score'] !== null && $before['away_score'] !== null
            && $before['home_score'] === $after['home_score'] && $before['away_score'] === $after['away_score']
            && $after['winner_entry_id'] === ($after['home_score'] > $after['away_score'] ? $after['home_entry_id'] : $after['away_entry_id'])
            && ($before['winner_entry_id'] === null || $before['winner_entry_id'] === $after['winner_entry_id']);

        $correction = $changedResult && ! $removed && ! $creation && ! $validation;
        $status = $changedStatus && ! $removed && ! $creation && ! $validation && ! $correction;
        $attribution = ! $changedStatus && ! $changedResult && collect(self::ACTORS)->contains(fn ($key) => $before[$key] !== $after[$key]);

        return match (true) {
            $removed => 'admin_reset_result',
            $creation => 'admin_set_result',
            $validation => 'admin_validate_result',
            $correction => 'admin_correct_result',
            $status => 'admin_status_changed',
            $attribution => 'admin_attribution_changed',
            default => null,
        };
    }

    private function membership(int $category, array $state, bool $lock): ?array
    {
        try {
            return $this->provenance->membership($category, $state, $lock);
        } catch (CompetitionScopeIntegrityException|InvalidCompetitionSnapshot) {
            throw new ResultRevisionIntegrityException;
        }
    }

    private function commandDigest(string $event, int $actor, array $after, array $cause): string
    {
        return ResultRevisionCanonicalJson::digest(['schema' => 'game-match-result-command-v1', 'event' => $event, 'actor_user_id' => $actor, 'after' => $after, 'cause' => $cause]);
    }

    private function assertEvent(string $event, array $before, array $after, array $cause, int $actor, ?array $priorRevision): void
    {
        $keys = array_keys($cause);
        sort($keys);
        $this->require($keys === ['changed_fields', 'details', 'schema'] && is_array($cause['details']));
        $details = $cause['details'];
        if (str_starts_with($event, 'admin_')) {
            $this->require($event === $this->classify($before, $after) && $before['reports'] === $after['reports']);
            if (array_key_exists('archive_event_id', $details)) {
                $this->require($event === 'admin_status_changed' && is_int($details['archive_event_id']) && $details['archive_event_id'] > 0);
                unset($details['archive_event_id']);
                $this->require(count($details) === 2);
            }
            $this->require($details === [] || array_keys($details) === ['calendar_after', 'calendar_before'] || array_keys($details) === ['calendar_before', 'calendar_after']);
            foreach ($details as $calendar) {
                $keys = array_keys($calendar);
                sort($keys);
                $this->require($keys === ['scheduled_date', 'venue_id']
                    && ($calendar['scheduled_date'] === null || is_string($calendar['scheduled_date']))
                    && ($calendar['venue_id'] === null || is_int($calendar['venue_id'])));
            }

            return;
        }
        if ($event === 'conflict_resolved') {
            $this->require($details === [] && $before['status'] === 'under_review' && $after['status'] === 'validated'
                && $after['validated_by'] === $actor && $before['reports'] === $after['reports']);

            return;
        }
        if (str_starts_with($event, 'withdrawal_')) {
            $this->require(array_keys($details) === ['withdrawal_id'] && is_int($details['withdrawal_id'])
                && $before['reports'] === $after['reports']);

            return;
        }
        $this->require(array_keys($details) === ['report_id'] && is_int($details['report_id'])
            && count($after['reports']) === count($before['reports']) + 1);
        $old = collect($before['reports'])->keyBy('id');
        $new = collect($after['reports'])->filter(fn ($report) => ! $old->has($report['id']));
        $this->require($new->count() === 1);
        $report = $new->first();
        $this->require($report['id'] === $details['report_id'] && $report['user_id'] === $actor
            && count(array_unique(array_column($after['reports'], 'side'))) === count($after['reports']));
        // R1: a first report either waits for the rival (legacy) or validates the match itself.
        $direct = $event === 'report_submitted' && $after['status'] === 'validated';
        $status = match ($event) {
            'report_submitted' => $direct ? 'validated' : 'submitted', 'reports_agreed' => 'validated', 'reports_disagreed' => 'conflict',
            default => null,
        };
        $this->require($status !== null && collect($after['reports'])->every(fn ($r) => $r['status'] === $status));
        foreach ($after['reports'] as $row) {
            if ($old->has($row['id'])) {
                $previous = $old->get($row['id']);
                unset($previous['status'], $row['status']);
                $this->require(ResultRevisionCanonicalJson::encode($previous) === ResultRevisionCanonicalJson::encode($row));
            }
        }
        if ($direct) {
            $initial = array_replace($before, array_fill_keys([...self::RESULT, ...self::ACTORS], null), ['status' => 'scheduled', 'reports' => []]);
            $expected = array_replace($before, [
                'status' => 'validated', 'home_score' => $report['home_score'], 'away_score' => $report['away_score'],
                'winner_entry_id' => $report['home_score'] > $report['away_score'] ? $before['home_entry_id'] : $before['away_entry_id'],
                'submitted_by' => $actor, 'validated_by' => $actor, 'reports' => [$report],
            ]);
            $this->require($report['home_score'] !== $report['away_score']
                && ResultRevisionCanonicalJson::encode($before) === ResultRevisionCanonicalJson::encode($initial)
                && ResultRevisionCanonicalJson::encode($after) === ResultRevisionCanonicalJson::encode($expected));
        } elseif ($event === 'report_submitted') {
            $this->require(count($before['reports']) === 0 && $after['status'] === 'submitted'
                && $after['submitted_by'] === $actor && $after['validated_by'] === null
                && $after['home_score'] === null && $after['away_score'] === null && $after['winner_entry_id'] === null);
        } else {
            $this->require(count($before['reports']) === 1);
            $other = $before['reports'][0];
            $agreed = $report['home_score'] === $other['home_score'] && $report['away_score'] === $other['away_score'];
            $this->require($agreed === ($event === 'reports_agreed'));
            if ($before['status'] === 'validated') {
                // Only a dispute leaves a validated match, and only right after the rival's direct validation.
                $this->require(! $agreed && self::directReportId($priorRevision) === $other['id']);
            }
            if ($agreed) {
                $this->require($after['status'] === 'validated' && $after['home_score'] === $report['home_score'] && $after['away_score'] === $report['away_score']
                    && $after['submitted_by'] === $other['user_id'] && $after['validated_by'] === $actor
                    && $after['winner_entry_id'] === ($after['home_score'] > $after['away_score'] ? $after['home_entry_id'] : $after['away_entry_id']));
            } else {
                $this->require($after['status'] === 'under_review' && $after['submitted_by'] === null && $after['validated_by'] === null
                    && $after['home_score'] === null && $after['away_score'] === null && $after['winner_entry_id'] === null);
            }
        }
    }

    private function decode(string $json): array
    {
        try {
            $value = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            $this->require(is_array($value) && ResultRevisionCanonicalJson::encode($value) === $json);

            return $value;
        } catch (\JsonException|\InvalidArgumentException) {
            throw new ResultRevisionIntegrityException;
        }
    }

    private function decodeState(string $json): array
    {
        $state = $this->decode($json);
        $keys = array_keys($state);
        $expected = [...self::FIELDS, 'schema', 'reports'];
        sort($keys);
        sort($expected);
        $this->require($keys === $expected && $state['schema'] === self::STATE_SCHEMA && is_array($state['reports']) && array_is_list($state['reports']));
        foreach (self::FIELDS as $field) {
            $this->require($field === 'status' ? in_array($state[$field], ['scheduled', 'submitted', 'under_review', 'validated', 'postponed', 'cancelled'], true) : ($state[$field] === null || is_int($state[$field])));
        }
        foreach ($state['reports'] as $report) {
            $keys = array_keys($report);
            $expected = self::REPORT_FIELDS;
            sort($keys);
            sort($expected);
            $this->require($keys === $expected);
            $this->require(in_array($report['side'], ['home', 'away'], true)
                && in_array($report['status'], ['submitted', 'validated', 'conflict'], true));
            foreach (['id', 'user_id', 'player_id', 'home_score', 'away_score'] as $field) {
                $this->require(is_int($report[$field]) && $report[$field] >= ($field === 'home_score' || $field === 'away_score' ? 0 : 1));
            }
        }

        return $state;
    }

    private function assertArchiveCause(array $before, array $after, array $details, int $categoryId, int $actor, string $operation, ?string $reason): void
    {
        if (! isset($details['archive_event_id'])) {
            return;
        }

        // Immutable evidence can be read without taking a new parent lock.
        $event = DB::table('category_archive_events as events')
            ->join('category_archive_event_matches as fixtures', 'fixtures.archive_event_id', '=', 'events.id')
            ->where('events.id', $details['archive_event_id'])
            ->where('fixtures.game_match_id', $before['game_match_id'])
            ->first(['events.action', 'events.category_id', 'events.operation_id', 'events.actor_user_id',
                'fixtures.previous_status', 'fixtures.previous_scheduled_date', 'fixtures.previous_venue_id']);
        $calendar = $details['calendar_before'];
        $this->require($event !== null && $event->action === 'archived' && (int) $event->category_id === $categoryId
            && $event->operation_id === $operation && (int) $event->actor_user_id === $actor
            && $reason === 'Archivo administrativo #'.$details['archive_event_id'].'.'
            && $event->previous_status === $before['status'] && $before['status'] === 'scheduled'
            && $after === array_replace($before, ['status' => 'postponed']) && $before['reports'] === []
            && $calendar['scheduled_date'] === $event->previous_scheduled_date
            && $calendar['venue_id'] === ($event->previous_venue_id === null ? null : (int) $event->previous_venue_id)
            && $calendar === $details['calendar_after']);
    }

    private function assertWithdrawalCause(GameMatch $match, string $event, array $before, array $after, array $cause, ?int $withdrawalId, int $actor, bool $lock): void
    {
        if (! str_starts_with($event, 'withdrawal_')) {
            $this->require($withdrawalId === null && ! isset($cause['details']['withdrawal_id']));

            return;
        }
        $evidenceQuery = DB::table('category_entry_withdrawal_matches')->where('game_match_id', $match->id);
        $evidence = ($lock ? $evidenceQuery->lockForUpdate() : $evidenceQuery)->first();
        $withdrawalQuery = DB::table('category_entry_withdrawals')->where('id', $withdrawalId);
        $withdrawal = ($lock ? $withdrawalQuery->lockForUpdate() : $withdrawalQuery)->first();
        $entryQuery = DB::table('category_entries')->where('id', $withdrawal?->category_entry_id);
        $entry = ($lock ? $entryQuery->lockForUpdate() : $entryQuery)->first();
        $this->require($evidence !== null && $withdrawal !== null && $entry !== null
            && (int) $evidence->withdrawal_id === $withdrawalId && $event === 'withdrawal_'.$evidence->action
            && (int) $entry->category_id === $this->categoryId($before['round_id'], $lock)
            && in_array((int) $entry->id, [$before['home_entry_id'], $before['away_entry_id']], true)
            && (int) $withdrawal->actor_user_id === $actor
            && ($cause['details']['withdrawal_id'] ?? null) === $withdrawalId
            && $after['status'] === 'cancelled');
        foreach (['status', ...self::RESULT, ...self::ACTORS] as $key) {
            $value = $evidence->{'previous_'.$key};
            $value = $key === 'status' || $value === null ? $value : (int) $value;
            $this->require($before[$key] === $value && ($key === 'status' || $after[$key] === null));
        }
    }

    private function require(bool $condition): void
    {
        if (! $condition) {
            throw new ResultRevisionIntegrityException;
        }
    }

    private function categoryId(int $roundId, bool $lock): int
    {
        $query = DB::table('rounds')->where('id', $roundId);
        $round = ($lock ? $query->lockForUpdate() : $query)->first(['id', 'category_id']);
        $this->require($round !== null && (int) $round->category_id > 0);

        return (int) $round->category_id;
    }
}
