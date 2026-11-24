<?php

namespace App\Services\CompetitionHistory;

use App\Exceptions\CompetitionScopeIntegrityException;
use App\Models\Championship;
use App\Models\Season;
use Illuminate\Support\Collection;

/** Only rows reread under locks feed the official guard, evidence comparison and media set. */
final readonly class LockedAncestorDeletionScope
{
    private function __construct(
        public Season|Championship $root,
        public Collection $championships,
        public Collection $categories,
    ) {}

    public static function acquire(CompetitionTransactionContext $tx, CompetitionDestructionScope $scope): self
    {
        $root = $scope->kind === 'season'
            ? Season::query()->lockForUpdate()->findOrFail($scope->id)
            : Championship::query()->lockForUpdate()->findOrFail($scope->id);
        $championships = $root instanceof Season
            ? self::descendants($tx, 'championships', 'season_id', [(int) $root->id])
            : collect([(object) ['id' => (int) $root->id, 'season_id' => (int) $root->season_id, 'image_path' => $root->image_path]]);
        $categories = self::descendants($tx, 'categories', 'championship_id', $championships->pluck('id')->all());

        return new self($root, $championships, $categories);
    }

    private static function descendants(CompetitionTransactionContext $tx, string $table, string $parent, array $parents): Collection
    {
        $tx->assertActive();
        $ids = $tx->connection->table($table)->whereIn($parent, $parents)->pluck('id')->all();
        $rows = $tx->connection->table($table)->forceIndex('PRIMARY')->whereIntegerInRaw('id', $ids)
            ->orderBy('id')->lockForUpdate()->get(['id', $parent, 'image_path']);
        foreach ($rows as $row) {
            if (! in_array((int) $row->$parent, array_map('intval', $parents), true)) {
                throw new CompetitionScopeIntegrityException;
            }
        }

        return $rows;
    }

    public function categoryIds(): array
    {
        return $this->categories->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    }

    public function deletedIds(): array
    {
        return [
            'seasons' => $this->root instanceof Season ? [(int) $this->root->id] : [],
            'championships' => $this->championships->pluck('id')->map(static fn ($id): int => (int) $id)->all(),
            'categories' => $this->categoryIds(),
        ];
    }

    public function assertEvidence(CompetitiveHistoryEvidence $evidence): void
    {
        foreach (['championships', 'categories'] as $table) {
            $actual = array_map('intval', $evidence->affected[$table] ?? []);
            sort($actual, SORT_NUMERIC);
            $expected = $this->deletedIds()[$table];
            sort($expected, SORT_NUMERIC);
            if ($actual !== $expected) {
                throw new CompetitionScopeIntegrityException;
            }
        }
    }

    public function mediaKeys(): array
    {
        return $this->categories->pluck('image_path')->concat($this->championships->pluck('image_path'))
            ->push($this->root->image_path)->all();
    }
}
