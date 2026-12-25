<?php

namespace App\Services\LeagueCompetition;

use App\Exceptions\CompetitionScopeIntegrityException;
use App\Models\User;
use App\Services\CategoryEntryWithdrawalService;
use App\Services\ResultRevisionCanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class LeagueWithdrawalObservation
{
    public const VERSION = 3;

    public function __construct(private readonly LeagueProvenance $provenance) {}

    public function context(array $state, int $entry, bool $lock): array
    {
        $category = $state['category'][0]['id'];
        $chain = $this->provenance->read($category, $lock);
        $genesis = $chain['genesis'];
        $manifest = $chain['manifests'][array_key_last($chain['manifests'])] ?? null;
        $context = 'legacy_unproven';
        if ($manifest !== null) {
            $roundIds = collect($state['rounds'])->where('type', 'league')->pluck('id')->all();
            $this->provenance->assertCurrentStructure($category, $manifest, $state['championship'][0]['type'], $roundIds);
            $this->provenance->assertRun($manifest);
            $this->require(in_array($entry, array_column($manifest['data']['cohort'], 'id'), true), 'withdrawal_manifest_cohort');
            $context = 'manifested_generation';
        } elseif ($genesis !== null && $genesis['boundary_kind'] === 'empty_instrumented') {
            $this->require($state['rounds'] === [] && $state['matches'] === [], 'unexpected_pre_generation_calendar');
            $context = 'before_first_generation';
        }

        return [
            'genesis_id' => $genesis['id'] ?? null, 'genesis_digest' => $genesis['genesis_digest'] ?? null,
            'boundary_kind' => $genesis['boundary_kind'] ?? null, 'boundary_origin' => $genesis['boundary_origin'] ?? null,
            'generation_context' => $context,
            'manifest_id' => $manifest['id'] ?? null, 'manifest_digest' => $manifest['manifest_digest'] ?? null,
            'generation_sequence' => $manifest['generation_sequence'] ?? null,
            'generation_run_id' => $manifest['generation_run_id'] ?? null, 'provenance_type' => $manifest['provenance_type'] ?? null,
        ];
    }

    public function append(int $withdrawal, int $category, int $entry, array $context, User $actor, array $causes, array $schedule, string $digest): void
    {
        $this->require(DB::transactionLevel() > 0 && $context['genesis_id'] !== null, 'withdrawal_observation_transaction');
        DB::table('category_entry_withdrawal_confirmation_versions')->insert([
            'withdrawal_id' => $withdrawal, 'confirmation_version' => self::VERSION,
        ]);
        DB::table('category_entry_withdrawal_observations')->insert([
            'category_id' => $category, 'withdrawal_id' => $withdrawal,
            'genesis_id' => $context['genesis_id'], 'genesis_digest' => $context['genesis_digest'],
            'generation_context' => $context['generation_context'],
            'manifest_id' => $context['manifest_id'], 'manifest_digest' => $context['manifest_digest'],
            'observation_origin' => 'withdrawal_confirmation', 'confirmation_version' => self::VERSION,
            'observed_at' => $this->provenance->now(), 'writer_version' => 'league-withdrawal-observation-v1',
            ...$this->provenance->actor($actor),
            ...$this->provenance->encode('observation', [
                'schema' => 'league-withdrawal-observation-v1', 'withdrawal_id' => $withdrawal,
                'category_id' => $category, 'entry_id' => $entry, 'context' => $context,
                'confirmed_digest' => $digest, 'causes' => $causes, 'not_played_schedule' => $schedule,
            ]),
        ]);
    }

    /** Verify a historical observation without comparing it to the latest generation. */
    public function read(int $category, array $withdrawal, array $causes, array $chain, bool $lock): ?array
    {
        $id = $withdrawal['id'];
        $version = $this->current(DB::table('category_entry_withdrawal_confirmation_versions')->where('withdrawal_id', $id), $lock)
            ->value('confirmation_version');
        $record = $this->current(DB::table('category_entry_withdrawal_observations')->where('withdrawal_id', $id), $lock)
            ->first([
                'id', 'withdrawal_id', 'category_id', 'genesis_id', 'genesis_digest', 'generation_context',
                'manifest_id', 'manifest_digest', 'observation_origin', 'confirmation_version', 'observed_at',
                'writer_version', 'actor_kind', 'actor_source_user_id', 'actor_name_snapshot', 'actor_system_key',
                'observation_payload', 'observation_digest',
            ]);
        if ($version === null && $record === null) {
            return null;
        }

        $this->require((int) $version === self::VERSION && $record !== null, 'withdrawal_confirmation_evidence');
        $row = LeagueSnapshotProjection::normalize((array) $record, [
            'id' => 'int', 'category_id' => 'int', 'withdrawal_id' => 'int', 'genesis_id' => 'int', 'manifest_id' => '?int',
            'confirmation_version' => 'int', 'actor_source_user_id' => '?int',
        ]);
        $data = $this->provenance->decode($row, 'observation');
        $genesis = $chain['genesis'];
        $context = $data['context'] ?? [];
        $this->require($genesis !== null && $row['category_id'] === $category
            && $row['genesis_id'] === $genesis['id'] && $row['genesis_digest'] === $genesis['genesis_digest']
            && $row['observation_origin'] === 'withdrawal_confirmation' && $row['confirmation_version'] === self::VERSION
            && $row['writer_version'] === 'league-withdrawal-observation-v1' && $row['actor_kind'] === 'user'
            && $row['actor_source_user_id'] === $withdrawal['actor_user_id']
            && ($data['schema'] ?? null) === $row['writer_version'] && ($data['withdrawal_id'] ?? null) === $id
            && ($data['category_id'] ?? null) === $category && ($data['entry_id'] ?? null) === $withdrawal['category_entry_id']
            && ($data['confirmed_digest'] ?? null) === $withdrawal['confirmed_digest']
            && ResultRevisionCanonicalJson::encode($data['causes'] ?? null) === ResultRevisionCanonicalJson::encode($causes)
            && is_array($data['not_played_schedule'] ?? null) && array_is_list($data['not_played_schedule']), 'withdrawal_observation_identity');
        $scheduledIds = array_column(array_filter($causes, fn (array $cause) => $cause['action'] === 'not_played'), 'game_match_id');
        $this->require($scheduledIds === array_column($data['not_played_schedule'], 'id'), 'withdrawal_schedule_set');
        $decisionTime = CarbonImmutable::parse($withdrawal['withdrawn_at'], config('app.timezone'));
        $special = [];
        foreach ($data['not_played_schedule'] as $fixture) {
            $this->require(array_key_exists('scheduled_date', $fixture)
                && ($fixture['scheduled_date'] === null || is_string($fixture['scheduled_date'])), 'withdrawal_schedule_date');
            if ($fixture['scheduled_date'] === null
                || CarbonImmutable::parse($fixture['scheduled_date'], CategoryEntryWithdrawalService::SCHEDULE_TIMEZONE)->lte($decisionTime)) {
                $special[] = $fixture['id'];
            }
        }
        foreach (['genesis_id', 'genesis_digest', 'generation_context', 'manifest_id', 'manifest_digest'] as $field) {
            $this->require(array_key_exists($field, $context) && $row[$field] === $context[$field], 'withdrawal_observation_context');
        }
        $this->require(($context['boundary_kind'] ?? null) === $genesis['boundary_kind']
            && ($context['boundary_origin'] ?? null) === $genesis['boundary_origin'], 'withdrawal_genesis_boundary');
        if ($row['generation_context'] === 'manifested_generation') {
            $manifest = collect($chain['manifests'])->firstWhere('id', $row['manifest_id']);
            // G0.5b-CLOCK: naming the manifest by id and digest proves that it
            // preceded the observation; observed_at is only a diagnostic.
            $this->require($manifest !== null
                && $manifest['manifest_digest'] === $row['manifest_digest']
                && $manifest['generation_sequence'] === ($context['generation_sequence'] ?? null)
                && $manifest['generation_run_id'] === ($context['generation_run_id'] ?? null)
                && $manifest['provenance_type'] === ($context['provenance_type'] ?? null)
                && in_array($data['entry_id'], array_column($manifest['data']['cohort'], 'id'), true), 'withdrawal_manifest_identity');
            foreach ($causes as $cause) {
                $fixture = collect($manifest['data']['fixtures'])->firstWhere('id', $cause['game_match_id']);
                $this->require($fixture !== null && in_array($data['entry_id'], [$fixture['home_entry_id'], $fixture['away_entry_id']], true), 'withdrawal_cause_fixture');
            }
        } elseif ($row['generation_context'] === 'before_first_generation') {
            // G0.5b-CLOCK: the writer captured this context under the category
            // lock with no manifest, and generation only enrols approved entries.
            // So no manifest, first or later, may contain the withdrawn entry.
            $generated = array_merge([], ...array_map(fn (array $manifest): array => array_column($manifest['data']['cohort'], 'id'), $chain['manifests']));
            $this->require($genesis['boundary_kind'] === 'empty_instrumented' && $causes === []
                && ! in_array($data['entry_id'], $generated, true), 'withdrawal_before_first_generation');
        } else {
            $this->require($row['generation_context'] === 'legacy_unproven' && $genesis['boundary_kind'] === 'legacy_boundary', 'withdrawal_legacy_context');
        }

        return $row + ['data' => $data, 'special_verification_match_ids' => $special];
    }

    /**
     * G0.5b-CLOCK: clock discrepancies of a verified observation. They are
     * never a sporting blocker: causal order comes from the context the writer
     * captured under lock, and persisted instants cannot prove it afterwards.
     *
     * @return list<string>
     */
    public static function temporalDiagnostics(array $observation, array $chain): array
    {
        $manifests = $chain['manifests'] ?? [];
        $reference = match ($observation['generation_context'] ?? null) {
            'manifested_generation' => collect($manifests)->firstWhere('id', $observation['manifest_id'] ?? null),
            'before_first_generation' => $manifests[0] ?? null,
            default => null,
        };
        if ($reference === null) {
            return [];
        }
        try {
            $observed = CarbonImmutable::parse($observation['observed_at'], 'UTC');
            $recorded = CarbonImmutable::parse($reference['recorded_at'], 'UTC');
        } catch (\Throwable) {
            return ['unreadable_timestamps'];
        }

        return match (true) {
            $observation['generation_context'] === 'manifested_generation' && $observed->lessThan($recorded) => ['observation_recorded_before_manifest'],
            $observation['generation_context'] === 'before_first_generation' && $observed->greaterThan($recorded) => ['observation_recorded_after_first_manifest'],
            default => [],
        };
    }

    public function causes(array $evidence): array
    {
        return array_map(static function (array $row): array {
            unset($row['id'], $row['withdrawal_id']);

            return $row;
        }, $evidence);
    }

    private function current(Builder $query, bool $lock): Builder
    {
        return $lock ? $query->lockForUpdate() : $query;
    }

    private function require(bool $valid, string $reason): void
    {
        if (! $valid) {
            throw new CompetitionScopeIntegrityException($reason);
        }
    }
}
