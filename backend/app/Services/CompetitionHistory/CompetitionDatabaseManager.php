<?php

namespace App\Services\CompetitionHistory;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;

use function Illuminate\Support\enum_value;

/** One physical connection, including models already hydrated with its name. */
final class CompetitionDatabaseManager extends DatabaseManager
{
    private bool $retired = false;

    public function retire(): void
    {
        $this->retired = true;
        $this->connections = [];
    }

    public function __construct(private readonly Connection $unit)
    {
        parent::__construct(app(), app('db.factory'));
        $this->connections = [$unit->getName() => $unit];
        $this->reconnector = static fn () => throw new LogicException('No se permite reconectar una unidad de competición.');
    }

    public function connection($name = null): Connection
    {
        // Resolver-only services may survive the unit. Resolve through the current
        // authoritative binding, including a later E6 unit, never through this lease.
        if ($this->retired) {
            return app('db')->connection($name);
        }
        if ($name !== null && enum_value($name) !== $this->unit->getName()) {
            throw new LogicException('La unidad requiere una única conexión física.');
        }

        return $this->unit;
    }

    public function getDefaultConnection(): string
    {
        return $this->retired ? app('db')->getDefaultConnection() : $this->unit->getName();
    }

    public function setDefaultConnection($name): void
    {
        $this->connection($name);
    }

    public function reconnect($name = null): never
    {
        throw new LogicException('No se permite reconectar una unidad de competición.');
    }

    public function build(array $config): never
    {
        throw new LogicException('La unidad no admite conexiones independientes.');
    }

    public function connectUsing(string $name, array $config, bool $force = false): never
    {
        throw new LogicException('La unidad no admite conexiones independientes.');
    }
}
