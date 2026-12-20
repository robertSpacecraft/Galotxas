<?php

namespace App\Services\CupCompetition;

use App\Services\CupCompetition\CupOfficialSourceV2 as Source;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * B4.3b discriminator of an official Cup root. A v2 root carries its immutable
 * source row. Without it, the root is legacy v1 only when no B4 evidence could
 * have expected v2: the Cup history of a category belongs to a single bracket,
 * generation stops once that history exists, and the v1 writer refuses a current
 * accredited draw. Removing the v2 rows therefore leaves an ambiguity that fails
 * closed instead of reading as v1.
 */
final class CupOfficialSchemaResolver
{
    public const V1 = 'cup-source-v1';

    public const V2 = Source::SCHEMA;

    public function resolve(int $resultId, ?Connection $connection = null): string
    {
        $db = $connection ?? DB::connection();
        $root = $db->table('category_official_results')->where('id', $resultId)->first(['id', 'category_id', 'competition_part']);
        Source::assert($root !== null && $root->competition_part === 'cup', 'raíz oficial de Copa');
        if ($db->table('cup_official_sources')->where('official_result_id', $resultId)->exists()) {
            return self::V2;
        }

        Source::assert(! $db->table('cup_official_participants')->where('official_result_id', $resultId)->exists(),
            'posiciones de Copa sin fuente v2');
        Source::assert(! $db->table('cup_official_sources')->where('category_id', $root->category_id)->exists(),
            'versión sin evidencia en una Copa v2');
        $draws = $db->table('cup_draw_sources')->where('category_id', $root->category_id)->get(['semifinal_round_id', 'canonical_payload']);
        if ($draws->isNotEmpty()) {
            Source::assert(! $db->table('rounds')->whereIntegerInRaw('id', $draws->pluck('semifinal_round_id')->all())->exists(),
                'cuadro acreditado vigente sin evidencia v2');
            $fixtures = [];
            foreach ($draws as $draw) {
                array_push($fixtures, ...array_column(CupDrawSourceV1::decode($draw->canonical_payload)['semifinal']['fixtures'], 'id'));
            }
            Source::assert(! $db->table('category_official_result_match_snapshots')->where('official_result_id', $resultId)
                ->whereIntegerInRaw('source_game_match_id', $fixtures)->exists(), 'semifinales acreditadas leídas como v1');
        }

        return self::V1;
    }
}
