<?php

namespace App\Services\CupCompetition;

/** Locked, read-only qualification view derived from the current official League v2 version. */
final readonly class CupQualification
{
    /**
     * @param  array{id: int, championship_id: int, season_id: int, modality: string}  $category
     * @param  array{official_result_id: int, version: int, source_schema: string, source_digest: string}|null  $league
     * @param  list<array{position: int, entry_id: int}>  $classification
     * @param  list<array{id: int, entry_type: string, player_id: ?int, team_id: ?int, members: list<array{player_id: int, role: string}>}>  $participants
     * @param  list<array{id: int, entry_id: int, affected_player_id: ?int, league_official_result_id: int, league_position: int}>  $renunciations
     * @param  list<string>  $issues
     */
    public function __construct(
        public array $category,
        public ?array $league,
        public array $classification,
        public array $participants,
        public array $renunciations,
        public array $issues,
    ) {}

    public function usable(): bool
    {
        return $this->issues === [] && $this->league !== null;
    }

    /** @return list<int> */
    public function renouncedEntryIds(): array
    {
        return array_column($this->renunciations, 'entry_id');
    }

    /** @return list<array{seed: int, entry_id: int, league_position: int}>|null */
    public function selection(array $extraRenounced = []): ?array
    {
        return CupDrawSourceV1::select($this->classification, [...$this->renouncedEntryIds(), ...$extraRenounced]);
    }

    public function available(array $extraRenounced = []): int
    {
        return CupDrawSourceV1::available($this->classification, [...$this->renouncedEntryIds(), ...$extraRenounced]);
    }

    public function position(int $entryId): ?int
    {
        foreach ($this->classification as $row) {
            if ($row['entry_id'] === $entryId) {
                return $row['position'];
            }
        }

        return null;
    }

    public function participant(int $entryId): ?array
    {
        foreach ($this->participants as $participant) {
            if ($participant['id'] === $entryId) {
                return $participant;
            }
        }

        return null;
    }
}
