<?php

namespace Tests\Feature;

use App\Models\GameMatch;
use App\Services\CategoryArchiveService;
use App\Services\GenerateLeagueScheduleService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AncestorRaceTestCase;

class LeagueProvenanceOperationalConcurrencyTest extends AncestorRaceTestCase
{
    #[DataProvider('orders')]
    public function test_loader_observes_one_committed_generation_or_revision(bool $sourceFirst, string $writer): void
    {
        $f = $this->writerFixture(withMatch: false);
        $category = $f['category'];
        app(GenerateLeagueScheduleService::class)->generate($category->championship);
        $current = DB::table('league_generation_manifests')->sole();
        $source = ['operation' => 'league-source', 'category' => $category->id];
        $change = ['operation' => 'league', 'category' => $category->id];
        if ($writer === 'report') {
            $fixture = GameMatch::query()->where('home_entry_id', $f['entries'][0]->id)->firstOrFail();
            $change = ['operation' => 'report', 'match' => $fixture->id, 'user' => $f['players'][0]->user_id];
        }
        [$first, $second, , $after] = $this->race($sourceFirst ? $source : $change, $sourceFirst ? $change : $source,
            'categories', 'categories', $category->id);
        [$read, $written] = $sourceFirst ? [$first, $second] : [$second, $first];
        $this->assertSame('ok', $read['status']);
        $this->assertSame('ok', $written['status']);
        $this->assertSame('sporting_blocker', $read['source_status']);
        $this->assertSame([1, 1, 0], [$read['begins'], $read['commits'], $read['rollbacks']]);
        $this->assertSame([1, 1, 0], [$written['begins'], $written['commits'], $written['rollbacks']]);
        $latest = end($after['league_generation_manifests']);
        $this->assertSame($sourceFirst ? $current->id : $latest['id'], $read['source_manifest']);
        $this->assertSame(($writer === 'report' && ! $sourceFirst) ? 1 : 0, $read['source_revision_count']);
        $this->assertCount($writer === 'league' ? 2 : 1, $after['league_generation_manifests']);
        $this->assertCount($writer === 'report' ? 1 : 0, $after['game_match_result_revisions']);
        $this->evidence['classification'] = ['operation' => $writer, 'source_first' => $sourceFirst, 'observed_source' => $read['source_manifest']];
    }

    #[DataProvider('provenanceWriters')]
    public function test_loader_sees_committed_withdrawal_or_archive_as_one_unit(bool $sourceFirst, string $writer): void
    {
        $f = $this->writerFixture(withMatch: false);
        $category = $f['category'];
        app(GenerateLeagueScheduleService::class)->generate($category->championship);
        $source = ['operation' => 'league-source', 'category' => $category->id];
        $change = $writer === 'withdraw' ? ['operation' => 'withdraw', 'withdrawal' => $this->withdrawalPayload($f)] : [
            'operation' => 'archive', 'category' => $category->id, 'user' => $f['admin']->id,
            'digest' => app(CategoryArchiveService::class)->preview($category, 'archived', $f['admin'])['digest'],
        ];
        [$first, $second, $before, $after] = $this->race($sourceFirst ? $source : $change, $sourceFirst ? $change : $source,
            'categories', 'categories', $category->id);
        [$read, $written] = $sourceFirst ? [$first, $second] : [$second, $first];
        $this->assertSame('ok', $read['status']);
        $this->assertSame('ok', $written['status']);
        $this->assertSame('sporting_blocker', $read['source_status']);
        $this->assertSame([1, 1, 0], [$written['begins'], $written['commits'], $written['rollbacks']]);
        $this->assertSame($before['league_generation_manifests'], $after['league_generation_manifests']);
        $this->assertSame($before['league_generation_manifests'][0]['id'], $read['source_manifest']);
        $this->assertSame($sourceFirst ? 0 : ($writer === 'withdraw' ? 3 : 6), $read['source_revision_count']);
        $table = $writer === 'withdraw' ? 'category_entry_withdrawal_observations' : 'category_archive_events';
        $this->assertCount(1, $after[$table]);
    }

    public function test_two_identical_v3_confirmations_share_one_observation_and_one_set_of_revisions(): void
    {
        $f = $this->writerFixture(withMatch: false);
        app(GenerateLeagueScheduleService::class)->generate($f['category']->championship);
        $operation = ['operation' => 'withdraw', 'withdrawal' => $this->withdrawalPayload($f)];
        [$first, $second, , $after] = $this->race($operation, $operation, 'categories', 'categories', $f['category']->id);
        foreach ([$first, $second] as $result) {
            $this->assertSame('ok', $result['status']);
            $this->assertSame([1, 1, 0], [$result['begins'], $result['commits'], $result['rollbacks']]);
        }
        $this->assertSame(end($first['snapshots']), end($second['snapshots']));
        $this->assertSame(end($second['snapshots']), $after);
        $this->assertCount(1, $after['category_entry_withdrawal_observations']);
        $this->assertCount(1, $after['category_entry_withdrawal_confirmation_versions']);
        $this->assertSame(array_fill(0, 3, $after['category_entry_withdrawal_observations'][0]['withdrawal_id']),
            array_column($after['game_match_result_revisions'], 'cause_withdrawal_id'));
    }

    public static function provenanceWriters(): array
    {
        return [[true, 'withdraw'], [false, 'withdraw'], [true, 'archive'], [false, 'archive']];
    }

    public static function orders(): array
    {
        return [[true, 'league'], [false, 'league'], [true, 'report'], [false, 'report']];
    }
}
