<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Models\Category;
use App\Services\CompetitionHistory\CompetitionDestructionScope as Scope;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitiveHistoryEvidence;
use App\Services\CompetitionHistory\CompetitiveHistoryEvidenceReader;
use App\Services\CompetitionHistory\CompetitiveHistoryOutcome as Outcome;
use App\Services\CompetitionHistory\CompetitiveHistoryProtection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;

class CompetitiveHistoryEvaluationLifetimeTest extends TestCase
{
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    public function test_only_the_exact_registered_evidence_and_scope_can_be_evaluated(): void
    {
        $category = Category::factory()->create();
        $other = Category::factory()->create();
        $scope = Scope::category($category->id);
        app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($scope, $other): void {
            $reader = app(CompetitiveHistoryEvidenceReader::class);
            $this->reject(fn () => $reader->readLockedScope($tx, $scope));
            $evidence = $reader->read($tx, $scope);
            $protection = app(CompetitiveHistoryProtection::class);
            $this->assertSame(Outcome::ALLOW_CORE, $protection->evaluate($tx, $evidence, $scope)->outcome);
            $this->assertCount(3, Outcome::cases());
            $fabricated = new CompetitiveHistoryEvidence($scope, $evidence->coordinates, $evidence->affected,
                $evidence->protected, $evidence->unresolved, $evidence->preparatory, $evidence->entityScopes);
            foreach ([$fabricated, clone $evidence, unserialize(serialize($evidence))] as $copy) {
                $this->reject(fn () => $protection->evaluate($tx, $copy, $scope));
            }
            $this->reject(fn () => $protection->evaluate($tx, $evidence, Scope::category($scope->id)));
            $this->reject(fn () => $protection->evaluate($tx, $evidence, Scope::category($other->id)));
            $this->reject(fn () => $reader->read($tx, $scope));
            $this->assertSame(Outcome::ALLOW_CORE, $protection->evaluate($tx, $evidence, $scope)->outcome);
        });
    }

    #[DataProvider('endings')]
    public function test_evidence_expires_at_commit_or_rollback(bool $rollback): void
    {
        $scope = Scope::category(Category::factory()->create()->id);
        $context = $evidence = null;
        try {
            app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($scope, $rollback, &$context, &$evidence): void {
                $context = $tx;
                $evidence = app(CompetitiveHistoryEvidenceReader::class)->read($tx, $scope);
                $this->assertSame(Outcome::ALLOW_CORE, app(CompetitiveHistoryProtection::class)->evaluate($tx, $evidence, $scope)->outcome);
                if ($rollback) {
                    throw new RuntimeException('abort');
                }
            });
            $this->assertFalse($rollback);
        } catch (RuntimeException $exception) {
            $this->assertTrue($rollback);
            $this->assertSame('abort', $exception->getMessage());
        }
        $this->reject(fn () => app(CompetitiveHistoryProtection::class)->evaluate($context, $evidence, $scope));
    }

    public static function endings(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('endings')]
    public function test_completion_callbacks_cannot_revive_the_old_lease_on_the_same_pdo(bool $rollback): void
    {
        $scope = Scope::category(Category::factory()->create()->id);
        $called = 0;
        try {
            app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($scope, $rollback, &$called): void {
                $evidence = app(CompetitiveHistoryEvidenceReader::class)->read($tx, $scope);
                $pdo = $tx->connection->getPdo();
                $callback = function () use ($tx, $scope, $evidence, $pdo, &$called): void {
                    $this->assertFalse($pdo->inTransaction());
                    DB::transaction(function () use ($tx, $scope, $evidence, $pdo, &$called): void {
                        $this->assertSame($pdo, DB::connection()->getPdo());
                        $this->assertSame(1, DB::transactionLevel());
                        $this->reject(fn () => app(CompetitiveHistoryProtection::class)->evaluate($tx, $evidence, $scope));
                        $called++;
                    });
                };
                $rollback ? DB::afterRollBack($callback) : DB::afterCommit($callback);
                if ($rollback) {
                    throw new RuntimeException('abort');
                }
            });
            $this->assertFalse($rollback);
        } catch (RuntimeException $exception) {
            $this->assertTrue($rollback);
            $this->assertSame('abort', $exception->getMessage());
        }
        $this->assertSame(1, $called);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_replacing_the_laravel_transaction_record_does_not_reuse_the_evidence_lease(): void
    {
        $scope = Scope::category(Category::factory()->create()->id);
        try {
            app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($scope): void {
                $evidence = app(CompetitiveHistoryEvidenceReader::class)->read($tx, $scope);
                $pdo = $tx->connection->getPdo();
                // Deliberately violate the no-manual-boundary contract on a
                // read-only unit: level/PDO/connection ID alone are insufficient.
                DB::commit();
                DB::beginTransaction();
                $this->assertSame($pdo, DB::connection()->getPdo());
                $this->assertSame(1, DB::transactionLevel());
                $this->reject(fn () => app(CompetitiveHistoryProtection::class)->evaluate($tx, $evidence, $scope));
            });
            $this->fail('The replaced transaction must also fail the final root assertion.');
        } catch (CompetitionTransactionFailureException $exception) {
            // M-C1 rejects COMMIT itself before PDO or callback publication.
            $this->assertSame('rolled_back', $exception->outcome);
        }
        $this->assertSame(0, DB::transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
    }

    #[DataProvider('connections')]
    public function test_previous_unit_evidence_is_rejected_on_same_or_another_physical_connection(bool $reconnect): void
    {
        $scope = Scope::category(Category::factory()->create()->id);
        $oldPdo = DB::connection()->getPdo();
        $oldContext = null;
        $old = app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($scope, &$oldContext) {
            $oldContext = $tx;

            return app(CompetitiveHistoryEvidenceReader::class)->read($tx, $scope);
        });
        if ($reconnect) {
            DB::purge();
        }
        app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($scope, $old, $oldContext, $oldPdo, $reconnect): void {
            $this->assertSame(! $reconnect, $oldPdo === $tx->connection->getPdo());
            $current = app(CompetitiveHistoryEvidenceReader::class)->read($tx, $scope);
            $protection = app(CompetitiveHistoryProtection::class);
            $this->reject(fn () => $protection->evaluate($tx, $old, $scope));
            $this->reject(fn () => $protection->evaluate($oldContext, $current, $scope));
            $this->assertSame(Outcome::ALLOW_CORE, $protection->evaluate($tx, $current, $scope)->outcome);
        });
    }

    public static function connections(): array
    {
        return [[false], [true]];
    }

    public function test_a_failed_read_does_not_publish_fabricated_evidence(): void
    {
        $scope = Scope::category(999999999);
        app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($scope): void {
            try {
                app(CompetitiveHistoryEvidenceReader::class)->read($tx, $scope);
                $this->fail('Missing requested category must fail.');
            } catch (ModelNotFoundException $exception) {
                $this->assertSame(Category::class, $exception->getModel());
            }
            $this->reject(fn () => app(CompetitiveHistoryProtection::class)->evaluate($tx,
                new CompetitiveHistoryEvidence($scope, [], [], [], [], []), $scope));
        });
    }

    private function reject(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Evidence outside its registered locked context must be rejected.');
        } catch (LogicException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
    }
}
