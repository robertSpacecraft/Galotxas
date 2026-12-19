<?php

namespace App\Services\CupCompetition;

use App\Exceptions\CupParticipationException;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitionTransactionContext;
use App\Services\OfficialResultActorSnapshotService;
use App\Services\OfficialResultLockService;
use App\Services\ResultRevisionCanonicalJson as Json;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * B4.1 renunciation to Cup after League is official and before the draw. It is
 * exclusive to Cup: it never changes League rows, entries or official evidence.
 * Renunciations are category-scoped, irrevocable and survive a later League
 * re-officialization (decision B4-D4). Both preview and confirmation run under
 * their own READ COMMITTED root with the category-first lock order.
 */
final class CupRenunciationService
{
    public const VERSION = 'cup-renunciation-v1';

    public function __construct(
        private readonly CompetitionDestructiveTransaction $transaction,
        private readonly OfficialResultLockService $locks,
        private readonly CupQualificationReader $qualification,
        private readonly OfficialResultActorSnapshotService $actors,
    ) {}

    public function availability(int $categoryId): array
    {
        return $this->transaction->run(function () use ($categoryId): array {
            $analysis = $this->analyse($categoryId, null, null);

            return [
                'participants' => $analysis['qualification']->participants,
                'blockers' => $analysis['summary']['blockers'],
                'renounced_entry_ids' => $analysis['summary']['renounced_entry_ids'],
                'available' => $analysis['summary']['available_before'],
            ];
        }, reportPreflightFailure: true);
    }

    /** Read-only consequences: selection before/after and whether Cup stays possible. */
    public function preview(int $categoryId, int $entryId, ?int $affectedPlayerId = null): array
    {
        return $this->transaction->run(fn (CompetitionTransactionContext $tx): array => $this->analyse($categoryId, $entryId, $affectedPlayerId)['summary'],
            reportPreflightFailure: true);
    }

    /**
     * Exact retries return the stored record. A different actor, reason,
     * affected player or digest for an existing renunciation fails closed.
     *
     * @return array<string, mixed> the persisted renunciation row
     */
    public function confirm(int $categoryId, int $entryId, User $actor, string $reason, string $expectedDigest, ?int $affectedPlayerId = null): array
    {
        $reason = trim($reason);
        $this->require($reason !== '' && preg_match('/[^\s]/u', $reason) === 1, 'El motivo de la renuncia es obligatorio.', 'reason');
        $this->require(mb_strlen($reason) <= 2000, 'El motivo de la renuncia no puede superar 2.000 caracteres.', 'reason');
        $this->require(preg_match('/^[a-f0-9]{64}$/D', $expectedDigest) === 1, 'La huella de previsualización no es válida.', 'digest');

        return $this->transaction->run(function (CompetitionTransactionContext $tx) use ($categoryId, $entryId, $actor, $reason, $expectedDigest, $affectedPlayerId): array {
            $analysis = $this->analyse($categoryId, $entryId, $affectedPlayerId);
            $existing = $analysis['existing'];
            if ($existing !== null) {
                $this->actors->snapshot($this->locks->lockIdentitySources([], $actor, $tx)->actor);
                $this->require((int) $existing->actor_user_id === (int) $actor->id && $existing->reason === $reason
                    && ($existing->affected_player_id === null ? null : (int) $existing->affected_player_id) === $affectedPlayerId
                    && hash_equals($existing->confirmed_digest, $expectedDigest),
                    'La confirmación no coincide con la renuncia ya registrada.', 'retry_mismatch');

                return (array) $existing;
            }
            $summary = $analysis['summary'];
            $this->require($summary['eligible'], 'La renuncia no puede registrarse: '.implode(', ', $summary['blockers']).'.', 'blocked');
            $this->require(hash_equals($summary['digest'], $expectedDigest), 'La previsualización ha caducado; vuelve a previsualizar.', 'stale_preview');

            // Identity after every sporting source; validates an active administrator.
            $identity = $this->locks->lockIdentitySources([], $actor, $tx);
            $name = $this->actors->snapshot($identity->actor);
            $now = CarbonImmutable::now();
            $row = [
                'category_id' => $categoryId, 'category_entry_id' => $entryId, 'affected_player_id' => $affectedPlayerId,
                'league_official_result_id' => $summary['league']['official_result_id'],
                'league_source_digest' => $summary['league']['source_digest'], 'league_position' => $summary['league_position'],
                'actor_user_id' => (int) $identity->actor->id, 'actor_name_snapshot' => $name, 'reason' => $reason,
                'confirmed_digest' => $expectedDigest, 'renounced_at' => $now->format('Y-m-d H:i:s.u'),
            ];
            $id = DB::table('cup_renunciations')->insertGetId($row);
            $stored = (array) DB::table('cup_renunciations')->where('id', $id)->first();
            foreach ($row as $field => $value) {
                $this->require($stored[$field] !== null ? (string) $stored[$field] === (string) $value : $value === null,
                    'La renuncia persistida no coincide con la confirmación.', 'integrity');
            }
            $tx->assertActive();

            return $stored;
        }, reportPreflightFailure: true);
    }

    private function analyse(int $categoryId, ?int $entryId, ?int $affectedPlayerId): array
    {
        $lock = $this->locks->lockCategoryAndCurrentOfficialResults($categoryId);
        $structure = $this->locks->lockRoundsAndMatches([$categoryId]);
        $this->locks->lockEntriesAndTeams([$categoryId]);
        $qualification = $this->qualification->read($categoryId);
        $existing = $entryId === null ? null : DB::table('cup_renunciations')->where('category_entry_id', $entryId)->lockForUpdate()->first();
        if ($existing !== null && (int) $existing->category_id !== $categoryId) {
            $this->require(false, 'La renuncia registrada pertenece a otra categoría.', 'integrity');
        }

        $blockers = $qualification->issues;
        if ($lock->category->archived_at !== null) {
            $blockers[] = 'archived_category';
        }
        if ($lock->currentOfficialResults->contains(fn ($result): bool => $result->competition_part->value === 'cup')) {
            $blockers[] = 'cup_already_official';
        }
        if ($structure['rounds']->contains(fn ($round): bool => $round->type === 'cup' || $round->phase === 'cup')) {
            $blockers[] = 'cup_draw_constituted';
        }
        $participant = $entryId === null ? null : $qualification->participant($entryId);
        if ($entryId !== null && $qualification->usable() && $participant === null) {
            $blockers[] = 'entry_not_eligible';
        }
        if ($participant !== null && $affectedPlayerId !== null) {
            $players = $participant['entry_type'] === 'player' ? [$participant['player_id']] : array_column($participant['members'], 'player_id');
            if (! in_array($affectedPlayerId, $players, true)) {
                $blockers[] = 'affected_player_outside_entry';
            }
        }
        if ($existing !== null) {
            $blockers[] = 'already_renounced';
        }
        $blockers = array_values(array_unique($blockers));
        $before = $qualification->usable() ? $qualification->selection() : null;
        $excluded = $entryId === null ? [] : [$entryId];
        $after = $qualification->usable() ? $qualification->selection($excluded) : null;
        $summary = [
            'version' => self::VERSION, 'category_id' => $categoryId, 'entry_id' => $entryId,
            'affected_player_id' => $affectedPlayerId, 'league' => $qualification->league,
            'league_position' => $entryId === null ? null : $qualification->position($entryId),
            'classification' => $qualification->classification,
            'renounced_entry_ids' => $qualification->renouncedEntryIds(),
            'selection_before' => $before, 'selection_after' => $after,
            'available_before' => $qualification->usable() ? $qualification->available() : 0,
            'available_after' => $qualification->usable() ? $qualification->available($excluded) : 0,
            'cup_possible_after' => $after !== null,
            'blockers' => $blockers,
        ];
        $summary['eligible'] = $blockers === [];
        $summary['digest'] = Json::digest(['state' => [
            'league' => $qualification->league, 'classification' => $qualification->classification,
            'renunciations' => $qualification->renunciations, 'category' => $qualification->category,
        ], 'decision' => array_diff_key($summary, ['eligible' => true])]);

        return ['summary' => $summary, 'existing' => $existing, 'qualification' => $qualification];
    }

    private function require(bool $condition, string $message, string $reason): void
    {
        if (! $condition) {
            throw new CupParticipationException($message, $reason);
        }
    }
}
