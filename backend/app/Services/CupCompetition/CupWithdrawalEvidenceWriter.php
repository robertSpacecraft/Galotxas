<?php

namespace App\Services\CupCompetition;

use App\Services\CompetitionHistory\CompetitionTransactionContext;

final class CupWithdrawalEvidenceWriter
{
    /** Append the effective facts for materialized fixtures, preserving prior walkovers. */
    public function append(CompetitionTransactionContext $tx, array $progress, array $existing, string $now): void
    {
        $facts = collect($existing)->groupBy('game_match_id');
        foreach ([...$progress['semifinals'], ...array_values($progress['later'])] as $outcome) {
            $id = $outcome['match_id'];
            $kind = $outcome['outcome'];
            $causes = $outcome['withdrawal_ids'];
            if ($id === null || $causes === [] || $facts->get($id, collect())->contains('kind', $kind)) {
                continue;
            }

            $this->insert($tx, 'cup_withdrawal_resolutions', [
                'game_match_id' => $id, 'kind' => $kind, 'first_withdrawal_id' => $causes[0],
                'second_withdrawal_id' => $causes[1] ?? null, 'resolved_at' => $now,
            ]);
        }
    }

    /** @internal Evidence inserts share the root and are compared byte for byte before commit. */
    public function insert(CompetitionTransactionContext $tx, string $table, array $row): array
    {
        $tx->assertActive();
        $id = $tx->connection->table($table)->insertGetId($row);
        $stored = (array) $tx->connection->table($table)->where('id', $id)->first();
        foreach ($row as $field => $value) {
            CupSportingProgress::require(array_key_exists($field, $stored) && $stored[$field] === $value, 'escritura de '.$table);
        }
        $tx->assertActive();

        return $stored;
    }
}
