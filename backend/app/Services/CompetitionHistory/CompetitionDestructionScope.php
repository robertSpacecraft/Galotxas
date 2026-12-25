<?php

namespace App\Services\CompetitionHistory;

use InvalidArgumentException;

final readonly class CompetitionDestructionScope
{
    private function __construct(public string $kind, public int $id, public string $purpose)
    {
        if ($id < 1) {
            throw new InvalidArgumentException('El identificador de ámbito no es válido.');
        }
    }

    public static function category(int $id): self
    {
        return new self('category', $id, 'container');
    }

    public static function championship(int $id): self
    {
        return new self('championship', $id, 'container');
    }

    public static function season(int $id): self
    {
        return new self('season', $id, 'container');
    }

    public static function league(int $championshipId): self
    {
        return new self('championship', $championshipId, 'league_replace');
    }

    public static function cup(int $categoryId): self
    {
        return new self('category', $categoryId, 'cup_replace');
    }

    public static function finals(int $categoryId): self
    {
        return new self('category', $categoryId, 'finals_replace');
    }

    public function isContainer(): bool
    {
        return $this->purpose === 'container';
    }
}
