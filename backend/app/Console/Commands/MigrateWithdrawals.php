<?php

namespace App\Console\Commands;

use App\Support\Migrations\ExecutionJournal;
use App\Support\Migrations\RemoteMigrationWindow;
use App\Support\Migrations\WithdrawalMigrationInspector;
use Illuminate\Console\Command;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Throwable;

/** Manual, supervised execution of the ten withdrawal migrations. Runbook: docs/27. */
class MigrateWithdrawals extends Command
{
    private const EXECUTION = 'withdrawals:migrate';

    protected $signature = 'withdrawals:migrate
        {--check : Sólo comprueba; no escribe ni abre la admisión para ejecutar}
        {--resume : Continúa un tramo inicial ya diagnosticado}
        {--backup-sha256= : SHA-256 declarado del dump tomado tras congelar las escrituras; aquí no se verifica}
        {--history-sha256= : Referencia histórica registrada antes de la primera migración}';

    protected $description = 'Aplica de forma supervisada las diez migraciones de retiradas en staging o producción';

    public function handle(WithdrawalMigrationInspector $inspector): int
    {
        if (! $this->laravel->environment(['staging', 'production'])) {
            $this->error('Este procedimiento sólo existe para staging y producción.');

            return self::FAILURE;
        }

        $resume = (bool) $this->option('resume');
        $this->components->twoColumnDetail('Destino');
        foreach ($inspector->target() as $name => $value) {
            $this->components->twoColumnDetail($name, $value);
        }

        $reference = $this->option('history-sha256');
        if ($reference !== null && preg_match('/^[0-9a-f]{64}$/D', $reference) !== 1) {
            $this->error('--history-sha256 no es una huella válida.');

            return self::FAILURE;
        }

        if ($inspector->pending() === []) {
            return $this->report('Postflight', $inspector->postflight(null, $reference));
        }

        $journals = $this->journalDirectories();
        $this->previousExecutions($journals['execution']);
        if ($this->report('Preflight', $inspector->preflight($resume, $journals, $reference)) !== self::SUCCESS) {
            $this->error('Bloqueado. No se ha ejecutado ningún DDL.');

            return self::FAILURE;
        }
        $pending = $inspector->pending();
        $this->line('Pendientes, en orden: '.implode(', ', $pending));
        $this->line('Referencia histórica (guárdala fuera del contenedor): '.$inspector->history());
        if ($this->option('check')) {
            return self::SUCCESS;
        }

        $backup = (string) $this->option('backup-sha256');
        if (preg_match('/^[0-9a-f]{64}$/D', $backup) !== 1) {
            $this->error('Indica con --backup-sha256 la copia tomada tras congelar las escrituras.');

            return self::FAILURE;
        }
        if (! $this->input->isInteractive() || ! $this->hasTerminal()) {
            $this->error('La ejecución exige una terminal interactiva y la confirmación de una persona.');

            return self::FAILURE;
        }
        $config = DB::connection()->getConfig();
        $phrase = sprintf('%s %s %s@%s', $resume ? 'REANUDAR' : 'MIGRAR', $this->laravel->environment(), $config['database'], $config['host']);
        if ($this->ask("Escribe exactamente: {$phrase}") !== $phrase) {
            $this->error('Confirmación distinta. No se ha ejecutado ningún DDL.');

            return self::FAILURE;
        }

        foreach ($journals as $path) {
            if (! is_dir($path) && ! mkdir($path, 0700, true) && ! is_dir($path)) {
                throw new RuntimeException('No se puede preparar el directorio de journal.');
            }
        }

        return $this->apply($inspector, $journals, $pending, $config, $backup, $reference, $resume);
    }

    /** @param list<string> $pending */
    private function apply(WithdrawalMigrationInspector $inspector, array $journals, array $pending, array $config, string $backup, ?string $reference, bool $resume): int
    {
        // A closed terminal must not stop PHP between two statements. Signals
        // are not handled here: see the documented limits in docs/27.
        ignore_user_abort(true);
        $environment = $this->laravel->environment();
        $lock = 'withdrawals-migrate:'.substr(hash('sha256', $config['database']), 0, 40);
        if ((int) DB::scalar('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
            $this->error('Otro proceso ejecuta este procedimiento.');

            return self::FAILURE;
        }

        $started = false;
        try {
            // The two migrations without their own journal run on this session.
            DB::statement('SET SESSION lock_wait_timeout = 5');
            // The answer may have taken minutes: nothing is taken for granted.
            if ($this->report('Preflight repetido tras la confirmación', $inspector->preflight($resume, $journals, $reference), true) !== self::SUCCESS
                || $inspector->pending() !== $pending) {
                $this->error('El estado ha cambiado. No se ha ejecutado ningún DDL.');

                return self::FAILURE;
            }
            $before = $inspector->fingerprint();
            // Never replaced on a resumption: the preflight has just compared it.
            $history = $reference ??= $inspector->history();
            config([
                'league_provenance_migration.journal_directory' => $journals['provenance'],
                'result_revision_migration.journal_directory' => $journals['revisions'],
            ]);

            RemoteMigrationWindow::run($environment, $config, function (string $line): void {
                // The migrator leaves its own line open.
                $this->output->write("\nJOURNAL ".$line);
            }, function () use ($journals, $pending, $environment, $config, $backup, $history, $resume, &$started): void {
                $journal = new ExecutionJournal($journals['execution']);
                $journal->prepare([
                    'migration' => self::EXECUTION, 'execution_token' => bin2hex(random_bytes(16)),
                    'target' => ['environment' => $environment, 'database' => $config['database']],
                    'commit' => (string) getenv('RAILWAY_GIT_COMMIT_SHA'), 'backup_sha256_declared' => $backup, 'history_sha256' => $history, 'resume' => $resume, 'pending' => $pending,
                ]);
                $running = null;
                Event::listen(MigrationStarted::class, function (MigrationStarted $event) use ($journal, $pending, &$running, &$started): void {
                    $running = $running === null ? 0 : $running + 1;
                    $journal->record('migration_started', ['migration' => $pending[$running]]);
                    $started = true;
                });
                Event::listen(MigrationEnded::class, function (MigrationEnded $event) use ($journal, $pending, &$running): void {
                    $journal->record('migration_returned_awaiting_laravel_record', ['migration' => $pending[$running]]);
                });
                try {
                    $status = $this->call('migrate', ['--force' => true,
                        '--path' => array_map(fn (string $name): string => "database/migrations/{$name}.php", $pending)]);
                    if ($status !== self::SUCCESS) {
                        throw new RuntimeException('El migrador ha terminado con error.');
                    }
                    $journal->record('migrations_registered');
                } catch (Throwable $failure) {
                    $journal->record('stopped', ['type' => $failure::class]);
                    throw $failure;
                }
            });
        } catch (Throwable $failure) {
            $this->error($failure instanceof RuntimeException && ! $failure instanceof \PDOException ? $failure->getMessage() : $failure::class);
            $this->error($started
                ? 'DETENIDO. Mantén el mantenimiento, conserva esta salida y no repitas la orden. Diagnostica con --check.'
                : 'Detenido antes de la primera migración.');

            return self::FAILURE;
        } finally {
            try {
                DB::scalar('SELECT RELEASE_LOCK(?)', [$lock]);
            } catch (Throwable) {
                // A lost session already released its lock.
            }
        }

        $result = $this->report('Postflight', $inspector->postflight($before, $reference));
        $result === self::SUCCESS
            ? $this->info('Migraciones aplicadas. El mantenimiento sigue activo.')
            : $this->error('Postflight no superado. Mantén el mantenimiento y conserva esta salida.');

        return $result;
    }

    /** @param list<array{string, bool, string}> $checks */
    private function report(string $title, array $checks, bool $onlyFailures = false): int
    {
        $failed = false;
        $this->line($title);
        foreach ($checks as [$name, $passed, $detail]) {
            $failed = $failed || ! $passed;
            if (! $passed || ! $onlyFailures) {
                $this->line(sprintf('  %s %s: %s', $passed ? 'OK     ' : 'BLOQUEO', $name, $detail));
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return array{execution: string, provenance: string, revisions: string} */
    protected function journalDirectories(): array
    {
        $root = storage_path('app/withdrawal-migration-journal');

        return ['execution' => $root.'/execution', 'provenance' => $root.'/provenance', 'revisions' => $root.'/revisions'];
    }

    /** Orientation only: the container may have lost it, so the schema decides. */
    private function previousExecutions(string $directory): void
    {
        foreach (glob($directory.'/*.jsonl') ?: [] as $file) {
            $lines = file($file, FILE_IGNORE_NEW_LINES) ?: [];
            $last = json_decode((string) end($lines), true);
            $this->line(sprintf('Ejecución anterior: %s %s', $last['state'] ?? 'ilegible', $last['details']['migration'] ?? ''));
        }
    }

    protected function hasTerminal(): bool
    {
        return stream_isatty(STDIN);
    }
}
