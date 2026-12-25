<?php

namespace Tests\Feature;

use App\Exceptions\LeagueOfficializationNotReadyException;
use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Models\CategoryEntry;
use App\Models\CategoryEntryWithdrawal;
use App\Models\CategoryEntryWithdrawalMatch;
use App\Services\OfficializeLeagueResultService;
use App\Services\OfficialResultLockService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\TestCase;

class LeagueOfficializationWithdrawalConcurrencyTest extends TestCase
{
    use CreatesOfficialLeagueFixture;
    use DatabaseTruncation;

    protected function tearDown(): void
    {
        try {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $this->truncateTablesForAllConnections();
        } finally {
            parent::tearDown();
        }
    }

    #[DataProvider('concurrentEvidence')]
    public function test_officialization_waits_on_category_and_rejects_evidence_committed_under_its_own_root(string $change): void
    {
        $fixture = $this->createReadySinglesLeague(instrumented: true);
        $foreign = $this->createReadySinglesLeague();
        $actor = $this->createActiveAdmin();
        $extra = CategoryEntry::factory()->playerEntry()->create(['category_id' => $fixture['category']->id, 'status' => 'pending']);
        DB::beginTransaction();
        app(OfficialResultLockService::class)->lockCategoryAndCurrentOfficialResults($fixture['category']);
        if ($change === 'status') {
            $extra->update(['status' => 'withdrawn']);
        } else {
            $withdrawal = CategoryEntryWithdrawal::create([
                'category_entry_id' => $change === 'record' ? $fixture['entries']->first()->id : $foreign['entries']->first()->id,
                'actor_user_id' => $actor->id, 'reason' => 'Retirada concurrente',
                'confirmed_digest' => str_repeat('b', 64), 'withdrawn_at' => now(),
            ]);
            if ($change !== 'record') {
                $payload = [
                    'withdrawal_id' => $withdrawal->id,
                    'game_match_id' => $change === 'match evidence' ? $fixture['matches']->first()->id : $foreign['matches']->first()->id,
                    'action' => 'not_played', 'previous_status' => 'scheduled',
                ];
                if ($change === 'previous winner') {
                    $payload = array_merge($payload, [
                        'action' => 'legacy_annulled', 'previous_status' => 'validated',
                        'previous_home_score' => 10, 'previous_away_score' => 0,
                        'previous_winner_entry_id' => $fixture['entries']->first()->id,
                    ]);
                }
                CategoryEntryWithdrawalMatch::create($payload);
            }
        }
        $process = new Process([
            PHP_BINARY, base_path('tests/Support/LeagueOfficializationWithdrawalRaceWorker.php'),
            (string) $fixture['category']->id, (string) $actor->id,
        ], base_path(), timeout: 30);
        try {
            $process->start();
            $this->waitForCategoryLock($process);
            DB::commit();
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $outcome = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('exception', $outcome['status']);
            if ($change === 'record') {
                $this->assertSame(LeagueOfficializationNotReadyException::class, $outcome['class']);
                $this->assertContains('league_unproven_withdrawal', $outcome['codes']);
            } else {
                $this->assertSame(OfficialResultSourceIntegrityException::class, $outcome['class']);
            }
            $this->assertDatabaseCount('category_official_results', 0);
        } finally {
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }
    }

    public static function concurrentEvidence(): array
    {
        return [['status'], ['record'], ['match evidence'], ['previous winner']];
    }

    public function test_clean_officialization_does_not_lock_unrelated_foreign_evidence_or_its_owners(): void
    {
        $fixture = $this->createReadySinglesLeague(instrumented: true);
        $foreign = $this->createReadySinglesLeague();
        $actor = $this->createActiveAdmin();
        $withdrawal = CategoryEntryWithdrawal::create([
            'category_entry_id' => $foreign['entries']->first()->id, 'actor_user_id' => $actor->id,
            'reason' => 'Retirada ajena', 'confirmed_digest' => str_repeat('c', 64), 'withdrawn_at' => now(),
        ]);
        CategoryEntryWithdrawalMatch::create([
            'withdrawal_id' => $withdrawal->id, 'game_match_id' => $foreign['matches']->first()->id,
            'action' => 'legacy_annulled', 'previous_status' => 'validated',
            'previous_home_score' => 10, 'previous_away_score' => 0,
            'previous_winner_entry_id' => $foreign['entries']->first()->id,
        ]);
        $foreignConnection = DB::build(config('database.connections.'.config('database.default')));
        try {
            $foreignConnection->beginTransaction();
            foreach (['categories' => $foreign['category']->id,
                'category_entry_withdrawals' => $withdrawal->id] as $table => $id) {
                $foreignConnection->table($table)->where('id', $id)->lockForUpdate()->get();
            }
            $foreignConnection->table('category_entry_withdrawal_matches')->where('withdrawal_id', $withdrawal->id)->lockForUpdate()->get();
            DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

            $result = app(OfficializeLeagueResultService::class)->officialize($fixture['category'], $actor);
            $this->assertSame(1, $result->version);
        } finally {
            $foreignConnection->rollBack();
            $foreignConnection->disconnect();
            DB::statement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }
    }

    private function waitForCategoryLock(Process $process): void
    {
        $ownConnection = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline && $process->isRunning()) {
            foreach (DB::select('SHOW FULL PROCESSLIST') as $row) {
                if ((int) $row->Id !== $ownConnection
                    && str_contains(strtolower((string) $row->Info), 'from `categories`')
                    && str_contains(strtolower((string) $row->Info), 'for update')) {
                    return;
                }
            }
            usleep(20_000);
        }
        $this->fail('No se observó la espera category-first: '.$process->getOutput().$process->getErrorOutput());
    }
}
