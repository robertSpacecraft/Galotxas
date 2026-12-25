<?php

namespace Tests\Feature;

use App\Models\Championship;
use App\Models\Season;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AncestorRaceTestCase;

class AncestorMembershipConcurrencyTest extends AncestorRaceTestCase
{
    public static function navigationStates(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('navigationStates')]
    public function test_low9_real_reassignment_after_binding_distinguishes_success_and_error_navigation(bool $protected): void
    {
        $f = $this->writerFixture();
        $h = $this->hierarchy('championship', $f['category']);
        if ($protected) {
            $f['match']->update(['home_score' => 0]);
        }
        $oldSeason = $h['season'];
        $newSeason = Season::factory()->create();
        $attributes = $h['championship']->only(['name', 'type', 'status', 'registration_status', 'start_date', 'end_date'])
            + ['season_id' => $newSeason->id, 'is_public' => false];
        $writer = ['operation' => 'championship-update', 'championship' => $h['championship']->id, 'attributes' => $attributes,
            'barriers' => [['contains' => 'update `championships`', 'for_update' => false]]];
        $delete = ['operation' => 'delete', 'kind' => 'championship', 'root' => $h['root']->id, 'admin' => $f['admin']->id, 'http' => 'blade'];
        [$mutation, $deletion, $before, $after] = $this->race($writer, $delete, 'championships', 'championships');
        $this->assertSame('ok', $mutation['status']);
        $this->assertDelete($deletion, ! $protected, 'blade');
        $this->assertSame('/admin/seasons/'.($protected ? $newSeason->id : $oldSeason->id).'/championships',
            parse_url($deletion['location'], PHP_URL_PATH));
        $this->assertContains($oldSeason->id, array_column($after['seasons'], 'id'));
        $this->assertContains($newSeason->id, array_column($after['seasons'], 'id'));
        $this->evidence['classification'] = ['proof_type' => 'real reassignment / bound Blade root race',
            'finding' => 'LOW-9', 'protected' => $protected, 'old_season' => $oldSeason->id, 'new_season' => $newSeason->id,
            'stale_success_navigation_reachable' => ! $protected, 'integrity_effect' => false];
    }

    public static function mutations(): array
    {
        $cases = [];
        foreach ([['category-create', 'championship'], ['category-create', 'season'], ['championship-create', 'season'],
            ['championship-update', 'championship'], ['championship-update', 'season'], ['season-update', 'season'],
            ['move-in', 'season'], ['move-out', 'season']] as [$operation, $kind]) {
            foreach ([true, false] as $writerFirst) {
                foreach (['api', 'blade'] as $http) {
                    $cases[$operation.'-'.$kind.'-'.($writerFirst ? 'writer' : 'delete').'-'.$http] = [$operation, $kind, $writerFirst, $http];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('mutations')]
    public function test_actual_membership_service_and_parent_fk_boundaries(string $operation, string $kind, bool $writerFirst, string $http): void
    {
        $f = $this->writerFixture();
        $h = $this->hierarchy($kind, $f['category']);
        $this->cover($h['root']);
        $this->cover($h['sibling']);
        $championship = $h['championship'];
        $attributes = $championship->only(['season_id', 'name', 'type', 'status', 'registration_status', 'start_date', 'end_date']);
        $attributes += ['is_public' => false];
        $attributes['name'] = 'Changed championship';
        $payload = ['operation' => $operation, 'championship' => $championship->id, 'attributes' => $attributes];
        $barrier = 'championships';
        $waiting = $writerFirst ? 'championships' : 'championships';
        if ($operation === 'category-create') {
            $payload['attributes'] = ['name' => 'New descendant', 'status' => 'pending', 'gender' => 'female', 'age_group' => 'open', 'is_public' => false];
            $payload['barriers'] = [['contains' => 'insert into `categories`', 'for_update' => false]];
        } elseif ($operation === 'championship-create') {
            $payload['attributes']['name'] = 'New championship';
            $payload['barriers'] = [['contains' => 'insert into `championships`', 'for_update' => false]];
            $waiting = 'seasons';
        } elseif ($operation === 'season-update') {
            $payload = ['operation' => $operation, 'season' => $h['season']->id,
                'attributes' => ['name' => 'Changed season', 'status' => 'planned', 'is_public' => false]];
            $barrier = $waiting = 'seasons';
        } elseif ($operation === 'move-in') {
            $f['match']->update(['scheduled_date' => '2027-07-02 18:00:00']);
            $foreign = $this->writerFixture();
            // Protected legacy result exists before the incoming reassignment.
            $foreign['match']->update(['home_score' => 0]);
            $championship = $foreign['category']->championship;
            $payload['operation'] = 'championship-update';
            $payload['championship'] = $championship->id;
            $payload['attributes'] = $championship->only(['name', 'type', 'status', 'registration_status', 'start_date', 'end_date'])
                + ['season_id' => $h['season']->id, 'is_public' => false];
            $payload['barriers'] = [['contains' => 'update `championships`', 'for_update' => false]];
            $waiting = 'seasons';
        } elseif ($operation === 'move-out') {
            $f['match']->update(['home_score' => 0]);
            $payload['operation'] = 'championship-update';
            $payload['attributes']['season_id'] = Season::factory()->create()->id;
        }
        $deletion = ['operation' => 'delete', 'kind' => $kind, 'root' => $h['root']->id, 'admin' => $f['admin']->id, 'http' => $http];
        if (! $writerFirst) {
            $barrier = $operation === 'move-in' ? 'seasons' : 'categories';
        }
        [$first, $second, $before, $after] = $this->race($writerFirst ? $payload : $deletion,
            $writerFirst ? $deletion : $payload, $barrier, $waiting);
        [$writer, $delete] = $writerFirst ? [$first, $second] : [$second, $first];
        $this->evidence['classification'] = compact('operation', 'kind', 'writerFirst', 'http');
        if ($operation === 'move-out' && $writerFirst) {
            // E6 enumerated the old membership while waiting for the row. A
            // committed move out is revalidated, never silently cascaded away.
            if ($http === 'api') {
                $this->assertSame(500, $delete['http']);
                $this->assertSame('rolled_back', $delete['json']['error']['outcome']);
                $this->assertFalse($delete['json']['error']['retryable']);
            } else {
                $this->assertSame('rolled_back', $delete['flash']['ancestor_deletion_diagnostic']['outcome']);
                $this->assertTrue($delete['visible_error']);
            }
            $this->assertSame('ok', $writer['status'], json_encode($writer['chain'] ?? []));
            $this->assertSame(0, $delete['commits']);
            $this->assertSame(1, $delete['begins']);
            $this->assertSame(1, $delete['rollbacks']);
            $this->assertSame([], $delete['media_deletes']);
            $this->assertSame(end($writer['snapshots']), $after);

            return;
        }
        $protected = $operation === 'move-out' || $operation === 'move-in' && $writerFirst;
        $deleted = ! $protected;
        $this->assertDelete($delete, $deleted, $http);
        if ($writerFirst || ! $deleted) {
            $this->assertSame('ok', $writer['status'], json_encode($writer['chain'] ?? []));
            $this->assertGreaterThanOrEqual(1, $writer['commits']);
            if (! $deleted) {
                $this->assertSame(end($writer['snapshots']), $after);
            }
            if ($deleted && in_array($operation, ['category-create', 'championship-create'], true)) {
                $table = $operation === 'category-create' ? 'categories' : 'championships';
                $this->assertNotContains($writer['created'], array_column($after[$table], 'id'));
                if ($operation === 'category-create') {
                    $committed = end($writer['snapshots']);
                    $this->assertContains($writer['created'], array_column($committed['league_category_geneses'], 'category_id'));
                    $this->assertNotContains($writer['created'], array_column($after['league_category_geneses'], 'category_id'));
                }
                $lockQueries = array_filter($delete['sql'], fn ($row) => str_contains($row['sql'], 'from `'.$table.'` force index (PRIMARY)') && str_contains($row['sql'], 'for update'));
                $this->assertNotEmpty(array_filter($lockQueries, fn ($row) => preg_match('/\b'.$writer['created'].'\b/', $row['sql']) === 1), 'New committed descendant must enter the locked set');
            }
        } else {
            $this->assertSame('exception', $writer['status']);
            $fk = in_array($operation, ['championship-create', 'move-in'], true);
            $this->assertSame($fk ? QueryException::class : ModelNotFoundException::class, $writer['class'], json_encode($writer['chain']));
            $this->assertSame($fk ? 1452 : null, $writer['errno']);
            $this->assertSame(0, $writer['commits']);
            $this->assertSame(1, $writer['rollbacks']);
            if (! $fk) {
                $this->assertSame($operation === 'season-update' ? Season::class : Championship::class, $writer['missing_model']);
                if ($operation === 'category-create') {
                    $this->assertSame([$championship->id], $writer['missing_ids']);
                    $this->assertSame([], array_values(array_filter($writer['sql'],
                        fn (array $statement) => preg_match('/^insert into `(?:categories|league_category_geneses)`/i', $statement['sql']))));
                }
            }
        }
        $this->assertSame(! $deleted, in_array($h['root']->id, array_column($after[$kind.'s'], 'id')));
        if ($deleted) {
            $this->assertNotContains($h['sibling']->id, array_column($after['categories'], 'id'));
        }
        if ($operation === 'move-in' && ! $writerFirst) {
            $this->assertSame(array_values(array_filter($before['game_matches'], fn ($row) => (int) $row['id'] === $foreign['match']->id)),
                array_values(array_filter($after['game_matches'], fn ($row) => (int) $row['id'] === $foreign['match']->id)),
                'Foreign protected match survives failed reassignment');
            $this->assertContains($championship->id, array_column($after['championships'], 'id'));
        }
    }
}
