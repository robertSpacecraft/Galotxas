<?php

namespace App\Exceptions;

use App\Models\Category;
use InvalidArgumentException;

final class CategoryArchivedException extends InvalidArgumentException
{
    public const MESSAGE = 'La categoría está archivada. Reactívala antes de modificar la competición.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    public static function assertActive(Category $category): void
    {
        if ($category->archived_at !== null) {
            throw new self;
        }
    }
}
