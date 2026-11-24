<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\GameMatch;
use App\Models\Player;
use App\Models\Round;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AncestorRaceTestCase;

class AncestorPhysicalConcurrencyTest extends AncestorRaceTestCase
{
    public static function edges(): array
    {
        $cases = [];
        foreach (['home_entry_id', 'away_entry_id', 'winner_entry_id', 'previous_winner_entry_id'] as $column) {
            foreach (['championship', 'season'] as $kind) {
                foreach ([true, false] as $writerFirst) {
                    foreach (['api', 'blade'] as $http) {
                        $cases[$column.'-'.$kind.'-'.($writerFirst ? 'fk' : 'delete').'-'.$http] = [$column, $kind, $writerFirst, $http];
                    }
                }
            }
        }

        return $cases;
    }

    #[DataProvider('edges')]
    public function test_synthetic_cross_category_fk_is_physical_atomic_and_never_a_sporting_deny(string $column, string $kind, bool $writerFirst, string $http): void
    {
        $f = $this->writerFixture();
        $h = $this->hierarchy($kind, $f['category']);
        $foreign = $this->writerFixture(withMatch: false);
        $match = GameMatch::factory()->create(['round_id' => Round::factory()->create(['category_id' => $foreign['category']->id])->id,
            'home_entry_id' => $foreign['entries'][0]->id, 'away_entry_id' => $foreign['entries'][1]->id,
            'scheduled_date' => null, 'venue_id' => null]);
        $this->cover($h['root']);
        $writer = ['operation' => 'physical-entry-fk', 'column' => $column, 'foreign_match' => $match->id,
            'entry' => $f['entries'][0]->id, 'barriers' => [['contains' => 'update `game_matches`', 'for_update' => false]]];
        if ($column === 'previous_winner_entry_id') {
            $foreign['entries'][0]->update(['status' => 'withdrawn']);
            $withdrawal = DB::table('category_entry_withdrawals')->insertGetId(['category_entry_id' => $foreign['entries'][0]->id,
                'actor_user_id' => $f['admin']->id, 'reason' => 'Physical FK fixture, no operational cross-category writer',
                'confirmed_digest' => hash('sha256', 'physical fixture'), 'withdrawn_at' => '2026-11-24 08:00:00']);
            $writer = ['operation' => 'physical-causal-fk', 'row' => ['withdrawal_id' => $withdrawal,
                'game_match_id' => $match->id, 'action' => 'legacy_annulled', 'previous_status' => 'validated',
                'previous_home_score' => 10, 'previous_away_score' => 0, 'previous_winner_entry_id' => $f['entries'][0]->id],
                'barriers' => [['contains' => 'insert into `category_entry_withdrawal_matches`', 'for_update' => false]]];
        }
        $delete = ['operation' => 'delete', 'kind' => $kind, 'root' => $h['root']->id, 'admin' => $f['admin']->id, 'http' => $http];
        if (! $writerFirst) {
            $delete['barriers'] = [['contains' => 'from `category_entries` force index (PRIMARY)']];
        }
        [$first, $second, $before, $after] = $this->race($writerFirst ? $writer : $delete,
            $writerFirst ? $delete : $writer, 'category_entries', 'category_entries');
        [$fk, $deletion] = $writerFirst ? [$first, $second] : [$second, $first];
        if ($writerFirst) {
            $this->assertSame('ok', $fk['status']);
            $this->assertSame(1, $fk['commits']);
            $this->assertTechnicalFailure($deletion, $kind, $http, null);
            $this->assertSame(end($fk['snapshots']), $after);
        } else {
            $this->assertDelete($deletion, true, $http);
            $this->assertSame('exception', $fk['status']);
            $this->assertSame(QueryException::class, $fk['class']);
            $this->assertSame(1452, $fk['errno']);
            $this->assertSame(0, $fk['commits']);
            $this->assertSame(1, $fk['rollbacks']);
            $this->assertSame(array_values(array_filter($before['game_matches'], fn ($r) => (int) $r['id'] === $match->id)),
                array_values(array_filter($after['game_matches'], fn ($r) => (int) $r['id'] === $match->id)));
            $this->assertSame($before['category_entry_withdrawals'], $after['category_entry_withdrawals']);
            $this->assertSame($before['category_entry_withdrawal_matches'], $after['category_entry_withdrawal_matches']);
        }
        $this->evidence['classification'] = ['proof_type' => 'synthetic SQL / real FK race',
            'column' => $column, 'kind' => $kind, 'writer_first' => $writerFirst, 'http' => $http];
    }

    private function assertTechnicalFailure(array $result, string $kind, string $http, ?int $errno): void
    {
        if ($http === 'api') {
            $this->assertSame(500, $result['http']);
            $error = $result['json']['error'];
        } else {
            $this->assertSame(302, $result['http']);
            $error = $result['flash']['ancestor_deletion_diagnostic'];
            $this->assertArrayNotHasKey('success', $result['flash']);
            $this->assertTrue($result['visible_error']);
        }
        $this->assertSame($kind.'_deletion_failed', $error['code']);
        $this->assertSame('rolled_back', $error['outcome']);
        $this->assertFalse($error['retryable']);
        $this->assertTrue(Str::isUuid($error['incident_id']));
        $this->assertSame($error['incident_id'], $result['diagnostics'][0]['incident_id']);
        $this->assertSame($errno, $result['diagnostics'][0]['errno']);
        $this->assertSame(1, $result['begins']);
        $this->assertSame(0, $result['commits']);
        $this->assertSame(1, $result['rollbacks']);
        $this->assertSame([], $result['media_deletes']);
        $this->assertStringNotContainsString('SQLSTATE', $result['body']);
        $this->assertStringNotContainsString('QueryException', $result['body']);
    }

    public static function ancestorsAndChannels(): array
    {
        return [['championship', 'api'], ['championship', 'blade'], ['season', 'api'], ['season', 'blade']];
    }

    #[DataProvider('ancestorsAndChannels')]
    public function test_actual_sporting_writer_forces_real_1205_and_entire_e6_rollback(string $kind, string $http): void
    {
        $f = $this->writerFixture();
        $h = $this->hierarchy($kind, $f['category']);
        $this->cover($h['root']);
        $pdo = $this->observer();
        $before = $this->snapshot($pdo);
        $this->evidence['initial'] = $before;
        [$a, $ad, $aid] = $this->start($this->writerPayload($f, 'report') + ['category' => $f['category']->id,
            'barriers' => [['contains' => 'from `categories`']]]);
        $this->release($ad, 'start');
        $this->held($ad);
        [$b, $bd, $bid] = $this->start(['operation' => 'delete', 'kind' => $kind, 'root' => $h['root']->id,
            'admin' => $f['admin']->id, 'http' => $http, 'lock_timeout' => 1]);
        $this->release($bd, 'start');
        $wait = $this->waiting($pdo, $bid, $aid, $bd, 'categories');
        $this->assertSame('READ COMMITTED', $wait[0]['requester_isolation']);
        $deletion = $this->outcome($b, $bd);
        $this->assertTechnicalFailure($deletion, $kind, $http, 1205);
        $errors = array_values(array_filter($deletion['sql'], fn ($r) => ($r['error']['errno'] ?? null) === 1205));
        $this->assertCount(1, $errors);
        $this->assertTrue($errors[0]['error']['physical_on_statement_error'], '1205 first fails the statement; E6 must roll back the unit');
        $this->assertSame($before, $this->snapshot($pdo));
        $probe = $this->observer(false);
        $probe->beginTransaction();
        try {
            $this->assertSame($h['root']->id, (int) $probe->query('SELECT id FROM '.$kind.'s WHERE id='.$h['root']->id.' FOR UPDATE NOWAIT')->fetchColumn());
        } finally {
            $probe->rollBack();
        }
        $this->release($ad, 'release0');
        $writer = $this->outcome($a, $ad);
        $this->assertSame('ok', $writer['status']);
        $after = $this->snapshot($pdo);
        $this->assertSame(end($writer['snapshots']), $after);
        $this->evidence += ['final' => $after, 'classification' => ['proof_type' => 'real production report/ancestor 1205',
            'kind' => $kind, 'http' => $http, 'statement_failed_while_transaction_active' => true, 'unit_rolled_back' => true]];
    }

    #[DataProvider('ancestorsAndChannels')]
    public function test_physical_legacy_request_transfer_cycle_gives_real_1213_with_complete_e6_victim(string $kind, string $http): void
    {
        $f = $this->writerFixture(withMatch: false);
        $h = $this->hierarchy($kind, $f['category']);
        $external = Category::factory()->create();
        $requests = [];
        for ($i = 0; $i < 20; $i++) {
            $player = Player::factory()->create();
            $requests[] = DB::table('championship_registration_requests')->insertGetId([
                'championship_id' => $external->championship_id, 'suggested_category_id' => $f['category']->id,
                'user_id' => $player->user_id, 'player_id' => $player->id, 'payment_status' => 'pending',
            ]);
        }
        $this->cover($h['root']);
        $pdo = $this->observer();
        $before = $this->snapshot($pdo);
        $this->evidence['initial'] = $before;
        [$a, $ad, $aid] = $this->start(['operation' => 'delete', 'kind' => $kind, 'root' => $h['root']->id,
            'admin' => $f['admin']->id, 'http' => $http, 'barriers' => [['contains' => 'from `categories` force index (PRIMARY)']]]);
        $this->release($ad, 'start');
        $this->held($ad);
        [$b, $bd, $bid] = $this->start(['operation' => 'physical-request-transfer', 'request' => $requests[0],
            'championship' => $h['championship']->id, 'weight_rows' => $requests]);
        $this->release($bd, 'start');
        $this->until(fn () => is_file($bd.'/transfer_locked'), 'physical request ownership', $bd);
        $this->release($bd, 'transfer_continue');
        $wait = $this->waiting($pdo, $bid, $aid, $bd, 'championships');
        $this->assertSame('READ COMMITTED', $wait[0]['blocker_isolation']);
        $this->release($ad, 'release0');
        $deletion = $this->outcome($a, $ad);
        $transfer = $this->outcome($b, $bd);
        $this->assertTechnicalFailure($deletion, $kind, $http, 1213);
        $this->assertSame('ok', $transfer['status'], json_encode($transfer['chain'] ?? []));
        $this->assertSame(1, $transfer['commits']);
        $after = $this->snapshot($pdo);
        $this->assertSame(end($transfer['snapshots']), $after);
        foreach (['seasons', 'championships', 'categories', 'category_entries', 'teams', 'team_members'] as $table) {
            $this->assertSame($before[$table], $after[$table], 'No partial cascade in E6 victim: '.$table);
        }
        $status = $pdo->query('SHOW ENGINE INNODB STATUS')->fetch(\PDO::FETCH_ASSOC);
        $this->assertStringContainsString('LATEST DETECTED DEADLOCK', $status['Status']);
        $this->evidence += ['final' => $after, 'innodb_deadlock_status' => $status,
            'classification' => ['proof_type' => 'synthetic request ownership transfer / real FK 1213',
                'victim_connection' => $aid, 'winner_connection' => $bid, 'kind' => $kind, 'http' => $http,
                'operational_transfer_endpoint_exists' => false, 'destructive_retry' => false]];
    }
}
