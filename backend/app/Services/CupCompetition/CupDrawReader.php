<?php

namespace App\Services\CupCompetition;

use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Services\OfficialResultLockService;
use Illuminate\Support\Facades\DB;

/**
 * B4.1 single authority that tells the current Cup draw of a category apart from
 * its historical draws. Callers hold the category mutex inside their own root.
 *
 * A draw is current exactly when its semifinal round still exists. That round
 * must be the category's Cup semifinal, with exactly the fixtures and entries
 * frozen in the draw, and only the last sequence can be current. Any other
 * combination is ambiguous and fails closed; it is never treated as history.
 */
final class CupDrawReader
{
    public function __construct(private readonly OfficialResultLockService $locks) {}

    /**
     * @return array{current: ?array{row: array, payload: array}, historical: list<array{row: array, payload: array}>, next_sequence: int}
     */
    public function read(int $categoryId): array
    {
        $this->locks->assertInsideTransaction();
        $ids = DB::table('cup_draw_sources')->where('category_id', $categoryId)->pluck('id')->all();
        $rows = DB::table('cup_draw_sources')->whereIntegerInRaw('id', $ids)->orderBy('id')->lockForUpdate()->get();
        $draws = [];
        foreach ($rows as $index => $row) {
            $row = (array) $row;
            $this->assert((int) $row['category_id'] === $categoryId && $row['source_schema'] === CupDrawSourceV1::SCHEMA
                && hash_equals(hash('sha256', $row['canonical_payload']), $row['payload_digest']), 'fila del cuadro');
            $payload = CupDrawSourceV1::decode($row['canonical_payload']);
            $this->assert($payload['category']['id'] === $categoryId
                && $payload['league']['official_result_id'] === (int) $row['league_official_result_id']
                && $payload['draw_sequence'] === (int) $row['draw_sequence'] && $payload['draw_sequence'] === $index + 1
                && $payload['semifinal']['round_id'] === (int) $row['semifinal_round_id'], 'columnas del cuadro');
            $draws[] = ['row' => $row, 'payload' => $payload];
        }

        $roundIds = array_map(fn (array $draw): int => $draw['payload']['semifinal']['round_id'], $draws);
        $rounds = DB::table('rounds')->whereIntegerInRaw('id', $roundIds)->get(['id', 'category_id', 'type', 'phase', 'stage'])->keyBy('id');
        $current = null;
        $historical = [];
        foreach ($draws as $index => $draw) {
            $round = $rounds->get($draw['payload']['semifinal']['round_id']);
            if ($round === null) {
                $historical[] = $draw;

                continue;
            }
            $this->assert($index === count($draws) - 1, 'solo el último cuadro puede estar vigente');
            $this->assert((int) $round->category_id === $categoryId && $round->type === 'cup' && $round->phase === 'cup'
                && $round->stage === 'semifinal', 'ronda semifinal del cuadro');
            $fixtures = DB::table('game_matches')->where('round_id', $round->id)->orderBy('id')
                ->get(['id', 'home_entry_id', 'away_entry_id'])
                ->map(fn ($match): array => [(int) $match->id, (int) $match->home_entry_id, (int) $match->away_entry_id])->all();
            $expected = array_map(fn (array $fixture): array => [$fixture['id'], $fixture['home_entry_id'], $fixture['away_entry_id']],
                $draw['payload']['semifinal']['fixtures']);
            $this->assert($fixtures === $expected, 'semifinales del cuadro');
            $current = $draw;
        }

        return ['current' => $current, 'historical' => $historical, 'next_sequence' => count($draws) + 1];
    }

    private function assert(bool $condition, string $field): void
    {
        if (! $condition) {
            throw new OfficialResultSourceIntegrityException('Evidencia del cuadro de Copa incoherente: '.$field.'.');
        }
    }
}
