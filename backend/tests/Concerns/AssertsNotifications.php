<?php

namespace Tests\Concerns;

use App\Enums\NotificationType;
use App\Models\CategoryEntry;
use App\Models\User;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Support\Facades\DB;
use PDO;
use Symfony\Component\Process\Process;
use Tests\Support\MonotonicDeadline;

/** Requires real commits (DatabaseTruncation). */
trait AssertsNotifications
{
    /** @param  array<string, iterable<int>>  $expected  user ids by type */
    private function assertDelivered(array $expected): void
    {
        $sort = fn ($ids) => collect($ids)->map(fn ($id) => (int) $id)->sort()->values()->all();
        $actual = DB::table('notifications')->get()->groupBy('type')->map(fn ($rows) => $sort($rows->pluck('notifiable_id')))->sortKeys()->all();
        $this->assertSame(collect($expected)->map($sort)->sortKeys()->all(), $actual);
    }

    /** @param  iterable<CategoryEntry>  $entries  @return list<int> */
    private function accountsOf(iterable $entries): array
    {
        return CategoryEntry::query()->with(['player', 'team.players'])->whereKey(collect($entries)->pluck('id')->all())->get()
            ->flatMap(fn (CategoryEntry $entry) => $entry->team?->players ?? [$entry->player])->pluck('user_id')->sort()->values()->all();
    }

    private function deliver(string $event, int $userId, array $data = ['match_id' => 1], NotificationType $type = NotificationType::MATCH_RESULT_RECORDED): void
    {
        app(NotificationDispatcher::class)->afterCommit($type, $event, $data, fn () => [$userId]);
    }

    /** Another session holds these accounts until the returned connection rolls back. */
    private function blockAccounts(array $userIds): PDO
    {
        $blocker = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'root', 'root_test');
        $blocker->beginTransaction();
        // One by one through the primary key: a scan would also lock the accounts left available.
        foreach ($userIds as $userId) {
            $blocker->query('SELECT id FROM users WHERE id = '.(int) $userId.' FOR UPDATE')->fetchAll();
        }

        return $blocker;
    }

    /**
     * Workers block on one row, as real operations would, until $change commits.
     *
     * @return list<Process>
     */
    private function raceFor(string $table, int|string $id, array $payload, int $count, callable $change): array
    {
        DB::beginTransaction();
        DB::table($table)->where('id', $id)->lockForUpdate()->sole();
        $monitor = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'root', 'root_test');
        $workers = [];
        for ($i = 0; $i < $count; $i++) {
            $worker = new Process([PHP_BINARY, base_path('tests/Support/NotificationRaceWorker.php'), json_encode($payload, JSON_THROW_ON_ERROR)], base_path());
            $worker->setTimeout(20);
            $worker->start();
            $workers[] = $worker;
        }
        $deadline = MonotonicDeadline::start(10);
        do {
            usleep(150000);
            $connections = array_filter(array_map(fn (Process $worker): int => (int) $worker->getOutput(), $workers));
            $waiting = count($connections) < $count ? 0 : (int) $monitor->query('SELECT COUNT(DISTINCT t.trx_mysql_thread_id) FROM information_schema.INNODB_LOCK_WAITS w
                JOIN information_schema.INNODB_TRX t ON t.trx_id = w.requesting_trx_id WHERE t.trx_mysql_thread_id IN ('.implode(',', $connections).')')->fetchColumn();
        } while ($waiting < $count && $deadline->isBefore());
        $this->assertSame($count, $waiting, 'Los workers debían esperar por la fila.');
        $change();
        DB::commit();
        foreach ($workers as $worker) {
            $worker->wait();
            $this->assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());
            $this->assertStringContainsString('done', $worker->getOutput());
        }

        return $workers;
    }
}
