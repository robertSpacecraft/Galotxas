<?php

namespace App\Services\LeagueIncident;

use App\Services\ResultRevisionCanonicalJson as Json;
use Carbon\CarbonImmutable;
use JsonException;
use Throwable;

/**
 * Pure coverage rules shared by the resolution writer, the League withdrawal,
 * the classifier and the v2 source. A resolution covers exactly one evidence
 * row, by identity and by value: it never authorizes ignoring another row.
 */
final class LeagueIncidentEvidence
{
    public const SCHEMA = 'league-incident-evidence-v1';

    public const REPORT = 'result_report';

    public const REQUEST = 'reschedule_request';

    public const TYPES = [self::REPORT, self::REQUEST];

    public const FIELDS = [
        self::REPORT => ['id' => 'int', 'game_match_id' => 'int', 'user_id' => 'int', 'player_id' => 'int', 'side' => 'string',
            'home_score' => 'int', 'away_score' => 'int', 'status' => 'string'],
        self::REQUEST => ['id' => 'int', 'game_match_id' => 'int', 'user_id' => 'int', 'player_id' => 'int', 'side' => 'string',
            'requested_scheduled_date' => 'string', 'requested_venue_id' => 'int', 'status' => 'string'],
    ];

    /** Raw projection of resolution rows, as stored. */
    public const ROW = [
        'operation_id' => 'string', 'category_id' => 'int', 'game_match_id' => 'int', 'evidence_type' => 'string',
        'result_report_id' => '?int', 'reschedule_request_id' => '?int', 'revision_sequence' => 'int',
        'revision_digest' => '?string', 'evidence_payload' => 'string', 'evidence_digest' => 'string',
        'resolved_at' => 'string',
    ];

    /**
     * Columns of game_match_result_revisions needed to verify an anchor
     * against the journal (G0.5b-FIX2 M01). `recorded_at` only feeds the
     * temporal diagnostics; it never decides acceptance.
     */
    public const ANCHOR_SHAPE = [
        'category_id' => 'int', 'game_match_id' => 'int', 'revision_sequence' => 'int', 'revision_digest' => 'string',
        'event_kind' => 'string', 'cause_withdrawal_id' => '?int', 'causal_payload' => 'string',
        'before_state_payload' => 'string', 'after_state_payload' => 'string', 'recorded_at' => 'string',
    ];

    /** Canonical value of one report/request. Comments stay in the immutable original row. */
    public static function payload(string $type, array $row): array
    {
        $payload = ['schema' => self::SCHEMA, 'type' => $type];
        foreach (self::FIELDS[$type] as $field => $kind) {
            $value = $row[$field] ?? null;
            $payload[$field] = $kind === 'int' && is_string($value) && (string) (int) $value === $value ? (int) $value : $value;
        }

        return $payload;
    }

    public static function evidenceId(array $resolution): ?int
    {
        return match ($resolution['evidence_type']) {
            self::REPORT => $resolution['result_report_id'],
            self::REQUEST => $resolution['reschedule_request_id'],
            default => null,
        };
    }

    /** Integrity of one stored row: digest, schema, declared identity and membership. */
    public static function intact(array $resolution): bool
    {
        $type = $resolution['evidence_type'];
        if (! in_array($type, self::TYPES, true) || hash('sha256', $resolution['evidence_payload']) !== $resolution['evidence_digest']) {
            return false;
        }
        try {
            $payload = json_decode($resolution['evidence_payload'], true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        return is_array($payload) && Json::encode($payload) === $resolution['evidence_payload']
            && self::validPayload($payload) && $payload['type'] === $type
            && $payload['id'] === self::evidenceId($resolution) && $payload['game_match_id'] === $resolution['game_match_id']
            && ($resolution['revision_sequence'] === 0) === ($resolution['revision_digest'] === null);
    }

    public static function validPayload(mixed $payload): bool
    {
        if (! is_array($payload) || ($payload['schema'] ?? null) !== self::SCHEMA || ! in_array($payload['type'] ?? null, self::TYPES, true)) {
            return false;
        }
        $fields = self::FIELDS[$payload['type']];
        if (count($payload) !== count($fields) + 2) {
            return false;
        }
        foreach ($fields as $field => $kind) {
            if (! array_key_exists($field, $payload)
                || ! ($kind === 'int' ? is_int($payload[$field]) && $payload[$field] >= 0 : is_string($payload[$field]) && $payload[$field] !== '')) {
                return false;
            }
        }

        return $payload['id'] > 0 && $payload['game_match_id'] > 0 && in_array($payload['side'], ['home', 'away'], true);
    }

    /**
     * Evaluate one fixture. Resolutions are those whose match or evidence
     * identity touches the fixture. Returns covered IDs per type and whether
     * any resolution is incomplete, foreign or discordant. With $revisions,
     * the causal anchor of each touching resolution is verified as well.
     *
     * @return array{report_ids: list<int>, request_ids: list<int>, inconsistent: bool}
     */
    public static function coverage(int $categoryId, int $matchId, array $reports, array $requests, array $resolutions, ?array $revisions = null): array
    {
        $live = [
            self::REPORT => array_column(array_filter($reports, fn (array $row) => $row['game_match_id'] === $matchId), null, 'id'),
            self::REQUEST => array_column(array_filter($requests, fn (array $row) => $row['game_match_id'] === $matchId), null, 'id'),
        ];
        $covered = [self::REPORT => [], self::REQUEST => []];
        $inconsistent = false;
        foreach ($resolutions as $resolution) {
            $type = $resolution['evidence_type'];
            $evidenceId = self::evidenceId($resolution);
            $touches = $resolution['game_match_id'] === $matchId || ($evidenceId !== null && isset($live[$type][$evidenceId]));
            if (! $touches) {
                continue;
            }
            $row = $evidenceId === null ? null : ($live[$type][$evidenceId] ?? null);
            if ($resolution['category_id'] !== $categoryId || $resolution['game_match_id'] !== $matchId || $row === null
                || ! self::intact($resolution) || isset($covered[$type][$evidenceId])
                || $resolution['evidence_payload'] !== Json::encode(self::payload($type, $row))
                || ($revisions !== null && ! self::anchored($resolution, $revisions))) {
                $inconsistent = true;

                continue;
            }
            $covered[$type][$evidenceId] = true;
        }
        $reportIds = array_keys($covered[self::REPORT]);
        $requestIds = array_keys($covered[self::REQUEST]);
        sort($reportIds);
        sort($requestIds);

        return ['report_ids' => $reportIds, 'request_ids' => $requestIds, 'inconsistent' => $inconsistent];
    }

    /**
     * G0.5b-FIX2 M01: structural and causal validity of a resolution anchor,
     * decided only from the match's own revision journal, never from clocks.
     *
     * - Shape: sequence 0 iff no digest. A positive sequence names an existing
     *   revision of the same category and match with the stored digest.
     * - Withdrawal precedence: the writer refuses a withdrawn side, so every
     *   withdrawal revision of the match follows the anchor.
     * - Report prefix: a closed report exists in the anchored prefix. The
     *   revision that introduced it (if journaled) is not after the anchor, and
     *   the anchored state, or the state before the first revision for anchor
     *   0, already contains it.
     *
     * Later revisions never invalidate a legitimate earlier anchor. The stored
     * data cannot prove retrospectively that the anchor was the exact head at
     * resolution time; the writer captures it under the match lock.
     *
     * @param  list<array<string, mixed>>  $revisions  rows with ANCHOR_SHAPE, any matches
     */
    public static function anchored(array $resolution, array $revisions): bool
    {
        $sequence = $resolution['revision_sequence'] ?? null;
        $digest = $resolution['revision_digest'] ?? null;
        if (! is_int($sequence) || $sequence < 0 || ($sequence === 0) !== ($digest === null)) {
            return false;
        }
        try {
            $chain = self::chain($resolution['game_match_id'], $revisions);
        } catch (Throwable) {
            return false;
        }
        if ($chain === null) {
            return false;
        }
        if ($sequence > 0) {
            $anchor = $chain[$sequence] ?? null;
            if ($anchor === null || $anchor['category_id'] !== $resolution['category_id'] || $anchor['revision_digest'] !== $digest) {
                return false;
            }
        }
        foreach ($chain as $position => $revision) {
            if ($revision['withdrawal'] && $position <= $sequence) {
                return false;
            }
        }
        if (($resolution['evidence_type'] ?? null) !== self::REPORT) {
            return true;
        }
        $reportId = $resolution['result_report_id'] ?? null;
        $introduced = array_keys(array_filter($chain, fn (array $revision): bool => $revision['report_id'] === $reportId));
        if (! is_int($reportId) || count($introduced) > 1 || ($introduced !== [] && $introduced[0] > $sequence)) {
            return false;
        }
        $prefix = $sequence > 0 ? $chain[$sequence]['after_reports'] : ($chain[1]['before_reports'] ?? null);

        return $prefix === null || in_array($reportId, $prefix, true);
    }

    /**
     * Non-blocking clock diagnostics of an anchor. Writes on one match are
     * serialized by its lock, so these only reveal clock discontinuities or
     * stale anchors; neither can be proven from the stored timestamps.
     *
     * @return list<string>
     */
    public static function temporalDiagnostics(array $resolution, array $revisions): array
    {
        try {
            $resolvedAt = CarbonImmutable::parse((string) $resolution['resolved_at'], config('app.timezone'));
            $chain = self::chain($resolution['game_match_id'], $revisions) ?? [];
            $sequence = (int) $resolution['revision_sequence'];
            $diagnostics = [];
            $anchor = $chain[$sequence] ?? null;
            if ($anchor !== null && CarbonImmutable::parse($anchor['recorded_at'], 'UTC')->greaterThan($resolvedAt)) {
                $diagnostics[] = 'anchor_recorded_after_resolution';
            }
            $next = $chain[$sequence + 1] ?? null;
            if ($next !== null && CarbonImmutable::parse($next['recorded_at'], 'UTC')->lessThan($resolvedAt)) {
                $diagnostics[] = 'later_revision_recorded_before_resolution';
            }
        } catch (Throwable) {
            return ['unreadable_timestamps'];
        }

        return $diagnostics;
    }

    /**
     * The match's revisions keyed by sequence with the causal facts the anchor
     * needs, or null when a sequence repeats.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private static function chain(int $matchId, array $revisions): ?array
    {
        $chain = [];
        foreach ($revisions as $revision) {
            if ((int) $revision['game_match_id'] !== $matchId) {
                continue;
            }
            $position = (int) $revision['revision_sequence'];
            if (isset($chain[$position])) {
                return null;
            }
            $details = json_decode((string) $revision['causal_payload'], true, 16, JSON_THROW_ON_ERROR)['details'] ?? [];
            $reports = fn (string $payload): array => array_map(fn (array $report): int => $report['id'],
                json_decode($payload, true, 16, JSON_THROW_ON_ERROR)['reports']);
            $chain[$position] = [
                'category_id' => (int) $revision['category_id'],
                'revision_digest' => $revision['revision_digest'],
                'recorded_at' => (string) $revision['recorded_at'],
                'withdrawal' => $revision['cause_withdrawal_id'] !== null || str_starts_with((string) $revision['event_kind'], 'withdrawal_'),
                'report_id' => is_int($details['report_id'] ?? null) ? $details['report_id'] : null,
                'before_reports' => $reports((string) $revision['before_state_payload']),
                'after_reports' => $reports((string) $revision['after_state_payload']),
            ];
        }

        return $chain;
    }
}
