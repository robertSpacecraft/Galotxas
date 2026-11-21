<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionDestructionScope;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitiveHistoryEvidenceReader;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;

class CompetitionIntegrationPrerequisitesTest extends TestCase
{
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    public function test_caught_root_sql_failure_cannot_commit_or_delete_after_invalidation(): void
    {
        $user = User::factory()->create(['name' => 'Before']);
        try {
            app(CompetitionDestructiveTransaction::class)->run(function () use ($user): void {
                DB::table('users')->where('id', $user->id)->update(['name' => 'Partial']);
                try {
                    DB::statement('UPDATE users SET e6_missing_column=1');
                } catch (QueryException) {
                    // The future caller cannot turn a caught SQL failure into success.
                }
                try {
                    DB::table('users')->where('id', $user->id)->delete();
                    $this->fail('Invalidated root allowed a delete');
                } catch (LogicException) {
                    $this->addToAssertionCount(1);
                }
            });
            $this->fail('Invalidated root committed');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame(1054, $exception->databaseError);
            $this->assertSame('rolled_back', $exception->outcome);
        }
        $this->assertSame('Before', $user->fresh()->name);
    }

    public function test_1213_injected_before_begin_does_not_claim_confirmed_rollback(): void
    {
        $pdo = DB::connection()->getPdo();
        // SIGNAL is an explicit injection, not an InnoDB deadlock or started root.
        DB::connection()->beforeStartingTransaction(fn () => $pdo->exec("SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO=1213, MESSAGE_TEXT='injected before BEGIN'"));
        try {
            app(CompetitionDestructiveTransaction::class)->run(fn () => $this->fail('Operation entered before BEGIN'));
            $this->fail('Expected pre-BEGIN failure');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame(1213, $exception->databaseError);
            $this->assertSame('rollback_unconfirmed', $exception->outcome);
        }
        $this->assertFalse($pdo->inTransaction());
    }

    public function test_mysql_driver_is_rejected_even_when_configured_for_the_same_mariadb_server(): void
    {
        config(['database.connections.mysql' => [...config('database.connections.mariadb'), 'driver' => 'mysql']]);
        DB::setDefaultConnection('mysql');
        try {
            app(CompetitionDestructiveTransaction::class)->run(fn () => $this->fail('mysql driver admitted'));
            $this->fail('Expected driver gate');
        } catch (LogicException $exception) {
            $this->assertSame('Se requiere MariaDB.', $exception->getMessage());
        } finally {
            DB::purge('mysql');
            DB::setDefaultConnection('mariadb');
        }
    }

    public function test_official_category_is_revalidated_after_locking_the_selected_primary_keys(): void
    {
        $own = Category::factory()->create();
        $foreign = Category::factory()->create();
        $official = CategoryOfficialResult::factory()->create(['category_id' => $own->id]);
        $changed = false;
        try {
            app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($own, $foreign, $official, &$changed): void {
                // Controlled interleaving injection, not an operational reparent writer.
                // Execute real SQL after ID enumeration, immediately before the locking scan.
                $tx->connection->beforeExecuting(function ($sql, $bindings, $connection) use ($foreign, $official, &$changed): void {
                    if (! $changed && str_contains($sql, 'category_official_results') && str_contains($sql, 'for update')) {
                        $changed = true;
                        $connection->table('category_official_results')->where('id', $official->id)->update(['category_id' => $foreign->id]);
                    }
                });
                app(CompetitiveHistoryEvidenceReader::class)->read($tx, CompetitionDestructionScope::category($own->id));
            });
            $this->fail('Reparented official accepted');
        } catch (CompetitionScopeIntegrityException) {
            $this->assertTrue($changed);
        }
        $this->assertSame($own->id, $official->fresh()->category_id);
    }
}
