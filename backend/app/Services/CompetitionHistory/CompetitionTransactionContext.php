<?php

namespace App\Services\CompetitionHistory;

use App\Services\Transactions\ReadCommittedSession;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;
use LogicException;
use PDO;

/** Pinned unit context; the default facade/model connection is scoped to this same PDO. */
final class CompetitionTransactionContext
{
    private bool $active = true;

    private ?CompetitionDestructionScope $scope = null;

    private ?CompetitiveHistoryEvidence $evidence = null;

    private ?CompetitiveHistoryEvidenceReader $reader = null;

    private bool $reading = false;

    private ?DatabaseTransactionsManager $transactions;

    private ?DatabaseTransactionRecord $transaction;

    public function __construct(
        public readonly Connection $connection,
        private readonly Connection $owner,
        private readonly PDO $pdo,
        public readonly int $connectionId,
        private readonly CompetitionDestructiveTransaction $root,
    ) {
        $this->transactions = app('db.transactions');
        $this->transaction = $this->transactions->getPendingTransactions()->first(
            fn ($record) => $record->connection === $connection->getName() && $record->level === 1
        );
    }

    public function assertActive(): void
    {
        $this->root->assertOwns($this);
        if (! $this->active || $this->connection->transactionLevel() !== 1
            || $this->transactions !== app('db.transactions') || $this->transaction === null
            || ! $this->transactions->getPendingTransactions()->containsStrict($this->transaction)) {
            throw new LogicException('Se requiere la unidad raíz de competición activa.');
        }
        if ($this->connection instanceof CompetitionConnection) {
            $this->connection->assertUsable();
        }
        ReadCommittedSession::assertPhysical($this->owner, $this->pdo);
        ReadCommittedSession::assertPhysical($this->connection, $this->pdo);
        if ((int) $this->pdo->query('SELECT CONNECTION_ID()')->fetchColumn() !== $this->connectionId) {
            throw new LogicException('La identidad de conexión no es compatible.');
        }
    }

    public function readEvidence(CompetitionDestructionScope $scope, CompetitiveHistoryEvidenceReader $reader): CompetitiveHistoryEvidence
    {
        $this->assertActive();
        if ($this->scope !== null) {
            throw new LogicException('Una unidad requiere un único ámbito de locks.');
        }
        $this->scope = $scope;
        $this->reader = $reader;
        $this->reading = true;
        try {
            $evidence = $reader->readLockedScope($this, $scope);
        } finally {
            $this->reading = false;
        }
        $this->assertActive();
        $this->evidence = $evidence;

        return $evidence;
    }

    /** Only the final reader invoked by this context may enter the locking scan. */
    public function assertReadingScope(CompetitionDestructionScope $scope, CompetitiveHistoryEvidenceReader $reader): void
    {
        $this->assertActive();
        if (! $this->reading || $this->scope !== $scope || $this->reader !== $reader) {
            throw new LogicException('La lectura no pertenece al ámbito activo.');
        }
    }

    public function assertEvidence(CompetitiveHistoryEvidence $evidence, CompetitionDestructionScope $scope): void
    {
        $this->assertActive();
        if ($this->reading || $this->evidence !== $evidence || $this->scope !== $scope || $evidence->scope !== $scope) {
            throw new LogicException('La evidencia no pertenece a este ámbito bloqueado.');
        }
    }

    public function close(): void
    {
        $this->active = false;
        $this->evidence = null;
        $this->reader = null;
        $this->transaction = null;
        $this->transactions = null;
    }
}
