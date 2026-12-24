<?php

namespace Tests\Feature;

use App\Enums\OfficialResultCompetitionPart;
use App\Exceptions\CategoryEntryIntegrityException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Models\CategoryEntry;
use App\Models\CategoryEntryWithdrawal;
use App\Models\CategoryEntryWithdrawalMatch;
use App\Models\GameMatch;
use App\Models\MatchResultReport;
use App\Models\Round;
use App\Models\User;
use App\Services\CategoryEntryWithdrawalService;
use App\Services\OfficialResultLockService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Concerns\CreatesCategoryParticipantFixtures;
use Tests\TestCase;

/** Real processes and a verified wait on MariaDB's category mutex, no timing-only race. */
class CategoryEntryWithdrawalConcurrencyTest extends TestCase
{
    use CreatesCategoryParticipantFixtures;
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

    #[DataProvider('concurrentChanges')]
    public function test_confirmation_waits_and_rechecks_committed_state(string $change): void
    {
        $category = $this->categoryOfType('singles');
        $player = $this->registeredPlayer($category);
        $entry = CategoryEntry::factory()->playerEntry()->create(['status' => 'approved', 'category_id' => $category->id, 'player_id' => $player->id]);
        $opponent = CategoryEntry::factory()->playerEntry()->create(['status' => 'approved', 'category_id' => $category->id, 'player_id' => $this->registeredPlayer($category)->id]);
        $admin = User::factory()->admin()->create(['active' => true]);
        $match = GameMatch::factory()->create([
            'round_id' => Round::factory()->create(['category_id' => $category->id, 'type' => 'league', 'phase' => 'league', 'stage' => 'matchday'])->id,
            'home_entry_id' => $entry->id, 'away_entry_id' => $opponent->id, 'scheduled_date' => now()->addDays(3)->startOfHour(),
        ]);
        $service = app(CategoryEntryWithdrawalService::class);
        $service->establishLegacyBoundary($category->id, $admin);
        $preview = $service->preview($category->id, $entry->id);
        $payload = [
            'categoryId' => $category->id, 'entryId' => $entry->id, 'actor' => $admin->id,
            'reason' => 'Abandono comunicado', 'expectedDigest' => $preview['digest'],
            'confirmAllNotPlayed' => true, 'confirmedNotPlayedIds' => [$match->id],
        ];
        DB::beginTransaction();
        app(OfficialResultLockService::class)->lockCategoryAndCurrentOfficialResults($category);
        $firstId = null;
        if ($change === 'retry' || $change === 'conflicting retry') {
            $firstPayload = array_merge($payload, ['actor' => $admin]);
            $firstId = $service->confirm(...$firstPayload)->id;
            if ($change === 'conflicting retry') {
                $payload['reason'] = 'Motivo incompatible';
            }
        } elseif ($change === 'validated result') {
            $match->update(['status' => 'validated', 'home_score' => 10, 'away_score' => 0, 'winner_entry_id' => $entry->id, 'submitted_by' => $player->user_id, 'validated_by' => $admin->id]);
        } elseif ($change === 'report') {
            $match->lockForUpdate()->findOrFail($match->id);
            MatchResultReport::create(['game_match_id' => $match->id, 'user_id' => $player->user_id, 'player_id' => $player->id, 'side' => 'home', 'status' => 'submitted', 'home_score' => 10, 'away_score' => 0]);
        } elseif ($change === 'official') {
            $this->officialResult($category, OfficialResultCompetitionPart::LEAGUE);
        } elseif ($change === 'ordinary cancellation') {
            // G0.5b-FIX H02: a cancellation committed while the confirmation waits.
            $match->update(['status' => 'cancelled']);
        }
        $process = new Process([PHP_BINARY, base_path('tests/Support/CategoryEntryWithdrawalRaceWorker.php'), json_encode($payload, JSON_THROW_ON_ERROR), 'ambient'], base_path(), timeout: 30);
        try {
            $process->start();
            $this->waitUntilBlocked($process);
            DB::commit();
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $outcome = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
            if ($change === 'retry') {
                $this->assertSame(['status' => 'ok', 'id' => $firstId], $outcome);
            } else {
                $this->assertSame('exception', $outcome['status']);
                $this->assertSame($change === 'official' ? OfficialResultMutationBlockedException::class : CategoryEntryIntegrityException::class, $outcome['class']);
            }
            $hasWithdrawal = in_array($change, ['retry', 'conflicting retry'], true);
            $this->assertSame($hasWithdrawal ? 1 : 0, CategoryEntryWithdrawal::query()->count());
            $this->assertSame($hasWithdrawal ? 1 : 0, CategoryEntryWithdrawalMatch::query()->count());
            $this->assertSame($hasWithdrawal ? 'withdrawn' : 'approved', $entry->fresh()->status);
            if ($change === 'validated result') {
                $this->assertSame([10, 0, $entry->id], [$match->fresh()->home_score, $match->fresh()->away_score, $match->fresh()->winner_entry_id]);
            }
            if ($change === 'report') {
                $this->assertSame(1, MatchResultReport::query()->count());
            }
            if ($change === 'ordinary cancellation') {
                $this->assertSame('cancelled', $match->fresh()->status->value);
                $fresh = $service->preview($category->id, $entry->id);
                $this->assertFalse($fresh['eligible']);
                $this->assertSame([[$match->id, 'ordinary_cancellation']], array_map(fn (array $row): array => [$row['id'], $row['reason']], $fresh['blocked']));
            }
        } finally {
            if ($process->isRunning()) {
                $process->stop(1);
            }
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
    }

    public static function concurrentChanges(): array
    {
        return [['retry'], ['conflicting retry'], ['validated result'], ['report'], ['official'], ['ordinary cancellation']];
    }

    private function waitUntilBlocked(Process $process): void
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
        $this->fail('El proceso no llegó a esperar el mutex de categoría: '.$process->getOutput().$process->getErrorOutput());
    }
}
