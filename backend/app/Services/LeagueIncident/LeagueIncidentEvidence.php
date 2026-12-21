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

    /** Columns of game_match_result_revisions needed to verify an anchor (G0.5b-FIX M01). */
    public const ANCHOR_COLUMNS = ['category_id', 'game_match_id', 'revision_sequence', 'revision_digest', 'recorded_at'];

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
     * G0.5b-FIX M01: the causal anchor names the head of the match's own
     * revision journal when the resolution was written. A sequence 0 anchor is
     * valid only if no revision preceded it; otherwise the revision with that
     * sequence must exist for the same category and match, carry the stored
     * digest, precede the resolution, and be the last one that did so. Later
     * revisions never invalidate a legitimate earlier anchor.
     *
     * @param  list<array<string, mixed>>  $revisions  rows with ANCHOR_COLUMNS, any matches
     */
    public static function anchored(array $resolution, array $revisions): bool
    {
        $sequence = $resolution['revision_sequence'] ?? null;
        $digest = $resolution['revision_digest'] ?? null;
        if (! is_int($sequence) || $sequence < 0 || ($sequence === 0) !== ($digest === null)) {
            return false;
        }
        try {
            $resolvedAt = CarbonImmutable::parse((string) $resolution['resolved_at'], config('app.timezone'));
            $chain = [];
            foreach ($revisions as $revision) {
                if ((int) $revision['game_match_id'] !== $resolution['game_match_id']) {
                    continue;
                }
                $position = (int) $revision['revision_sequence'];
                if (isset($chain[$position])) {
                    return false;
                }
                $chain[$position] = $revision + ['recorded' => CarbonImmutable::parse((string) $revision['recorded_at'], 'UTC')];
            }
        } catch (Throwable) {
            return false;
        }
        if ($sequence > 0) {
            $anchor = $chain[$sequence] ?? null;
            if ($anchor === null || (int) $anchor['category_id'] !== $resolution['category_id']
                || $anchor['revision_digest'] !== $digest || $anchor['recorded']->greaterThan($resolvedAt)) {
                return false;
            }
        }
        // Only an impossible order is rejected: the next revision recorded strictly
        // before the closure proves the anchor was not the head. Writes on one
        // match are serialized, so an equal instant is undecidable and accepted.
        $next = $chain[$sequence + 1] ?? null;

        return $next === null || ! $next['recorded']->lessThan($resolvedAt);
    }
}
