<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Championship;
use App\Models\Player;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AncestorRaceTestCase;

class AncestorCrossSuggestionConcurrencyTest extends AncestorRaceTestCase
{
    private function crossFixture(bool $paid): array
    {
        $a = Championship::factory()->create();
        $b = Championship::factory()->create();
        $ca = Category::factory()->create(['championship_id' => $a->id]);
        $cb = Category::factory()->create(['championship_id' => $b->id]);
        $rows = [];
        foreach ([[$a, $cb, 'pending'], [$b, $ca, $paid ? 'paid' : 'pending'], [$b, $ca, 'pending'],
            [$a, $cb, 'pending'], [$b, $ca, 'not_required'], [$a, $cb, 'pending']] as [$owner, $suggestion, $payment]) {
            $player = Player::factory()->create();
            // Legacy cross-suggestions cannot be created by the operational
            // submit service, which validates same-Championship membership.
            $rows[] = DB::table('championship_registration_requests')->insertGetId([
                'championship_id' => $owner->id, 'suggested_category_id' => $suggestion->id,
                'user_id' => $player->user_id, 'player_id' => $player->id, 'payment_status' => $payment,
            ]);
        }
        $admin = User::factory()->admin()->create(['active' => true]);
        $key = $this->cover($a);
        $this->cover($b, $key);

        return compact('a', 'b', 'ca', 'cb', 'rows', 'admin', 'key');
    }

    public static function crossDeletes(): array
    {
        $cases = [];
        foreach ([false, true] as $paid) {
            foreach ([false, true] as $bFirst) {
                foreach (['api', 'blade'] as $http) {
                    $cases[($paid ? 'mixed-paid' : 'all-pending').'-'.($bFirst ? 'b-first' : 'a-first').'-'.$http] = [$paid, $bFirst, $http];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('crossDeletes')]
    public function test_two_championship_deletes_use_one_primary_union_with_six_cross_requests(bool $paid, bool $bFirst, string $http): void
    {
        $f = $this->crossFixture($paid);
        $a = ['operation' => 'delete', 'kind' => 'championship', 'root' => $f['a']->id, 'admin' => $f['admin']->id, 'http' => $http];
        $b = [...$a, 'root' => $f['b']->id];
        [$first, $second, $before, $after, $locks] = $this->race($bFirst ? $b : $a, $bFirst ? $a : $b,
            'championship_registration_requests', 'championship_registration_requests');
        [$ar, $br] = $bFirst ? [$second, $first] : [$first, $second];
        $this->assertDelete($ar, true, $http);
        $this->assertDelete($br, ! $paid, $http);
        $this->assertSame('PRIMARY', $locks[0]['lock_index']);
        $this->assertSame((string) min($f['rows']), $locks[0]['lock_data']);
        foreach ([$ar, $br] as $result) {
            $union = array_values(array_filter($result['sql'], fn ($r) => str_contains($r['sql'], 'from `championship_registration_requests`') && str_contains($r['sql'], 'for update')));
            $this->assertCount(1, $union, 'No earlier/later request locking batch');
            $this->assertStringContainsString('force index (PRIMARY)', $union[0]['sql']);
            $this->assertStringContainsString('order by `id` asc for update', $union[0]['sql']);
        }
        $this->assertNotContains($f['a']->id, array_column($after['championships'], 'id'));
        $this->assertSame($paid, in_array($f['b']->id, array_column($after['championships'], 'id')));
        $this->assertCount($paid ? 3 : 0, $after['championship_registration_requests']);
        foreach ($after['championship_registration_requests'] as $request) {
            $this->assertSame($f['b']->id, (int) $request['championship_id']);
            $this->assertNull($request['suggested_category_id']);
        }
        $this->assertSame($paid, Storage::disk('e6_ancestor_race')->exists($f['key']));
        $this->assertSame($paid ? 0 : 1, count(array_filter([...$ar['media_deletes'], ...$br['media_deletes']], fn ($r) => $r['key'] === $f['key'])));
        $this->evidence['classification'] = compact('paid', 'bFirst', 'http');
    }

    public function test_six_row_union_waits_at_low_external_paid_request_without_locking_higher_owned_rows_first(): void
    {
        $f = $this->crossFixture(true);
        // The lowest request must be external to the deletion root. Delete B,
        // whose own low request is now paid; clear only its own payment first.
        DB::table('championship_registration_requests')->where('id', $f['rows'][1])->update(['payment_status' => 'pending']);
        DB::table('championship_registration_requests')->where('id', $f['rows'][0])->update(['payment_status' => 'paid']);
        $pay = ['operation' => 'payment', 'championship' => $f['a']->id, 'request' => $f['rows'][0],
            'payment_status' => 'paid', 'admin' => $f['admin']->id, 'barriers' => [['contains' => 'from `championship_registration_requests`']]];
        $delete = ['operation' => 'delete', 'kind' => 'championship', 'root' => $f['b']->id, 'admin' => $f['admin']->id, 'http' => 'api'];
        $pdo = $this->observer();
        $this->evidence['initial'] = $this->snapshot($pdo);
        [$a, $ad, $aid] = $this->start($pay);
        $this->release($ad, 'start');
        $this->held($ad);
        [$b, $bd, $bid] = $this->start($delete);
        $this->release($bd, 'start');
        $locks = $this->waiting($pdo, $bid, $aid, $bd, 'championship_registration_requests');
        $this->assertSame('READ COMMITTED', $locks[0]['requester_isolation']);
        $this->assertSame('PRIMARY', $locks[0]['lock_index']);
        $this->assertSame((string) $f['rows'][0], $locks[0]['lock_data']);
        $probe = $this->observer(false);
        $probe->beginTransaction();
        try {
            $this->assertSame($f['rows'][1], (int) $probe->query('SELECT id FROM championship_registration_requests WHERE id='.$f['rows'][1].' FOR UPDATE NOWAIT')->fetchColumn());
        } finally {
            $probe->rollBack();
        }
        $this->evidence['physical_higher_primary_probe'] = ['row' => $f['rows'][1], 'free_while_waiting_low' => true,
            'explain' => $pdo->query('EXPLAIN '.$locks[0]['trx_query'])->fetchAll(PDO::FETCH_ASSOC)];
        $this->release($ad, 'release0');
        $payment = $this->outcome($a, $ad);
        $deletion = $this->outcome($b, $bd);
        $this->assertSame(302, $payment['http']);
        $this->assertDelete($deletion, true, 'api');
        $after = $this->snapshot($pdo);
        $this->assertCount(3, $after['championship_registration_requests']);
        foreach ($after['championship_registration_requests'] as $row) {
            $this->assertSame($f['a']->id, (int) $row['championship_id']);
            $this->assertNull($row['suggested_category_id']);
        }
        $this->evidence += ['final' => $after, 'classification' => ['proof_type' => 'real payment and physical six-row union proof']];
    }
}
