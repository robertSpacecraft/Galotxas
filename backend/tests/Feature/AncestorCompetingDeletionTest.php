<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Championship;
use App\Models\Season;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AncestorRaceTestCase;

class AncestorCompetingDeletionTest extends AncestorRaceTestCase
{
    public static function competingRoots(): array
    {
        $cases = [];
        foreach ([['championship', 'championship'], ['season', 'season'], ['championship', 'season'], ['season', 'championship'],
            ['category', 'championship'], ['championship', 'category'], ['category', 'season'], ['season', 'category']] as [$first, $second]) {
            foreach (['api', 'blade'] as $http) {
                $cases[$first.'-then-'.$second.'-'.$http] = [$first, $second, $http];
            }
        }

        return $cases;
    }

    #[DataProvider('competingRoots')]
    public function test_two_real_http_deletes_revalidate_stale_binding_without_partial_siblings(string $firstKind, string $secondKind, string $http): void
    {
        $f = $this->writerFixture();
        $h = $this->hierarchy('season', $f['category']);
        $key = $this->cover($f['category']);
        $this->cover($h['championship']);
        $this->cover($h['sibling']);
        $this->cover($h['season']);
        $roots = ['category' => $f['category'], 'championship' => $h['championship'], 'season' => $h['season']];
        $firstPayload = ['operation' => 'delete', 'kind' => $firstKind, 'root' => $roots[$firstKind]->id, 'admin' => $f['admin']->id, 'http' => $http];
        $secondPayload = ['operation' => 'delete', 'kind' => $secondKind, 'root' => $roots[$secondKind]->id, 'admin' => $f['admin']->id, 'http' => $http];
        $waitTable = $secondKind === 'category' || $firstKind === 'category' ? 'categories'
            : ($secondKind === 'season' && $firstKind === 'season' ? 'seasons' : 'championships');
        [$first, $second, $before, $after] = $this->race($firstPayload, $secondPayload, 'categories', $waitTable);
        $this->assertDelete($first, true, $http);
        $rank = ['category' => 0, 'championship' => 1, 'season' => 2];
        $secondMissing = $rank[$secondKind] <= $rank[$firstKind];
        if ($secondMissing) {
            $this->assertSame('http', $second['status']);
            $this->assertSame(404, $second['http']);
            $this->assertSame(match ($secondKind) {
                'category' => Category::class, 'championship' => Championship::class, default => Season::class
            },
                $second['http_failure']['missing_model']);
            $this->assertSame([$roots[$secondKind]->id], $second['http_failure']['missing_ids']);
            $this->assertSame(0, $second['commits']);
            $this->assertSame(1, $second['rollbacks']);
            $this->assertSame([], $second['media_deletes']);
            $this->assertArrayNotHasKey('success', $second['flash']);
        } else {
            $this->assertDelete($second, true, $http);
        }
        $this->assertFalse(Storage::disk('e6_ancestor_race')->exists($key));
        $this->assertSame(1, count(array_filter([...$first['media_deletes'], ...$second['media_deletes']], fn ($r) => $r['key'] === $key)));
        $this->assertSame(1, $second['begins'], 'No destructive retry');
        $this->assertNotContains($f['category']->id, array_column($after['categories'], 'id'));
        if ($firstKind === 'season' || $secondKind === 'season') {
            $this->assertNotContains($h['first']->id, array_column($after['championships'], 'id'));
            $this->assertNotContains($h['sibling']->id, array_column($after['categories'], 'id'));
        }
        foreach (['game_match_result_revisions', 'match_result_reports', 'category_entry_withdrawals', 'match_reschedule_requests'] as $table) {
            $this->assertSame($before[$table], $after[$table]);
        }
        $this->evidence['classification'] = compact('firstKind', 'secondKind', 'http', 'secondMissing');
    }
}
