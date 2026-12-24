<?php

namespace Tests\Unit;

use App\Support\Migrations\GameMatchResultRevisionMigration;
use App\Support\Migrations\LeagueProvenanceMigration;
use App\Support\Migrations\RemoteMigrationWindow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class RemoteMigrationWindowTest extends TestCase
{
    private const TARGET = ['driver' => 'mariadb', 'prefix' => '', 'url' => null, 'unix_socket' => '',
        'host' => 'mariadb.internal', 'port' => '3306', 'database' => 'railway', 'username' => 'app'];

    private function admitted(string $environment, array $config): bool
    {
        $results = [];
        foreach ([LeagueProvenanceMigration::class, GameMatchResultRevisionMigration::class] as $gate) {
            try {
                $gate::assertAllowedConnection($environment, $config);
                $results[] = true;
            } catch (RuntimeException) {
                $results[] = false;
            }
        }
        $this->assertSame($results[0], $results[1]);

        return $results[0];
    }

    private function during(string $environment, callable $operation): mixed
    {
        return RemoteMigrationWindow::run($environment, self::TARGET, static fn () => null, $operation(...));
    }

    public function test_exact_target_is_admitted_only_while_the_window_is_open(): void
    {
        foreach (['staging', 'production'] as $environment) {
            $this->assertFalse($this->admitted($environment, self::TARGET));
            $this->assertTrue($this->during($environment, fn (): bool => $this->admitted($environment, self::TARGET)));
            $this->assertFalse($this->admitted($environment, self::TARGET));
        }
    }

    #[DataProvider('otherTargets')]
    public function test_open_window_rejects_any_other_target_or_topology(array $change): void
    {
        $this->assertFalse($this->during('staging', fn (): bool => $this->admitted('staging', array_replace(self::TARGET, $change))));
    }

    public static function otherTargets(): array
    {
        return array_map(fn (array $change): array => [$change], [
            'host' => ['host' => 'other.internal'], 'port' => ['port' => '3307'], 'database' => ['database' => 'other'],
            'user' => ['username' => 'root'], 'driver' => ['driver' => 'mysql'], 'prefix' => ['prefix' => 'x_'],
            'url' => ['url' => 'mariadb://other.internal/railway'], 'socket' => ['unix_socket' => '/run/x.sock'],
            'reader' => ['read' => ['host' => 'other.internal']], 'writer' => ['write' => ['host' => 'other.internal']],
        ]);
    }

    public function test_window_does_not_extend_to_another_environment(): void
    {
        $this->during('staging', function (): void {
            $this->assertFalse($this->admitted('production', self::TARGET));
            $this->assertFalse($this->admitted('local', self::TARGET));
            $this->assertFalse($this->admitted('unknown', self::TARGET));
        });
        $this->expectException(RuntimeException::class);
        $this->during('unknown', fn () => null);
    }

    public function test_window_closes_after_a_failure_and_cannot_be_nested(): void
    {
        try {
            $this->during('production', fn () => $this->during('production', fn () => null));
            $this->fail('Anidada');
        } catch (RuntimeException $failure) {
            $this->assertStringContainsString('Ya hay una ventana', $failure->getMessage());
        }
        $this->assertFalse($this->admitted('production', self::TARGET));
    }

    public function test_incomplete_target_never_opens_the_window(): void
    {
        $this->expectException(RuntimeException::class);
        RemoteMigrationWindow::run('staging', ['host' => ''] + self::TARGET, static fn () => null, fn () => $this->fail('Abierta'));
    }

    public function test_evidence_exists_only_in_the_window_and_its_failure_is_contained(): void
    {
        $lines = [];
        RemoteMigrationWindow::evidence('before');
        RemoteMigrationWindow::run('staging', self::TARGET, function (string $line) use (&$lines): void {
            $lines[] = $line;
            throw new RuntimeException('Terminal perdida');
        }, static fn () => RemoteMigrationWindow::evidence('during'));
        RemoteMigrationWindow::evidence('after');
        $this->assertSame(['during'], $lines);
    }
}
