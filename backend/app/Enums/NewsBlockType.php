<?php

namespace App\Enums;

enum NewsBlockType: string
{
    case HEADING = 'heading';
    case TEXT = 'text';
    case IMAGE = 'image';
    case GALLERY = 'gallery';
    case LIST = 'list';
    case BUTTON = 'button';
    case DOCUMENT_LINK = 'document_link';

    public function label(): string
    {
        return match ($this) {
            self::HEADING => 'Encabezado',
            self::TEXT => 'Texto',
            self::IMAGE => 'Imagen',
            self::GALLERY => 'Galería',
            self::LIST => 'Lista',
            self::BUTTON => 'Botón',
            self::DOCUMENT_LINK => 'Documento enlazado',
        };
    }
}
