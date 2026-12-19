<?php

namespace App\Services\CupCompetition;

use App\Exceptions\CupParticipationException;
use App\Models\CategoryOfficialResult;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitionTransactionContext;
use App\Services\OfficialResultActorSnapshotService;
use App\Services\OfficialResultLockService;
use App\Services\ResultRevisionCanonicalJson as Json;
use Carbon\CarbonImmutable;

final class CupWithdrawalService
{
    private const VERSION = 'cup-withdrawal-preview-v1';

    public function __construct(
        private readonly CompetitionDestructiveTransaction $transaction,
        private readonly OfficialResultLockService $locks,
        private readonly CupWithdrawalEvidenceReader $evidence,
        private readonly CupSportingProgress $sport,
        private readonly CupWithdrawalEvidenceWriter $writer,
        private readonly OfficialResultActorSnapshotService $actors,
    ) {}

    public function availability(int $categoryId): array
    {
        return $this->transaction->run(function () use ($categoryId): array {
            [$state, $blockers] = $this->load($categoryId);
            $availability = [];
            foreach ($state['participants'] ?? [] as $id => $participant) {
                $availability[] = ['participant' => $participant, ...$this->decision($state, $blockers, $id, null)];
            }

            return [
                'draw_id' => $state['draw']['row']['id'] ?? null, 'blockers' => $blockers, 'participants' => $availability,
                'progress' => $state['progress'] ?? null, 'withdrawals' => array_values($state['withdrawals'] ?? []),
                'resolutions' => array_values($state['resolutions'] ?? []),
            ];
        }, reportPreflightFailure: true);
    }

    public function preview(int $categoryId, int $entryId, ?int $affectedPlayerId = null): array
    {
        return $this->transaction->run(function () use ($categoryId, $entryId, $affectedPlayerId): array {
            [$state, $blockers] = $this->load($categoryId);

            return $this->analyse($categoryId, $entryId, $affectedPlayerId, $state, $blockers);
        }, reportPreflightFailure: true);
    }

    public function confirm(int $categoryId, int $entryId, User $actor, string $reason, string $expectedDigest, ?int $affectedPlayerId = null): array
    {
        $reason = trim($reason);
        $this->require(preg_match('/[^\s]/u', $reason) === 1 && mb_strlen($reason) <= 2000, 'El motivo es obligatorio y admite hasta 2.000 caracteres.', 'reason');
        $this->require(preg_match('/^[a-f0-9]{64}$/D', $expectedDigest) === 1, 'La huella de previsualización no es válida.', 'digest');

        return $this->transaction->run(function (CompetitionTransactionContext $tx) use ($categoryId, $entryId, $actor, $reason, $expectedDigest, $affectedPlayerId): array {
            [$state, $blockers, $structure] = $this->load($categoryId);
            $existing = array_column($state['withdrawals'] ?? [], null, 'category_entry_id')[$entryId] ?? null;
            if ($existing === null) {
                $preview = $this->analyse($categoryId, $entryId, $affectedPlayerId, $state, $blockers);
                $this->require(hash_equals($preview['digest'], $expectedDigest), 'La previsualización ha caducado; vuelve a previsualizar.', 'stale_preview');
                $this->require($preview['eligible'], 'La retirada no puede registrarse: '.implode(', ', $preview['blockers']).'.', 'blocked');
            }
            $identity = $this->locks->lockIdentitySources([], $actor, $tx);
            $name = $this->actors->snapshot($identity->actor);
            if ($existing !== null) {
                $this->require($existing['actor_user_id'] === (int) $actor->id && $existing['reason'] === $reason
                    && $existing['affected_player_id'] === $affectedPlayerId && hash_equals($existing['confirmed_digest'], $expectedDigest),
                    'La confirmación no coincide con la retirada ya registrada.', 'retry_mismatch');

                return $existing;
            }

            $now = CarbonImmutable::now()->format('Y-m-d H:i:s.u');
            $stored = $this->writer->insert($tx, 'cup_withdrawals', [
                ...$preview['withdrawal'], 'actor_user_id' => (int) $actor->id, 'actor_name_snapshot' => $name, 'reason' => $reason,
                'confirmed_digest' => $expectedDigest, 'withdrawn_at' => $now,
            ]);
            $progress = $this->project($state, $stored);
            $this->writer->append($tx, $progress, $state['resolutions'], $now);
            $this->evidence->readLocked($categoryId, $structure);
            $tx->assertActive();

            return $stored;
        }, reportPreflightFailure: true);
    }

    private function load(int $categoryId): array
    {
        $lock = $this->locks->lockCategoryAndCurrentOfficialResults($categoryId);
        $structure = $this->locks->lockRoundsAndMatches([$categoryId]);
        $this->locks->lockEntriesAndTeams([$categoryId]);
        $state = $this->evidence->readLocked($categoryId, $structure);
        $blockers = [];
        if ($state === null) {
            $blockers[] = 'no_accredited_draw';
        }
        if ($lock->category->archived_at !== null) {
            $blockers[] = 'archived_category';
        }
        if ($lock->currentOfficialResults->contains(fn ($result): bool => $result->competition_part->value === 'cup')) {
            $blockers[] = 'cup_already_official';
        } elseif ($state !== null && CategoryOfficialResult::query()->where('category_id', $categoryId)->cup()->exists()) {
            $blockers[] = 'cup_official_history';
        }

        return [$state, $blockers, $structure];
    }

    private function analyse(int $categoryId, int $entryId, ?int $affectedPlayerId, ?array $state, array $blockers): array
    {
        $decision = $this->decision($state, $blockers, $entryId, $affectedPlayerId);
        $summary = [
            'version' => self::VERSION, 'category_id' => $categoryId, 'entry_id' => $entryId,
            'affected_player_id' => $affectedPlayerId, ...$decision, 'before' => $state['progress'] ?? null,
            'after' => $decision['eligible'] ? $this->project($state, ['id' => PHP_INT_MAX, ...$decision['withdrawal']]) : null,
        ];
        // Simulated IDs only serve to project outcomes. Preview exposes entry
        // causality and existing IDs, while confirmation assigns the durable ID.
        if ($summary['after'] !== null) {
            $summary['after'] = $this->replacePreviewCause($summary['after']);
        }
        $summary['digest'] = Json::digest(['decision' => $summary, 'state' => $state]);

        return $summary;
    }

    private function decision(?array $state, array $blockers, int $entryId, ?int $affectedPlayerId): array
    {
        $source = null;
        $stage = null;
        $participant = $state['participants'][$entryId] ?? null;
        if ($state !== null && $participant === null) {
            $blockers[] = 'entry_outside_draw';
        }
        if ($participant !== null) {
            if ($affectedPlayerId !== null && ! in_array($affectedPlayerId, CupWithdrawalEvidenceReader::players($participant), true)) {
                $blockers[] = 'affected_player_outside_entry';
            }
            if (in_array($entryId, array_column($state['withdrawals'], 'category_entry_id'), true)) {
                $blockers[] = 'already_withdrawn';
            }
            foreach ($state['progress']['semifinals'] as $semi) {
                if (! in_array($entryId, $semi['entry_ids'], true)) {
                    continue;
                }
                $source = $semi;
                $stage = 'semifinal';
                if ($semi['outcome'] === 'played' || ($semi['outcome'] === 'walkover' && $state['later'] !== [])) {
                    $stage = $semi['winner_entry_id'] === $entryId ? 'final' : 'third_place';
                    if ($state['later'] !== []) {
                        $source = $state['progress']['later'][$stage];
                        if ($source['outcome'] === 'played') {
                            $blockers[] = 'participation_complete';
                        }
                    }
                }
                if ($source['outcome'] === 'pending_report') {
                    $blockers[] = 'resolve_pending_report';
                }
                break;
            }
        }

        return [
            'eligible' => $blockers === [], 'blockers' => $blockers,
            'withdrawal' => $source === null ? null : [
                'cup_draw_source_id' => (int) $state['draw']['row']['id'], 'category_entry_id' => $entryId,
                'affected_player_id' => $affectedPlayerId, 'source_game_match_id' => $source['match_id'], 'effective_stage' => $stage,
            ],
        ];
    }

    private function project(array $state, array $withdrawal): array
    {
        return $this->sport->evaluate($state['draw']['payload']['category']['modality'], $state['semifinals'], $state['later'],
            [...array_values($state['withdrawals']), $withdrawal]);
    }

    private function replacePreviewCause(array $progress): array
    {
        foreach (['semifinals', 'later', 'positions', 'impediments'] as $key) {
            foreach ($progress[$key] as &$row) {
                $row['withdrawal_ids'] = array_map(fn (int $id): ?int => $id === PHP_INT_MAX ? null : $id, $row['withdrawal_ids']);
            }
        }

        return $progress;
    }

    private function require(bool $valid, string $message, string $reason): void
    {
        if (! $valid) {
            throw new CupParticipationException($message, $reason);
        }
    }
}
