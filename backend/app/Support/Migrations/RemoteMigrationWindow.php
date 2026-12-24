<?php

namespace App\Support\Migrations;

use Closure;
use RuntimeException;
use Throwable;

/**
 * In-process admission of one exact remote target for the guarded migrations.
 *
 * It has no configuration, environment variable or persisted state: it exists
 * only while run() is executing and is always closed on the way out.
 */
final class RemoteMigrationWindow
{
    /** @var array{environment: string, target: array{string, string, string, string}}|null */
    private static ?array $open = null;

    private static ?Closure $evidence = null;

    private function __construct() {}

    /**
     * @param  Closure(string): void  $evidence  receives each journal line after its fsync
     */
    public static function run(string $environment, array $config, Closure $evidence, Closure $operation): mixed
    {
        if (self::$open !== null) {
            throw new RuntimeException('Ya hay una ventana de migración remota abierta.');
        }
        $target = [$config['host'] ?? null, (string) ($config['port'] ?? ''), $config['database'] ?? null, $config['username'] ?? null];
        if (! in_array($environment, ['staging', 'production'], true)
            || array_filter($target, fn ($value): bool => ! is_string($value) || $value === '') !== []) {
            throw new RuntimeException('La ventana de migración remota exige staging o production y un destino completo.');
        }

        self::$open = ['environment' => $environment, 'target' => $target];
        self::$evidence = $evidence;
        try {
            return $operation();
        } finally {
            self::$open = null;
            self::$evidence = null;
        }
    }

    /** Targets admitted right now for this environment, or null when closed. */
    public static function targets(string $environment): ?array
    {
        return self::$open !== null && self::$open['environment'] === $environment ? [self::$open['target']] : null;
    }

    /** The durable journal is authoritative: a lost terminal never alters the DDL. */
    public static function evidence(string $line): void
    {
        try {
            if (self::$evidence !== null) {
                (self::$evidence)($line);
            }
        } catch (Throwable) {
        }
    }
}
