<?php

namespace App\Services\Transactions;

use Illuminate\Database\Connection;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/** Physical preparation shared with the existing participant transaction boundary. */
final class ReadCommittedSession
{
    public static function capture(Connection $connection, bool $exclusiveRoot, string $rootMessage): PDO
    {
        $ambient = $connection->transactionLevel() > 0;
        if ($exclusiveRoot && $ambient) {
            throw new InvalidArgumentException($rootMessage);
        }
        $pdo = $connection->getPdo();
        if ($pdo->inTransaction() !== $ambient) {
            throw new InvalidArgumentException('El contexto transaccional no es compatible.');
        }

        return $pdo;
    }

    public static function prepare(Connection $connection, bool $exclusiveRoot, string $rootMessage): PDO
    {
        $pdo = self::capture($connection, $exclusiveRoot, $rootMessage);
        if ($connection->transactionLevel() === 0) {
            // The acknowledgement on THIS PDO is authoritative. @@tx_isolation
            // reports the session default, not this next-transaction setting.
            if ($pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') !== 0) {
                throw new RuntimeException('No se pudo confirmar la preparación del aislamiento.');
            }
        }

        return $pdo;
    }

    public static function assertPhysical(Connection $connection, PDO $pdo): void
    {
        if ($connection->getRawPdo() !== $pdo || ! $pdo->inTransaction()) {
            throw new RuntimeException('La conexión física cambió al iniciar la transacción; operación abortada.');
        }
    }
}
