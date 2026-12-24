<?php

namespace Tests\Feature;

use App\Exceptions\CategoryArchivedException;
use App\Exceptions\VenueOccupancyConflictException;
use App\Models\GameMatch;
use App\Services\CategoryArchiveService;
use App\Services\GenerateCupService;
use App\Services\MatchResultService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\AncestorRaceTestCase;

class CategoryArchiveConcurrencyTest extends AncestorRaceTestCase
{
    public static function matchWriters(): iterable
    {
        foreach (['report', 'admin', 'withdraw', 'request', 'ensure'] as $writer) {
            yield "$writer primero" => [$writer, false];
            yield "archivo antes de $writer" => [$writer, true];
        }
    }

    #[DataProvider('matchWriters')]
    public function test_archive_and_match_writers_revalidate_in_both_orders(string $writer, bool $archiveFirst): void
    {
        $f = $this->writerFixture();
        $other = match ($writer) {
            'withdraw' => ['operation' => 'withdraw', 'withdrawal' => $this->withdrawalPayload($f)],
            'admin' => $this->writerPayload($f, $writer) + ['write_precondition' => AdministrativeMatchPrecondition::for($f['match'])],
            'ensure' => ['operation' => 'ensure', 'category' => $f['category']->id, 'player' => $this->registeredPlayer($f['category'])->id],
            default => $this->writerPayload($f, $writer),
        };
        $archive = $this->operation($f);
        [$first, $second, $before, $after] = $this->race(
            $archiveFirst ? $archive : $other,
            $archiveFirst ? $other : $archive,
            'categories', $writer === 'ensure' ? 'championships' : 'categories',
            $writer === 'ensure' ? $f['category']->championship_id : $f['category']->id,
        );
        $this->assertWinnerAndLoser($first, $second, $after);
        if ($archiveFirst) {
            $this->assertSame(CategoryArchivedException::class, $second['class']);
            $this->assertSame('postponed', $after['game_matches'][0]['status']);
            $this->assertCount(1, $after['category_archive_event_matches']);
            $this->assertCount(1, $after['category_archive_events']);
            $this->assertSame($before['match_result_reports'], $after['match_result_reports']);
            $this->assertSame($before['category_entry_withdrawals'], $after['category_entry_withdrawals']);
        } else {
            $this->assertSame(InvalidArgumentException::class, $second['class']);
            $this->assertStringContainsString('caducado', $second['chain'][0]['message']);
            $this->assertSame([], $after['category_archive_events']);
            $this->assertNull($after['categories'][0]['archived_at']);
        }
    }

    #[DataProvider('actions')]
    public function test_archive_and_registration_suggestion_serialize_on_the_championship(bool $archiveFirst): void
    {
        $f = $this->writerFixture(withMatch: false);
        $category = $f['category'];
        $category->championship->update([
            'registration_status' => 'open', 'registration_starts_at' => now()->subDay(),
            'registration_ends_at' => now()->addDay(),
        ]);
        $request = ['operation' => 'request-create', 'championship' => $category->championship_id,
            'user' => $f['players'][0]->user_id, 'suggestion' => $category->id];
        $archive = $this->operation($f);
        [$first, $second, , $after] = $this->race(
            $archiveFirst ? $archive : $request, $archiveFirst ? $request : $archive,
            'championships', 'championships', $category->championship_id,
        );
        $this->assertWinnerAndLoser($first, $second, $after);
        if ($archiveFirst) {
            $this->assertSame(CategoryArchivedException::class, $second['class']);
            $this->assertSame([], $after['championship_registration_requests']);
        } else {
            $this->assertStringContainsString('caducado', $second['chain'][0]['message']);
            $this->assertSame($category->id, $after['championship_registration_requests'][0]['suggested_category_id']);
        }
    }

    public static function leagueWriters(): iterable
    {
        foreach ([false, true] as $reactivate) {
            yield ($reactivate ? 'reactivar' : 'archivar').' primero' => [$reactivate, true];
            yield 'D07 antes de '.($reactivate ? 'reactivar' : 'archivar') => [$reactivate, false];
        }
    }

    #[DataProvider('leagueWriters')]
    public function test_archive_and_reactivation_with_d07(bool $reactivate, bool $archiveFirst): void
    {
        $f = $this->writerFixture(withMatch: false);
        $sibling = $this->writerFixture(withMatch: false);
        $sibling['category']->update(['championship_id' => $f['category']->championship_id]);
        if ($reactivate) {
            $this->archive($f);
        }
        $archive = $this->operation($f, $reactivate);
        $league = ['operation' => 'league', 'category' => $f['category']->id];
        [$first, $second, , $after] = $this->race(
            $archiveFirst ? $archive : $league, $archiveFirst ? $league : $archive,
            'championships', 'championships', $f['category']->championship_id,
        );
        $this->assertSame('ok', $first['status']);
        if (! $reactivate && ! $archiveFirst) {
            $this->assertWinnerAndLoser($first, $second, $after);
            $this->assertStringContainsString('caducado', $second['chain'][0]['message']);
        } else {
            $this->assertSame('ok', $second['status'], json_encode($second['chain'] ?? []));
            $this->assertSame([1, 1, 0], [$second['begins'], $second['commits'], $second['rollbacks']]);
            $this->assertSame(end($second['snapshots']), $after);
        }

        $generatedForArchive = ($archiveFirst === $reactivate);
        $rounds = array_count_values(array_column($after['rounds'], 'category_id'));
        $this->assertSame($generatedForArchive ? 3 : 0, $rounds[$f['category']->id] ?? 0);
        $this->assertSame(3, $rounds[$sibling['category']->id]);
        $this->assertSame($reactivate ? ['archived', 'reactivated'] : ($archiveFirst ? ['archived'] : []),
            array_column($after['category_archive_events'], 'action'));
    }

    public static function cupWriters(): iterable
    {
        foreach (['cup-regenerate-preparatory', 'cup-delete', 'cup-finals'] as $writer) {
            yield "$writer primero" => [$writer, false];
            yield "archivo antes de $writer" => [$writer, true];
        }
    }

    #[DataProvider('cupWriters')]
    public function test_archive_and_cup_in_both_orders(string $writer, bool $archiveFirst): void
    {
        $f = $this->writerFixture(withMatch: false);
        if ($writer !== 'cup-regenerate-preparatory') {
            app(GenerateCupService::class)->generateSemifinals($f['category']);
        }
        if ($writer === 'cup-finals') {
            foreach (GameMatch::all() as $match) {
                app(MatchResultService::class)->updateFromAdmin($match, $f['category']->id, CarbonImmutable::instance($match->scheduled_date),
                    $match->venue_id, 'validated', 10, 0, $f['admin'], AdministrativeMatchPrecondition::for($match));
            }
        }
        $archive = $this->operation($f);
        $cup = ['operation' => $writer, 'category' => $f['category']->id];
        [$first, $second, $before, $after] = $this->race(
            $archiveFirst ? $archive : $cup, $archiveFirst ? $cup : $archive,
            'championships', 'championships', $f['category']->championship_id,
        );
        $this->assertWinnerAndLoser($first, $second, $after);
        if ($archiveFirst) {
            $this->assertSame(CategoryArchivedException::class, $second['class']);
            $this->assertSame($before['rounds'], $after['rounds']);
            $this->assertCount(1, $after['category_archive_events']);
        } else {
            $this->assertStringContainsString('caducado', $second['chain'][0]['message']);
            $this->assertSame([], $after['category_archive_events']);
        }
    }

    public static function deletions(): iterable
    {
        foreach (['category', 'championship', 'season'] as $kind) {
            yield "$kind primero" => [$kind, false];
            yield "archivo antes de $kind" => [$kind, true];
        }
    }

    #[DataProvider('deletions')]
    public function test_archive_serializes_with_direct_and_ancestral_deletion(string $kind, bool $archiveFirst): void
    {
        $f = $this->writerFixture(withMatch: false);
        $category = $f['category'];
        $archive = $this->operation($f);
        $entity = match ($kind) {
            'category' => $category, 'championship' => $category->championship, 'season' => $category->championship->season,
        };
        $delete = ['operation' => 'delete', 'kind' => $kind, 'root' => $entity->id, 'admin' => $f['admin']->id, 'http' => 'service'];
        $waiting = $kind === 'category' ? 'categories' : 'championships';
        $id = $kind === 'category' ? $category->id : $category->championship_id;
        [$first, $second, , $after] = $this->race($archiveFirst ? $archive : $delete, $archiveFirst ? $delete : $archive,
            $waiting, $waiting, $id);
        $this->assertWinnerAndLoser($first, $second, $after);
        if ($archiveFirst) {
            $this->assertCount(1, $after['category_archive_events']);
            $this->assertNotNull($after['categories'][0]['archived_at']);
        } else {
            $this->assertSame(ModelNotFoundException::class, $second['class']);
            $this->assertSame([], $after['categories']);
            $this->assertSame([], $after['category_archive_events']);
        }
    }

    public static function actions(): array
    {
        return ['archivo primero' => [true], 'reactivación primero' => [false]];
    }

    #[DataProvider('actions')]
    public function test_opposite_archive_actions_reject_a_stale_proposal(bool $archiveFirst): void
    {
        $f = $this->writerFixture(withMatch: false);
        $archive = $this->operation($f);
        $this->archive($f);
        $reactivate = $this->operation($f, true);
        if ($archiveFirst) {
            $this->archive($f, true);
            $archive = $this->operation($f);
        }
        [$first, $second, , $after] = $this->race($archiveFirst ? $archive : $reactivate, $archiveFirst ? $reactivate : $archive,
            'championships', 'championships', $f['category']->championship_id);
        $this->assertWinnerAndLoser($first, $second, $after);
        $this->assertStringContainsString('caducado', $second['chain'][0]['message']);
        $this->assertSame($archiveFirst, $after['categories'][0]['archived_at'] !== null);
        $this->assertSame($archiveFirst ? 'archived' : 'reactivated', end($after['category_archive_events'])['action']);
    }

    #[DataProvider('actions')]
    public function test_archive_and_acquisition_serialize_on_the_venue_in_both_orders(bool $archiveFirst): void
    {
        $f = $this->writerFixture();
        $other = $this->writerFixture(withMatch: false);
        $round = $other['category']->rounds()->create(['type' => 'league', 'name' => 'Jornada', 'order' => 1]);
        $other['match'] = GameMatch::factory()->create([
            'round_id' => $round->id, 'home_entry_id' => $other['entries'][0]->id, 'away_entry_id' => $other['entries'][1]->id,
            'venue_id' => $f['venue']->id, 'scheduled_date' => '2027-07-02 18:00:00',
        ]);
        $archive = $this->operation($f);
        $admin = $this->writerPayload($other, 'admin') + [
            'write_precondition' => AdministrativeMatchPrecondition::for($other['match']),
        ];

        [$first, $second, $before, $after] = $this->race(
            $archiveFirst ? $archive : $admin, $archiveFirst ? $admin : $archive,
            'venues', 'venues', $f['venue']->id,
        );
        $this->assertSame(['scheduled', 'scheduled'], array_column($before['game_matches'], 'status'));
        $this->assertSame('ok', $second['status'], json_encode($second['chain'] ?? []));
        $this->assertSame([1, 1, 0], [$second['begins'], $second['commits'], $second['rollbacks']]);
        $this->assertSame(end($second['snapshots']), $after);
        $this->assertCount(1, $after['category_archive_event_matches']);

        if ($archiveFirst) {
            $this->assertSame('ok', $first['status']);
            $this->assertSame([1, 1, 0], [$first['begins'], $first['commits'], $first['rollbacks']]);
            $this->assertSame(['postponed', 'validated'], array_column($after['game_matches'], 'status'));
            $this->assertSame(['2027-07-02 17:00:00', '2027-07-02 17:00:00'], array_column($after['game_matches'], 'scheduled_date'));
        } else {
            $this->assertSame(VenueOccupancyConflictException::class, $first['class']);
            $this->assertSame([1, 0, 1], [$first['begins'], $first['commits'], $first['rollbacks']]);
            $this->assertSame(['postponed', 'scheduled'], array_column($after['game_matches'], 'status'));
            $this->assertSame(['2027-07-02 17:00:00', '2027-07-02 18:00:00'], array_column($after['game_matches'], 'scheduled_date'));
        }
        $this->assertSame([null, 1], array_column($after['game_matches'], 'occupancy_guard'));
    }

    private function archive(array $f, bool $reactivate = false): void
    {
        $operation = $this->operation($f, $reactivate);
        app(CategoryArchiveService::class)->confirm($f['category'], $reactivate ? 'reactivated' : 'archived', $f['admin'],
            'Operación concurrente de archivo', $operation['digest']);
    }

    private function operation(array $f, bool $reactivate = false): array
    {
        $action = $reactivate ? 'reactivated' : 'archived';
        $digest = app(CategoryArchiveService::class)->preview($f['category'], $action, $f['admin'])['digest'];

        return ['operation' => $reactivate ? 'reactivate' : 'archive', 'category' => $f['category']->id, 'user' => $f['admin']->id, 'digest' => $digest];
    }

    private function assertWinnerAndLoser(array $first, array $second, array $after): void
    {
        $this->assertSame('ok', $first['status'], json_encode($first['chain'] ?? []));
        $this->assertSame([1, 1, 0], [$first['begins'], $first['commits'], $first['rollbacks']]);
        $this->assertSame('exception', $second['status']);
        $this->assertSame([1, 0, 1], [$second['begins'], $second['commits'], $second['rollbacks']]);
        $this->assertSame([], array_values(array_filter($second['sql'], fn ($row) => preg_match('/^(insert|update|delete) /i', $row['sql']))));
        $this->assertSame(end($first['snapshots']), $after);
    }
}
