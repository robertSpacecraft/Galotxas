<?php

namespace Tests\Feature;

use App\Exceptions\CategoryDeletionConflictException;
use App\Models\Category;
use App\Models\Championship;
use App\Models\ChampionshipRegistrationRequest;
use App\Models\Player;
use App\Models\Season;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AncestorRaceTestCase;

class AncestorPaymentConcurrencyTest extends AncestorRaceTestCase
{
    public static function payments(): array
    {
        $cases = [];
        foreach ([['championship', 'pending', 'paid'], ['season', 'pending', 'paid'],
            ['championship', 'pending', 'pending'], ['season', 'pending', 'pending'],
            ['championship', 'paid', 'paid'], ['season', 'paid', 'paid'],
            ['championship', 'PAID', 'pending'], ['season', 'legacy_unknown', 'pending']] as [$kind, $initial, $next]) {
            foreach ([true, false] as $writerFirst) {
                foreach (['api', 'blade'] as $http) {
                    $cases[$kind.'-'.$initial.'-'.$next.'-'.($writerFirst ? 'payment' : 'delete').'-'.$http] = [$kind, $initial, $next, $writerFirst, $http];
                }
            }
        }

        return $cases;
    }

    private function paymentFixture(string $kind, string $payment = 'pending'): array
    {
        $season = Season::factory()->create();
        $first = Championship::factory()->create(['season_id' => $season->id]);
        $category = Category::factory()->create(['championship_id' => $first->id]);
        $championship = Championship::factory()->create(['season_id' => $season->id, 'registration_status' => 'open']);
        $this->assertSame(0, $championship->categories()->count());
        $player = Player::factory()->create();
        $request = DB::table('championship_registration_requests')->insertGetId([
            'championship_id' => $championship->id, 'user_id' => $player->user_id, 'player_id' => $player->id,
            'payment_status' => $payment, 'status' => 'pending',
        ]);
        $admin = User::factory()->admin()->create(['active' => true]);
        $root = $kind === 'season' ? $season : $championship;
        $key = $this->cover($root);

        return compact('root', 'season', 'first', 'category', 'championship', 'request', 'player', 'admin', 'key');
    }

    #[DataProvider('payments')]
    public function test_real_payment_controller_serializes_with_empty_championship_and_mixed_season(string $kind, string $initial, string $next, bool $writerFirst, string $http): void
    {
        $f = $this->paymentFixture($kind, $initial);
        $writer = ['operation' => 'payment', 'championship' => $f['championship']->id, 'request' => $f['request'],
            'payment_status' => $next, 'admin' => $f['admin']->id];
        $delete = ['operation' => 'delete', 'kind' => $kind, 'root' => $f['root']->id, 'admin' => $f['admin']->id, 'http' => $http];
        [$first, $second, $before, $after] = $this->race($writerFirst ? $writer : $delete, $writerFirst ? $delete : $writer,
            'championship_registration_requests', 'championship_registration_requests');
        [$payment, $deletion] = $writerFirst ? [$first, $second] : [$second, $first];
        $effective = $writerFirst ? $next : $initial;
        $deleted = in_array($effective, ['pending', 'not_required'], true);
        $this->assertDelete($deletion, $deleted, $http, $deleted ? null : CategoryDeletionConflictException::DEFERRED_MESSAGE);
        $this->assertSame('http', $payment['status']);
        if ($writerFirst || ! $deleted) {
            $this->assertSame(302, $payment['http'], $payment['body']);
            $this->assertArrayHasKey('success', $payment['flash']);
            $this->assertSame(1, $payment['commits']);
            if (! $deleted) {
                $this->assertSame(end($payment['snapshots']), $after);
                $row = array_values(array_filter($after['championship_registration_requests'], fn ($r) => (int) $r['id'] === $f['request']))[0];
                $this->assertSame($next, $row['payment_status']);
            }
        } else {
            $this->assertSame(404, $payment['http']);
            $this->assertSame(ChampionshipRegistrationRequest::class, $payment['http_failure']['missing_model']);
            $this->assertSame([], $payment['http_failure']['missing_ids'], 'firstOrFail preserves its standard typed absence without synthetic IDs');
            $this->assertArrayNotHasKey('success', $payment['flash']);
            $this->assertSame(0, $payment['commits']);
            $this->assertSame(1, $payment['rollbacks']);
        }
        if ($kind === 'season' && $deleted) {
            $this->assertNotContains($f['category']->id, array_column($after['categories'], 'id'));
            $this->assertNotContains($f['first']->id, array_column($after['championships'], 'id'));
        }
        $this->evidence['classification'] = compact('kind', 'initial', 'next', 'writerFirst', 'http', 'deleted');
    }

    public function test_low5_mixed_season_paid_empty_championship_blocks_every_sibling(): void
    {
        $f = $this->paymentFixture('season', 'paid');
        $pdo = $this->observer();
        $before = $this->snapshot($pdo);
        [$process, $directory] = $this->start(['operation' => 'delete', 'kind' => 'season', 'root' => $f['root']->id,
            'admin' => $f['admin']->id, 'http' => 'api']);
        $this->release($directory, 'start');
        $result = $this->outcome($process, $directory);
        $this->assertDelete($result, false, 'api', CategoryDeletionConflictException::DEFERRED_MESSAGE);
        $this->assertSame($before, $this->snapshot($pdo));
        $this->evidence += ['initial' => $before, 'final' => $this->snapshot($pdo),
            'classification' => ['proof_type' => 'single-process real service/FK', 'finding' => 'LOW-5', 'deleted' => false]];
    }

    public static function requestCreations(): array
    {
        $cases = [];
        foreach (['championship', 'season'] as $kind) {
            foreach ([true, false] as $writerFirst) {
                foreach (['api', 'blade'] as $http) {
                    $cases[$kind.'-'.($writerFirst ? 'committed-control' : 'delete-first').'-'.$http] = [$kind, $writerFirst, $http];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('requestCreations')]
    public function test_actual_request_creation_fk_wait_and_committed_first_control(string $kind, bool $writerFirst, string $http): void
    {
        $f = $this->paymentFixture($kind);
        DB::table('championship_registration_requests')->where('id', $f['request'])->delete();
        $writer = ['operation' => 'request-create', 'championship' => $f['championship']->id, 'user' => $f['player']->user_id];
        $delete = ['operation' => 'delete', 'kind' => $kind, 'root' => $f['root']->id, 'admin' => $f['admin']->id, 'http' => $http];
        if ($writerFirst) {
            // submit() is autocommit: an after-execute pause cannot hold its FK
            // locks. This is explicitly a committed-first control, not a race.
            $pdo = $this->observer();
            $this->evidence['initial'] = $this->snapshot($pdo);
            [$a, $ad] = $this->start($writer);
            $this->release($ad, 'start');
            $created = $this->outcome($a, $ad);
            $this->assertSame('ok', $created['status']);
            $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM championship_registration_requests WHERE id='.(int) $created['created'])->fetchColumn());
            [$b, $bd] = $this->start($delete);
            $this->release($bd, 'start');
            $deletion = $this->outcome($b, $bd);
            $this->evidence['final'] = $this->snapshot($pdo);
            $this->evidence['classification'] = ['proof_type' => 'committed-first serial control', 'kind' => $kind, 'http' => $http];
        } else {
            [$deletion, $created, $before, $after] = $this->race($delete, $writer,
                $kind === 'season' ? 'championships' : 'championships', 'championships');
            $this->assertSame('exception', $created['status']);
            $this->assertSame(QueryException::class, $created['class']);
            $this->assertSame(1452, $created['errno']);
            $this->assertSame(0, $created['begins']);
            $this->assertSame(0, $created['commits']);
            $this->assertSame([], $after['championship_registration_requests']);
            $this->evidence['classification'] = ['proof_type' => 'real autocommit INSERT/FK race', 'kind' => $kind, 'http' => $http];
        }
        $this->assertDelete($deletion, true, $http);
    }
}
