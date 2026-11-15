<?php

namespace Tests\Unit;

use App\Support\Migrations\GameMatchResultRevisionMigration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class GameMatchResultRevisionConnectionGateTest extends TestCase
{
    #[DataProvider('allowedConnections')]
    public function test_only_explicit_local_and_isolated_test_targets_are_allowed(string $environment, array $target): void
    {
        GameMatchResultRevisionMigration::assertAllowedConnection($environment, self::connection($target));
        $this->addToAssertionCount(1);
    }

    public static function allowedConnections(): array
    {
        return [
            ['local', ['db', 3306, 'galotxas', 'galotxas']],
            ['local', ['127.0.0.1', 3307, 'galotxas', 'galotxas']],
            ['local', ['localhost', 3307, 'galotxas', 'galotxas']],
            ['testing', ['test-db', 3306, 'galotxas_testing', 'galotxas_test']],
            ['e2e', ['db', 3306, 'galotxas_e2e', 'galotxas_e2e']],
        ];
    }

    #[DataProvider('unsafeConnections')]
    public function test_remote_unknown_or_unsafe_destinations_fail_before_connecting(string $environment, array $overrides): void
    {
        $config = array_replace(self::connection(['db', 3306, 'galotxas_e2e', 'galotxas_e2e']), $overrides);
        $this->expectException(RuntimeException::class);
        GameMatchResultRevisionMigration::assertAllowedConnection($environment, $config);
    }

    public static function unsafeConnections(): array
    {
        return [
            'staging even with safe credentials' => ['staging', []],
            'production even with safe credentials' => ['production', []],
            'unknown environment' => ['unknown', []],
            'empty environment' => ['', []],
            'e2e development database' => ['e2e', ['database' => 'galotxas']],
            'e2e PHPUnit database' => ['e2e', ['database' => 'galotxas_testing']],
            'e2e remote host' => ['e2e', ['host' => 'unapproved.invalid']],
            'e2e wrong port' => ['e2e', ['port' => 3307]],
            'e2e root user' => ['e2e', ['username' => 'root']],
            'e2e URL override' => ['e2e', ['url' => 'mariadb://unapproved.invalid/galotxas_e2e']],
            'e2e socket override' => ['e2e', ['unix_socket' => '/run/mysqld/mysqld.sock']],
            'e2e reader topology' => ['e2e', ['read' => ['host' => 'unapproved.invalid']]],
            'e2e writer topology' => ['e2e', ['write' => ['host' => 'unapproved.invalid']]],
            'e2e alternate driver' => ['e2e', ['driver' => 'mysql']],
            'e2e prefix' => ['e2e', ['prefix' => 'other_']],
            'testing cannot use e2e' => ['testing', []],
            'local cannot use e2e' => ['local', []],
        ];
    }

    private static function connection(array $target): array
    {
        return array_combine(['host', 'port', 'database', 'username'], $target)
            + ['driver' => 'mariadb', 'prefix' => '', 'url' => null, 'unix_socket' => ''];
    }
}
