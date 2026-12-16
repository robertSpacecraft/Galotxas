<?php

namespace Tests\Feature;

use App\Exceptions\LeagueOfficializationNotReadyException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Exceptions\OfficialResultTransactionInvalidatedException;
use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\CategoryOfficialResult;
use App\Models\CategoryRegistration;
use App\Models\Player;
use App\Models\Round;
use App\Models\User;
use App\Services\CategoryEntryWithdrawalService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\TestCase;

class LeagueOfficializationWithdrawalInterleavingTest extends TestCase
{
    use CreatesOfficialLeagueFixture;
    use DatabaseTruncation;

    private string $directory;

    /** @var list<Process> */
    private array $processes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/league-withdrawal-interleaving-'.Str::uuid();
        File::makeDirectory($this->directory, 0700, true);
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
            File::deleteDirectory($this->directory);
            $this->truncateTablesForAllConnections();
        } finally {
            parent::tearDown();
        }
    }

    #[DataProvider('crossCategoryOrders')]
    public function test_root_officialization_does_not_gap_block_real_foreign_withdrawal_with_shared_identity(bool $officialFirst, bool $sharedPlayer): void
    {
        $a = $this->createReadySinglesLeague();
        $this->addIndexSelectivityFixture();
        $b = $this->createReadySinglesLeague();
        $admin = $this->createActiveAdmin();
        $withdrawalAdmin = $sharedPlayer ? $this->createActiveAdmin() : $admin;
        if ($sharedPlayer) {
            $b['entries']->first()->update(['player_id' => $a['players']->first()->id]);
        }
        // Withdrawal before scheduling isolates the new empty withdrawal index
        // from the legacy OR scans across fixture participants (G0.2c L4).
        foreach ($b['rounds'] as $round) {
            $round->delete();
        }
        $payload = $this->withdrawalPayload($b);
        DB::statement('ANALYZE TABLE game_matches, category_entries');
        $official = $this->worker('official', [
            'action' => 'officialize', 'category' => $a['category']->id, 'actor' => $admin->id,
            'pause' => $officialFirst ? 'guard' : '',
        ]);
        $withdrawal = $this->worker('withdrawal', [
            'action' => 'withdraw', 'actor' => $withdrawalAdmin->id, 'payload' => $payload, 'pause' => 'withdrawal_insert',
        ]);
        if ($officialFirst) {
            $official->start();
            $this->waitFor('official.guard');
            $withdrawal->start();
            $this->waitFor('withdrawal.withdrawal_insert');
            $this->release('withdrawal');
            // Must finish while A still holds all its negative evidence reads.
            $this->waitFor('withdrawal.done');
            $this->assertSame('ok', $this->outcome($withdrawal)['status']);
            $this->release('official');
        } else {
            $withdrawal->start();
            $this->waitFor('withdrawal.withdrawal_insert');
            $official->start();
            $this->waitFor('official.guard');
            $this->waitForQuery('official', $sharedPlayer ? 'from `players`' : 'from `users`');
            $this->release('withdrawal');
        }
        $this->assertSame('ok', $this->outcome($withdrawal)['status']);
        $this->assertSame('ok', $this->outcome($official)['status']);
        $this->assertSame($a['category']->id, CategoryOfficialResult::query()->sole()->category_id);
        $this->assertDatabaseCount('category_official_league_rows', 3);
        $this->assertDatabaseCount('category_official_result_match_snapshots', 3);
        $this->assertDatabaseCount('category_entry_withdrawals', 1);
        $this->assertDatabaseCount('category_entry_withdrawal_matches', 0);
        $this->assertSame('withdrawn', $b['entries']->first()->fresh()->status);
    }

    public static function crossCategoryOrders(): array
    {
        return [[true, false], [false, false], [true, true], [false, true]];
    }

    #[DataProvider('sameCategoryOrders')]
    public function test_real_same_category_services_remain_serialized(bool $officialFirst): void
    {
        $fixture = $this->createReadySinglesLeague();
        $actor = $this->createActiveAdmin();
        $payload = $this->withdrawalPayload($fixture);
        $official = $this->worker('official', [
            'action' => 'officialize', 'category' => $fixture['category']->id, 'actor' => $actor->id,
            'pause' => $officialFirst ? 'guard' : '',
        ]);
        $withdrawal = $this->worker('withdrawal', [
            'action' => 'withdraw', 'actor' => $actor->id, 'payload' => $payload,
            'pause' => $officialFirst ? '' : 'withdrawal_insert',
        ]);
        $first = $officialFirst ? $official : $withdrawal;
        $second = $officialFirst ? $withdrawal : $official;
        $firstLabel = $officialFirst ? 'official' : 'withdrawal';
        $secondLabel = $officialFirst ? 'withdrawal' : 'official';
        $first->start();
        $this->waitFor($firstLabel.'.'.($officialFirst ? 'guard' : 'withdrawal_insert'));
        $second->start();
        $this->waitForQuery($secondLabel, 'from `categories`');
        $this->release($firstLabel);
        $this->assertSame('ok', $this->outcome($first)['status']);
        $outcome = $this->outcome($second);
        $this->assertSame('exception', $outcome['status']);
        $this->assertSame($officialFirst ? OfficialResultMutationBlockedException::class : LeagueOfficializationNotReadyException::class, $outcome['class']);
        if (! $officialFirst) {
            $this->assertContains('withdrawals_require_v2', $outcome['reasons']);
        }
        $this->assertDatabaseCount('category_official_results', $officialFirst ? 1 : 0);
        $this->assertDatabaseCount('category_official_league_rows', $officialFirst ? 3 : 0);
        $this->assertDatabaseCount('category_official_result_match_snapshots', $officialFirst ? 3 : 0);
        $this->assertDatabaseCount('category_entry_withdrawals', $officialFirst ? 0 : 1);
        $this->assertDatabaseCount('category_entry_withdrawal_matches', 0);
    }

    public static function sameCategoryOrders(): array
    {
        return [[true], [false]];
    }

    public function test_ambient_rr_can_still_deadlock_but_officialization_invalidates_the_entire_caller_unit(): void
    {
        $a = $this->createReadySinglesLeague();
        $this->addIndexSelectivityFixture();
        $b = $this->createReadySinglesLeague();
        foreach ($b['rounds'] as $round) {
            $round->delete();
        }
        $actor = $this->createActiveAdmin();
        $payload = $this->withdrawalPayload($b);
        DB::statement('ANALYZE TABLE game_matches, category_entries');
        // Make B the heavier transaction so InnoDB chooses A as the victim.
        $markers = User::factory()->count(40)->create(['name' => 'Marcador intacto']);
        $priorUser = User::factory()->create(['name' => 'Trabajo externo intacto']);
        $official = $this->worker('official', [
            'action' => 'officialize', 'category' => $a['category']->id, 'actor' => $actor->id,
            'ambient' => true, 'pause' => 'guard', 'prior_user' => $priorUser->id,
        ]);
        $withdrawal = $this->worker('withdrawal', [
            'action' => 'withdraw', 'actor' => $actor->id, 'payload' => $payload,
            'weight_users' => $markers->modelKeys(), 'pause' => 'withdrawal_insert',
        ]);
        $official->start();
        $this->waitFor('official.guard');
        $withdrawal->start();
        $this->waitFor('withdrawal.withdrawal_insert');
        $this->release('official');
        $this->waitForQuery('official', 'from `users`');
        $this->release('withdrawal');
        $outcome = $this->outcome($official);
        $this->assertSame('exception', $outcome['status']);
        $this->assertSame(OfficialResultTransactionInvalidatedException::class, $outcome['class']);
        $this->assertContains(1213, $outcome['codes']);
        $this->assertSame(0, $outcome['transaction_level']);
        $this->assertFalse($outcome['pdo_transaction']);
        $this->assertSame('Trabajo externo intacto', $priorUser->fresh()->name);
        $this->assertSame('ok', $this->outcome($withdrawal)['status']);
        $this->assertDatabaseCount('category_official_results', 0);
        $this->assertDatabaseCount('category_official_league_rows', 0);
        $this->assertDatabaseCount('category_official_result_match_snapshots', 0);
        $this->assertDatabaseCount('category_entry_withdrawals', 1);
    }

    private function addIndexSelectivityFixture(): void
    {
        // Isolate the new empty-evidence ranges from the older small-table
        // scans in participant/match locks (G0.2c). No withdrawal rows exist.
        // A real intervening category also separates participant range bounds.
        $category = Category::factory()->create();
        $players = Player::factory()->count(40)->create();
        CategoryEntry::query()->insert($players->map(fn ($player): array => [
            'category_id' => $category->id, 'entry_type' => 'player', 'player_id' => $player->id,
            'team_id' => null, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ])->all());
        $entries = CategoryEntry::query()->where('category_id', $category->id)->orderBy('id')->get();
        $round = Round::factory()->create(['category_id' => $category->id, 'type' => 'league', 'phase' => 'league', 'stage' => 'matchday']);
        DB::table('game_matches')->insert(array_fill(0, 1000, [
            'round_id' => $round->id, 'home_entry_id' => $entries[0]->id, 'away_entry_id' => $entries[1]->id,
            'status' => 'scheduled', 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    private function withdrawalPayload(array $fixture): array
    {
        foreach ($fixture['entries'] as $entry) {
            CategoryRegistration::factory()->create([
                'category_id' => $fixture['category']->id, 'player_id' => $entry->player_id, 'status' => 'approved',
            ]);
        }
        $service = app(CategoryEntryWithdrawalService::class);
        $service->establishLegacyBoundary($fixture['category']->id, User::factory()->admin()->create());
        $preview = $service->preview($fixture['category']->id, $fixture['entries']->first()->id);
        $this->assertTrue($preview['eligible']);

        return [
            'categoryId' => $fixture['category']->id, 'entryId' => $fixture['entries']->first()->id,
            'reason' => 'Retirada concurrente verificada', 'expectedDigest' => $preview['digest'],
            'confirmAllNotPlayed' => true, 'confirmedNotPlayedIds' => array_column($preview['proposed_not_played'], 'id'),
            'attestPastOrUndatedNotPlayed' => true,
        ];
    }

    private function worker(string $label, array $input): Process
    {
        $input += ['directory' => $this->directory, 'label' => $label];
        $process = new Process([
            PHP_BINARY, base_path('tests/Support/LeagueOfficializationInterleavingWorker.php'), json_encode($input, JSON_THROW_ON_ERROR),
        ], base_path(), timeout: 25);
        $this->processes[] = $process;

        return $process;
    }

    private function waitFor(string $marker): void
    {
        $deadline = microtime(true) + 10;
        while (! is_file($this->directory.'/'.$marker)) {
            if (microtime(true) > $deadline) {
                $this->fail('Timeout de barrera '.$marker.'; '.implode(' | ', array_map(fn (Process $p): string => $p->getOutput().$p->getErrorOutput(), $this->processes)));
            }
            usleep(10_000);
        }
    }

    private function waitForQuery(string $label, string $fragment): void
    {
        $this->waitFor($label.'.connection');
        $id = (int) file_get_contents($this->directory.'/'.$label.'.connection');
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            foreach (DB::select('SHOW FULL PROCESSLIST') as $row) {
                if ((int) $row->Id === $id && str_contains(strtolower((string) $row->Info), $fragment)
                    && str_contains(strtolower((string) $row->Info), 'for update')) {
                    return;
                }
            }
            usleep(10_000);
        }
        $this->fail('No se observó espera real de '.$label.' en '.$fragment);
    }

    private function release(string $label): void
    {
        touch($this->directory.'/'.$label.'.release');
    }

    private function outcome(Process $process): array
    {
        $process->wait();
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

        return json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
    }
}
