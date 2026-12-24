<?php

namespace App\Support\Migrations;

/** Append-only record outside the non-transactional DDL being recorded. */
class ExecutionJournal
{
    /** @var resource|null */
    private $stream = null;

    private array $identity = [];

    private int $sequence = 0;

    public function __construct(private readonly string $directory) {}

    public function assertNoUnresolvedExecution(string $migration, array $target): void
    {
        if (! is_dir($this->directory) || ! is_readable($this->directory)) {
            throw new ExecutionJournalException('Se requiere un directorio existente de journal durable.');
        }
        foreach (glob($this->directory.'/*.jsonl') as $file) {
            $lines = file($file, FILE_IGNORE_NEW_LINES);
            if ($lines === false || $lines === []) {
                throw new ExecutionJournalException('Journal vacío/ilegible: inspección y recuperación manual autorizada requeridas.');
            }
            $last = null;
            try {
                foreach ($lines as $sequence => $line) {
                    $event = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                    if (($event['sequence'] ?? null) !== $sequence + 1
                        || ($sequence > 0 && ($event['execution_token'] ?? null) !== $last['execution_token'])) {
                        throw new ExecutionJournalException('Secuencia o identidad de journal inválida.');
                    }
                    $last = $event;
                }
            } catch (\JsonException $failure) {
                throw new ExecutionJournalException('Journal incompleto: inspección y recuperación manual autorizada requeridas.', previous: $failure);
            }
            if (($last['migration'] ?? null) === $migration
                && ($last['target']['environment'] ?? null) === $target['environment']
                && ($last['target']['database'] ?? null) === $target['database']
                && ! in_array($last['state'] ?? null, ['compensated', 'schema_verified_awaiting_laravel_record'], true)) {
                throw new ExecutionJournalException('Ejecución previa sin resolver: inspeccionar journal/esquema y exigir recuperación manual autorizada.');
            }
        }
    }

    public function prepare(array $identity): string
    {
        if ($this->stream !== null || ! str_starts_with($this->directory, '/')
            || ! is_dir($this->directory) || is_link($this->directory)) {
            throw new ExecutionJournalException('Se requiere un directorio absoluto de journal persistente, existente y exclusivo.');
        }

        $this->identity = $identity;
        $path = $this->directory.'/'.$identity['execution_token'].'.jsonl';
        $this->stream = @fopen($path, 'x+b');
        if ($this->stream === false) {
            $this->stream = null;
            throw new ExecutionJournalException('No se puede crear el journal durable; cero CREATE permitidos.');
        }

        // x+b already guarantees exclusive creation. This private handle has
        // exactly one writer; the per-schema GET_LOCK serializes migrations.
        if (! chmod($path, 0600)) {
            throw new ExecutionJournalException('No se puede proteger el journal durable.');
        }

        $this->record('prepared');
        // Persist the directory entry too, not just the contents of the file.
        $directory = @fopen($this->directory, 'r');
        if ($directory === false) {
            throw new ExecutionJournalException('No se puede sincronizar el directorio del journal.');
        }
        try {
            if (! fsync($directory)) {
                throw new ExecutionJournalException('No se puede sincronizar el directorio del journal.');
            }
        } finally {
            fclose($directory);
        }

        return $path;
    }

    public function record(string $state, array $details = []): void
    {
        if (! is_resource($this->stream)) {
            throw new ExecutionJournalException('El journal durable no está preparado.');
        }
        $line = json_encode([
            ...$this->identity,
            'sequence' => ++$this->sequence,
            'at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            'state' => $state,
            'details' => $details,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";

        if (fwrite($this->stream, $line) !== strlen($line)
            || ! fflush($this->stream) || ! fsync($this->stream)) {
            throw new ExecutionJournalException('Falló la escritura/sincronización del journal; detener e inspeccionar, sin replay.');
        }
        RemoteMigrationWindow::evidence($line);
    }

    public function __destruct()
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }
}
