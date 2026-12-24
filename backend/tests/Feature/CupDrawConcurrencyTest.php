<?php

namespace Tests\Feature;

use App\Exceptions\CategoryArchivedException;
use App\Exceptions\CupParticipationException;
use App\Exceptions\ScheduleGenerationException;
use App\Models\Category;
use App\Services\CategoryArchiveService;
use App\Services\CupCompetition\CupDrawSourceV1;
use App\Services\CupCompetition\CupRenunciationService;
use App\Services\OfficializeLeagueResultService;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AncestorRaceTestCase;

/**
 * B4.1 W2/P-2: separate processes and physical PDO sessions, an independent
 * observer correlating INNODB_LOCK_WAITS on the category PRIMARY record, both
 * orders when materially distinct, resolution after COMMIT/ROLLBACK and the
 * final state read from MariaDB.
 */
class CupDrawConcurrencyTest extends AncestorRaceTestCase
{
    #[DataProvider('orders')]
    public function test_blade_draw_and_renunciation_share_the_category_mutex(bool $drawFirst): void
    {
        [$category, $entries, $admin] = $this->officialLeague(5);
        $renounce = $this->renounce($category, $entries[1], $admin);
        $http = ['operation' => 'writer-http', 'admin' => $admin->id, 'follow_error' => false];
        $draw = $http + ['route' => route('admin.categories.generate-cup', $category, false)];
        $confirm = $http + ['route' => route('admin.categories.cup-participation.confirm', $category, false),
            'data' => ['operation' => 'renunciation', 'entry_id' => $entries[1]->id,
                'reason' => 'Renuncia concurrente', 'digest' => $renounce['digest']]];
        [$first, $second, $before, $after, $wait] = $this->race(
            $drawFirst ? $draw : $confirm, $drawFirst ? $confirm : $draw, 'categories', 'categories', $category->id,
        );
        [$generated, $renounced] = $drawFirst ? [$first, $second] : [$second, $first];
        foreach ([$generated, $renounced] as $worker) {
            $this->assertSame(302, $worker['http']);
            $this->assertSame(1, $worker['begins']);
            $this->assertFalse($worker['physical_active_on_exit']);
            $this->assertSame(0, $worker['level_on_exit']);
        }
        $this->assertSame('READ COMMITTED', $wait[0]['requester_isolation']);
        $this->assertSame('READ COMMITTED', $wait[0]['blocker_isolation']);
        $this->assertArrayHasKey('success', $generated['flash']);
        $this->assertSame(1, $generated['commits']);
        $this->assertArrayHasKey($drawFirst ? 'error' : 'success', $renounced['flash']);
        $this->assertSame($drawFirst ? 1 : 0, $renounced['rollbacks']);
        $this->assertCount($drawFirst ? 0 : 1, $after['cup_renunciations']);
        $this->assertSame($before['category_official_results'], $after['category_official_results']);
        $this->assertCount(1, $after['cup_draw_sources']);
        $payload = CupDrawSourceV1::decode($after['cup_draw_sources'][0]['canonical_payload']);
        $this->assertSame($drawFirst ? [1, 2, 3, 4] : [1, 3, 4, 5], array_column($payload['selection'], 'league_position'));
    }

    #[DataProvider('orders')]
    public function test_draw_and_renunciation_serialize_on_the_category(bool $drawFirst): void
    {
        [$category, $entries, $admin] = $this->officialLeague(5);
        $draw = ['operation' => 'cup-official-draw', 'category' => $category->id, 'user' => $admin->id];
        $renounce = $this->renounce($category, $entries[1], $admin);

        [$drawn, $renounced, $before, $after] = $this->compete($drawFirst, $draw, $renounce, $category);
        $this->assertResolution($drawn, null);
        $this->assertResolution($renounced, $drawFirst ? CupParticipationException::class : null);
        $this->assertSame($before['category_official_results'], $after['category_official_results']);
        $payload = CupDrawSourceV1::decode($after['cup_draw_sources'][0]['canonical_payload']);
        $this->assertCount(1, $after['cup_draw_sources']);
        if ($drawFirst) {
            $this->assertSame('blocked', $renounced['reason']);
            $this->assertSame([], $after['cup_renunciations']);
            $this->assertSame([1, 2, 3, 4], array_column($payload['selection'], 'league_position'));
        } else {
            $this->assertCount(1, $after['cup_renunciations']);
            $this->assertSame([1, 3, 4, 5], array_column($payload['selection'], 'league_position'));
            $this->assertSame([(int) $after['cup_renunciations'][0]['id']], array_column($payload['renunciations'], 'id'));
        }
    }

    public function test_concurrent_confirmations_keep_one_preview_authoritative_and_exact_retries_idempotent(): void
    {
        [$category, $entries, $admin] = $this->officialLeague(6);
        [$first, $second, , $after] = $this->race($this->renounce($category, $entries[0], $admin),
            $this->renounce($category, $entries[1], $admin), 'categories', 'categories', $category->id);
        $this->assertResolution($first, null);
        $this->assertResolution($second, CupParticipationException::class);
        $this->assertSame('stale_preview', $second['reason']);
        $this->assertCount(1, $after['cup_renunciations']);

        [$category, $entries, $admin] = $this->officialLeague(6);
        $retry = $this->renounce($category, $entries[2], $admin);
        [$first, $second, , $after] = $this->race($retry, $retry, 'categories', 'categories', $category->id);
        $this->assertResolution($first, null);
        $this->assertResolution($second, null);
        $this->assertSame($first['renunciation'], $second['renunciation']);
        $this->assertCount(1, array_filter($after['cup_renunciations'], fn ($row) => (int) $row['category_id'] === $category->id));
    }

    #[DataProvider('orders')]
    public function test_draw_and_league_reopen_keep_the_bound_version_current(bool $drawFirst): void
    {
        [$category, , $admin, $league] = $this->officialLeague(4);
        $draw = ['operation' => 'cup-official-draw', 'category' => $category->id, 'user' => $admin->id];
        $reopen = ['operation' => 'reopen-league', 'category' => $category->id, 'user' => $admin->id, 'expected_result' => $league->id];

        [$drawn, $reopened, , $after] = $this->compete($drawFirst, $draw, $reopen, $category);
        $this->assertResolution($drawn, $drawFirst ? null : ScheduleGenerationException::class);
        $this->assertResolution($reopened, $drawFirst ? CupParticipationException::class : null);
        $this->assertSame([$drawFirst ? 'official' : 'reopened'], array_column($after['category_official_results'], 'status'));
        $this->assertCount($drawFirst ? 1 : 0, $after['cup_draw_sources']);
        if ($drawFirst) {
            $this->assertSame('league_reopen_cup_draw', $reopened['reason']);
        }
    }

    #[DataProvider('orders')]
    public function test_d09_and_league_reopen_classify_the_draw_under_the_category_lock(bool $deleteFirst): void
    {
        [$category, , $admin, $league] = $this->officialLeague(4);
        app(\App\Services\GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $admin);
        $delete = ['operation' => 'cup-delete', 'category' => $category->id];
        $reopen = ['operation' => 'reopen-league', 'category' => $category->id, 'user' => $admin->id, 'expected_result' => $league->id];

        [$deleted, $reopened, $before, $after] = $this->compete($deleteFirst, $delete, $reopen, $category);
        $this->assertResolution($deleted, null);
        // Deleted first: the draw is historical and no longer blocks. Reopen
        // first: the draw is still current and keeps the League version.
        $this->assertResolution($reopened, $deleteFirst ? null : CupParticipationException::class);
        $this->assertSame([$deleteFirst ? 'reopened' : 'official'], array_column($after['category_official_results'], 'status'));
        $this->assertSame($before['cup_draw_sources'], $after['cup_draw_sources']);
        $this->assertSame([], array_filter($after['rounds'], fn ($round) => $round['type'] === 'cup'));
    }

    #[DataProvider('orders')]
    public function test_renunciation_and_league_reopen_never_lose_the_renunciation(bool $renounceFirst): void
    {
        [$category, $entries, $admin, $league] = $this->officialLeague(5);
        $renounce = $this->renounce($category, $entries[0], $admin);
        $reopen = ['operation' => 'reopen-league', 'category' => $category->id, 'user' => $admin->id, 'expected_result' => $league->id];

        [$renounced, $reopened, , $after] = $this->compete($renounceFirst, $renounce, $reopen, $category);
        $this->assertResolution($reopened, null);
        $this->assertResolution($renounced, $renounceFirst ? null : CupParticipationException::class);
        $this->assertCount($renounceFirst ? 1 : 0, $after['cup_renunciations']);
        $this->assertSame(['reopened'], array_column($after['category_official_results'], 'status'));
    }

    #[DataProvider('archiveCrossings')]
    public function test_archive_and_cup_operations_revalidate_under_the_category_lock(string $operation, bool $archiveFirst): void
    {
        [$category, $entries, $admin] = $this->officialLeague(5);
        $cup = $operation === 'cup-renounce' ? $this->renounce($category, $entries[0], $admin)
            : ['operation' => $operation, 'category' => $category->id, 'user' => $admin->id];
        $archive = ['operation' => 'archive', 'category' => $category->id, 'user' => $admin->id,
            'digest' => app(CategoryArchiveService::class)->preview($category, 'archived', $admin)['digest']];
        // Archive and the draw share the Championship -> Category prefix; the
        // renunciation is category-first only and never locks the championship.
        $table = $operation === 'cup-official-draw' ? 'championships' : 'categories';
        $id = $operation === 'cup-official-draw' ? (int) $category->championship_id : (int) $category->id;

        [$archived, $cupOutcome, , $after] = $this->compete(! $archiveFirst, $cup, $archive, $category, true, $table, $id);
        $this->assertResolution($archived, $archiveFirst ? null : InvalidArgumentException::class);
        $expected = $operation === 'cup-renounce' ? CupParticipationException::class : CategoryArchivedException::class;
        $this->assertResolution($cupOutcome, $archiveFirst ? $expected : null);
        $this->assertCount($archiveFirst ? 1 : 0, $after['category_archive_events']);
        $this->assertCount($archiveFirst ? 0 : 1, $after[$operation === 'cup-renounce' ? 'cup_renunciations' : 'cup_draw_sources']);
    }

    public static function archiveCrossings(): array
    {
        return [
            'draw-first' => ['cup-official-draw', false], 'archive-before-draw' => ['cup-official-draw', true],
            'renounce-first' => ['cup-renounce', false], 'archive-before-renounce' => ['cup-renounce', true],
        ];
    }

    public static function orders(): array
    {
        return ['cup-first' => [true], 'other-first' => [false]];
    }

    /** @return array{0: Category, 1: \Illuminate\Support\Collection, 2: \App\Models\User, 3: \App\Models\CategoryOfficialResult} */
    private function officialLeague(int $entries): array
    {
        $fixture = $this->createReadySinglesLeague($entries, instrumented: true);
        $admin = $this->createActiveAdmin();
        $league = app(OfficializeLeagueResultService::class)->officialize($fixture['category'], $admin);

        return [$fixture['category']->fresh(), $fixture['entries']->sortBy('id')->values(), $admin, $league];
    }

    private function renounce(Category $category, $entry, $admin): array
    {
        return ['operation' => 'cup-renounce', 'category' => $category->id, 'entry' => $entry->id, 'user' => $admin->id,
            'digest' => app(CupRenunciationService::class)->preview($category->id, $entry->id)['digest']];
    }

    private function compete(bool $cupFirst, array $cup, array $other, Category $category, bool $swap = false,
        string $waitingTable = 'categories', ?int $waitingId = null): array
    {
        [$first, $second, $before, $after] = $this->race($cupFirst ? $cup : $other, $cupFirst ? $other : $cup,
            'categories', $waitingTable, $waitingId ?? $category->id);
        $cupOutcome = $cupFirst ? $first : $second;
        $otherOutcome = $cupFirst ? $second : $first;

        return $swap ? [$otherOutcome, $cupOutcome, $before, $after] : [$cupOutcome, $otherOutcome, $before, $after];
    }

    private function assertResolution(array $result, ?string $exception): void
    {
        $this->assertSame($exception === null ? 'ok' : 'exception', $result['status'], json_encode($result['chain'] ?? []));
        $this->assertSame($exception, $result['class'] ?? null, json_encode($result['chain'] ?? []));
        $this->assertSame($exception === null ? [1, 1, 0] : [1, 0, 1], [$result['begins'], $result['commits'], $result['rollbacks']]);
    }
}
