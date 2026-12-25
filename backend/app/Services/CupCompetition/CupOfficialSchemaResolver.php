<?php

namespace App\Services\CupCompetition;

use App\Models\Category;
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

    public function __construct(private readonly CupDrawReader $draws) {}

    public function forCategory(int $categoryId): ?string
    {
        return DB::transaction(function () use ($categoryId): ?string {
            Category::query()->whereKey($categoryId)->lockForUpdate()->firstOrFail();

            return $this->forLockedCategory($categoryId);
        });
    }

    /**
     * Choose the writer without opening a transaction before it. This is a
     * routing hint: both writers check the bracket again under their mutex.
     */
    public function issuanceCandidate(int $categoryId): string
    {
        $round = DB::table('rounds')->where('rounds.category_id', $categoryId)
            ->where(fn ($query) => $query->where('type', 'cup')->orWhere('phase', 'cup'))
            ->leftJoin('cup_draw_sources as draw', 'draw.semifinal_round_id', '=', 'rounds.id')
            ->orderByRaw('draw.id IS NULL')->first(['draw.id as draw_id']);

        return $round !== null && $round->draw_id === null ? self::V1 : self::V2;
    }

    /** The caller holds the category mutex. A null result means no current bracket. */
    public function forLockedCategory(int $categoryId): ?string
    {
        $draws = $this->draws->read($categoryId);
        if ($draws['current'] !== null) {
            return self::V2;
        }

        $db = DB::connection();
        $hasBracket = $db->table('rounds')->where('category_id', $categoryId)
            ->where(fn ($query) => $query->where('type', 'cup')->orWhere('phase', 'cup'))->exists();
        Source::assert(! $db->table('cup_official_sources')->where('category_id', $categoryId)->exists(),
            'fuente oficial v2 sin cuadro vigente');
        if (! $hasBracket) {
            return null;
        }

        Source::assert($draws['historical'] === []
            && ! $db->table('cup_renunciations')->where('category_id', $categoryId)->exists(),
            'rondas de Copa sin su procedencia acreditada');

        return self::V1;
    }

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
