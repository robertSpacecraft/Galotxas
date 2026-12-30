<?php

namespace App\Services;

use App\Enums\NewsBlockType;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JsonException;

/**
 * Complete content of a block article, as sent by the editor in one JSON field.
 * Every accepted key is listed here (ADR-068): there is no HTML and no free-form data.
 */
final class NewsBlockDocument
{
    public const MAX_BYTES = 512 * 1024;

    public const MAX_BLOCKS = 100;

    public const MAX_GALLERY_IMAGES = 20;

    /**
     * UTF-16 units, as JavaScript counts them: the frontend in production rejects a longer `body`.
     * At most three bytes each, so the projection also fits its TEXT column (65,535 bytes).
     */
    private const MAX_BODY_UNITS = 20000;

    private const MAX_TEXT_CHARACTERS = 20000;

    private const MAX_PARAGRAPHS = 100;

    private const MAX_FRAGMENTS = 200;

    private const MAX_LIST_ITEMS = 100;

    /**
     * @param  list<array{type: string, data: array<string, mixed>}>  $blocks
     * @param  array<int, array{alt: ?string, credit: ?string, source: ?string, rights_confirmed: bool}>  $images
     */
    private function __construct(
        public readonly array $blocks,
        public readonly array $images,
    ) {}

    /** @throws ValidationException */
    public static function fromJson(string $json): self
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['document' => 'El contenido supera el tamaño máximo permitido.']);
        }

        try {
            $payload = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $payload = null;
        }

        if (! is_array($payload)
            || ! self::hasExactKeys($payload, ['blocks', 'images'])
            || ! is_array($payload['blocks']) || ! array_is_list($payload['blocks'])
            || ! is_array($payload['images']) || ! array_is_list($payload['images'])) {
            throw ValidationException::withMessages(['document' => 'El contenido de la noticia no es válido.']);
        }
        if (count($payload['blocks']) > self::MAX_BLOCKS) {
            throw ValidationException::withMessages([
                'document' => 'La noticia admite un máximo de '.self::MAX_BLOCKS.' bloques.',
            ]);
        }

        $errors = [];
        $blocks = [];
        foreach ($payload['blocks'] as $index => $block) {
            $label = '';
            try {
                $type = is_array($block) && is_string($block['type'] ?? null)
                    ? NewsBlockType::tryFrom($block['type'])
                    : null;
                if ($type === null || ! self::hasExactKeys($block, ['type', 'data']) || ! is_array($block['data'])) {
                    throw new InvalidArgumentException('el tipo o la estructura no son válidos.');
                }
                $label = ' ('.$type->label().')';
                $blocks[$index] = ['type' => $type->value, 'data' => self::blockData($type, $block['data'])];
            } catch (InvalidArgumentException $exception) {
                $errors['blocks.'.$index] = 'Bloque '.($index + 1).$label.': '.$exception->getMessage();
            }
        }

        $positions = self::imagePositions($blocks);
        $images = [];
        foreach ($payload['images'] as $image) {
            $id = is_array($image) ? ($image['id'] ?? null) : null;
            if (! is_int($id) || isset($images[$id])
                || ! self::hasExactKeys($image, ['id', 'alt', 'credit', 'source', 'rights_confirmed'])
                || ! is_bool($image['rights_confirmed'])) {
                $errors['document'] = 'Los datos de las imágenes no son válidos.';

                continue;
            }
            if (! isset($positions[$id])) {
                // Its block may be invalid already; otherwise nothing cites the image.
                continue;
            }
            try {
                $images[$id] = [
                    'alt' => self::text($image['alt'], 'el texto alternativo', 255, required: false),
                    'credit' => self::text($image['credit'], 'el crédito', 255, required: false),
                    'source' => self::text($image['source'], 'la procedencia', 500, required: false),
                    'rights_confirmed' => $image['rights_confirmed'],
                ];
            } catch (InvalidArgumentException $exception) {
                $errors['blocks.'.$positions[$id]] ??= 'Bloque '.($positions[$id] + 1).': '.$exception->getMessage();
            }
        }
        if ($errors === [] && array_diff_key($positions, $images) !== []) {
            $errors['document'] = 'Faltan los datos de alguna imagen.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return new self($blocks, $images);
    }

    /**
     * Requirements that only apply to published or scheduled articles.
     *
     * @return array<string, string>
     */
    public function publicationErrors(): array
    {
        if ($this->blocks === []) {
            return ['document' => 'Añade al menos un bloque de contenido para publicar.'];
        }

        $errors = [];
        foreach (self::imagePositions($this->blocks) as $id => $index) {
            $image = $this->images[$id];
            $missing = array_keys(array_filter([
                'texto alternativo' => $image['alt'] === null,
                'procedencia' => $image['source'] === null,
                'confirmación de derechos' => ! $image['rights_confirmed'],
            ]));
            if ($missing !== []) {
                $errors['blocks.'.$index] ??= 'Bloque '.($index + 1).': para publicar falta '
                    .implode(', ', $missing).' en una imagen.';
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $data  Data of a validated block.
     * @return list<int>
     */
    public static function imageIds(NewsBlockType $type, array $data): array
    {
        return match ($type) {
            NewsBlockType::IMAGE => [$data['image_id']],
            NewsBlockType::GALLERY => array_column($data['images'], 'image_id'),
            default => [],
        };
    }

    /** @return array<int, int> First block position by cited image id. */
    public function citedImages(): array
    {
        return self::imagePositions($this->blocks);
    }

    /**
     * Compatible projection stored in `body`: headings, paragraphs and lists.
     * Labels and captions make no sense without their link or image.
     */
    public function plainText(string $fallback): string
    {
        $parts = [];
        foreach ($this->blocks as ['type' => $type, 'data' => $data]) {
            if ($type === NewsBlockType::HEADING->value) {
                $parts[] = $data['text'];
            } elseif ($type === NewsBlockType::TEXT->value) {
                foreach ($data['paragraphs'] as $fragments) {
                    $parts[] = implode('', array_column($fragments, 'text'));
                }
            } elseif ($type === NewsBlockType::LIST->value) {
                $lines = [];
                foreach ($data['items'] as $index => $item) {
                    $lines[] = ($data['ordered'] ? ($index + 1).'. ' : '- ').$item;
                }
                $parts[] = implode("\n", $lines);
            }
        }

        $text = rtrim(self::limitBody(implode("\n\n", $parts)));

        return $text !== '' ? $text : $fallback;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function blockData(NewsBlockType $type, array $data): array
    {
        $keys = match ($type) {
            NewsBlockType::HEADING => ['level', 'text'],
            NewsBlockType::TEXT => ['paragraphs'],
            NewsBlockType::IMAGE => ['image_id', 'caption'],
            NewsBlockType::GALLERY => ['images'],
            NewsBlockType::LIST => ['ordered', 'items'],
            NewsBlockType::BUTTON, NewsBlockType::DOCUMENT_LINK => ['label', 'url'],
        };
        if (! self::hasExactKeys($data, $keys)) {
            throw new InvalidArgumentException('los datos no son válidos.');
        }

        return match ($type) {
            NewsBlockType::HEADING => self::heading($data),
            NewsBlockType::TEXT => self::richText($data),
            NewsBlockType::IMAGE => self::image($data),
            NewsBlockType::GALLERY => self::gallery($data),
            NewsBlockType::LIST => self::itemList($data),
            NewsBlockType::BUTTON => [
                'label' => self::text($data['label'], 'el texto del botón', 255),
                'url' => self::link($data['url']),
            ],
            NewsBlockType::DOCUMENT_LINK => [
                'label' => self::text($data['label'], 'el nombre del documento', 255),
                'url' => self::link($data['url'], allowMail: false),
            ],
        };
    }

    private static function heading(array $data): array
    {
        if (! in_array($data['level'], [2, 3, 4], true)) {
            throw new InvalidArgumentException('el nivel debe ser H2, H3 o H4.');
        }

        return ['level' => $data['level'], 'text' => self::text($data['text'], 'el encabezado', 255)];
    }

    private static function richText(array $data): array
    {
        $paragraphs = [];
        foreach (self::items($data['paragraphs'], self::MAX_PARAGRAPHS, 'párrafos') as $fragments) {
            $paragraph = self::paragraph(self::items($fragments, self::MAX_FRAGMENTS, 'fragmentos por párrafo'));
            if ($paragraph !== []) {
                $paragraphs[] = $paragraph;
            }
        }
        if ($paragraphs === []) {
            throw new InvalidArgumentException('escribe algún texto o elimina el bloque.');
        }

        $length = 0;
        foreach ($paragraphs as $paragraph) {
            $length += mb_strlen(implode('', array_column($paragraph, 'text')));
        }
        if ($length > self::MAX_TEXT_CHARACTERS) {
            throw new InvalidArgumentException('el texto no puede superar '.self::MAX_TEXT_CHARACTERS.' caracteres.');
        }

        return ['paragraphs' => $paragraphs];
    }

    /**
     * @param  list<mixed>  $fragments
     * @return list<array{text: string, bold?: true, italic?: true, href?: string}>
     */
    private static function paragraph(array $fragments): array
    {
        $result = [];
        foreach ($fragments as $fragment) {
            if (! is_array($fragment)
                || array_diff(array_keys($fragment), ['text', 'bold', 'italic', 'href']) !== []
                || ! is_string($fragment['text'] ?? null)
                || ! is_bool($fragment['bold'] ?? false)
                || ! is_bool($fragment['italic'] ?? false)) {
                throw new InvalidArgumentException('el formato del texto no es válido.');
            }

            $marks = [];
            if ($fragment['bold'] ?? false) {
                $marks['bold'] = true;
            }
            if ($fragment['italic'] ?? false) {
                $marks['italic'] = true;
            }
            if (array_key_exists('href', $fragment)) {
                $marks['href'] = self::link($fragment['href']);
            }

            $text = self::normalize($fragment['text']);
            $last = array_key_last($result);
            if ($last !== null && array_diff_key($result[$last], ['text' => '']) === $marks) {
                $result[$last]['text'] .= $text;
            } elseif ($text !== '') {
                $result[] = ['text' => $text, ...$marks];
            }
        }

        while ($result !== [] && ($result[0]['text'] = self::trimStart($result[0]['text'])) === '') {
            array_shift($result);
        }
        while ($result !== []) {
            $last = array_key_last($result);
            if (($result[$last]['text'] = self::trimEnd($result[$last]['text'])) !== '') {
                break;
            }
            array_pop($result);
        }

        // Checked as a whole: a tag could be split between two fragments.
        self::assertPlain(implode('', array_column($result, 'text')), 'el texto', multiline: true);

        return $result;
    }

    private static function image(array $data): array
    {
        if (! is_int($data['image_id']) || $data['image_id'] < 1) {
            throw new InvalidArgumentException('sube una imagen o elimina el bloque.');
        }

        return [
            'image_id' => $data['image_id'],
            'caption' => self::text($data['caption'], 'el pie de fotografía', 500, required: false),
        ];
    }

    private static function gallery(array $data): array
    {
        $images = [];
        foreach (self::items($data['images'], self::MAX_GALLERY_IMAGES, 'imágenes') as $image) {
            if (! is_array($image) || ! self::hasExactKeys($image, ['image_id', 'caption'])) {
                throw new InvalidArgumentException('los datos no son válidos.');
            }
            $images[] = self::image($image);
        }
        if ($images === []) {
            throw new InvalidArgumentException('sube al menos una imagen o elimina el bloque.');
        }

        return ['images' => $images];
    }

    private static function itemList(array $data): array
    {
        if (! is_bool($data['ordered'])) {
            throw new InvalidArgumentException('el tipo de lista no es válido.');
        }

        $items = [];
        foreach (self::items($data['items'], self::MAX_LIST_ITEMS, 'elementos') as $item) {
            $items[] = self::text($item, 'cada elemento', 1000);
        }
        if ($items === []) {
            throw new InvalidArgumentException('añade al menos un elemento.');
        }

        return ['ordered' => $data['ordered'], 'items' => $items];
    }

    private static function limitBody(string $text): string
    {
        $utf16 = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');
        if (strlen($utf16) <= 2 * self::MAX_BODY_UNITS) {
            return $text;
        }

        $head = substr($utf16, 0, 2 * self::MAX_BODY_UNITS);
        if (preg_match('/[\xD8-\xDB].$/sD', $head) === 1) {
            // The first half of a surrogate pair.
            $head = substr($head, 0, -2);
        }
        $head = mb_convert_encoding($head, 'UTF-8', 'UTF-16BE');

        // Do not split an accent, a flag or a joined emoji either, unless it is all there is.
        return grapheme_extract($text, strlen($head), GRAPHEME_EXTR_MAXBYTES) ?: $head;
    }

    /** Only http(s), internal paths and, where it makes sense, a plain e-mail address. */
    private static function link(mixed $value, bool $allowMail = true): string
    {
        $url = is_string($value) ? trim($value) : '';
        if ($url === '') {
            throw new InvalidArgumentException('falta el enlace.');
        }
        if (mb_strlen($url) > 2048) {
            throw new InvalidArgumentException('el enlace es demasiado largo.');
        }

        $clean = preg_match('/[\p{C}\p{Z}\\\\<>"]/u', $url) === 0;
        if ($clean && $url[0] === '/' && ! str_starts_with($url, '//')) {
            return $url;
        }
        // The host is mandatory and credentials are not allowed.
        if ($clean && preg_match('~^https?://[^/?#@:]+(?::(\d{1,5}))?(?:[/?#]|$)~i', $url, $match) === 1) {
            $port = (int) (($match[1] ?? '') === '' ? 443 : $match[1]);

            return $port >= 1 && $port <= 65535 ? $url : throw new InvalidArgumentException('el puerto del enlace no es válido.');
        }
        if ($clean && $allowMail && str_starts_with($url, 'mailto:')
            && filter_var(substr($url, 7), FILTER_VALIDATE_EMAIL) !== false) {
            return $url;
        }

        throw new InvalidArgumentException($allowMail
            ? 'el enlace debe empezar por https://, http://, mailto: o ser una ruta interna como /club.'
            : 'el enlace debe empezar por https://, http:// o ser una ruta interna como /club.');
    }

    private static function text(mixed $value, string $name, int $max, bool $required = true): ?string
    {
        if ($value !== null && ! is_string($value)) {
            throw new InvalidArgumentException($name.' no es válido.');
        }

        $text = self::trimEnd(self::trimStart(self::normalize($value ?? '')));
        if ($text === '') {
            return $required ? throw new InvalidArgumentException('falta '.$name.'.') : null;
        }
        if (mb_strlen($text) > $max) {
            throw new InvalidArgumentException($name.' no puede superar '.$max.' caracteres.');
        }
        self::assertPlain($text, $name, multiline: false);

        return $text;
    }

    private static function assertPlain(string $text, string $name, bool $multiline): void
    {
        if (preg_match($multiline ? '/[^\P{Cc}\n]/u' : '/\p{Cc}/u', $text) === 1) {
            throw new InvalidArgumentException($name.' contiene caracteres no admitidos.');
        }
        if (preg_match('/<\s*\/?\s*[a-z][^>]*>/iu', $text) === 1) {
            throw new InvalidArgumentException($name.' no puede incluir HTML.');
        }
    }

    private static function normalize(string $text): string
    {
        return str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $text);
    }

    private static function trimStart(string $text): string
    {
        return (string) preg_replace('/^[\s\p{Z}\x{200B}\x{FEFF}]+/u', '', $text);
    }

    private static function trimEnd(string $text): string
    {
        return (string) preg_replace('/[\s\p{Z}\x{200B}\x{FEFF}]+$/u', '', $text);
    }

    /** @return list<mixed> */
    private static function items(mixed $value, int $max, string $name): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException('los datos no son válidos.');
        }
        if (count($value) > $max) {
            throw new InvalidArgumentException('se admite un máximo de '.$max.' '.$name.'.');
        }

        return $value;
    }

    /** @param  list<string>  $keys */
    private static function hasExactKeys(array $value, array $keys): bool
    {
        return count($value) === count($keys) && array_diff(array_keys($value), $keys) === [];
    }

    /**
     * @param  array<int, array{type: string, data: array<string, mixed>}>  $blocks
     * @return array<int, int>
     */
    private static function imagePositions(array $blocks): array
    {
        $positions = [];
        foreach ($blocks as $index => ['type' => $type, 'data' => $data]) {
            foreach (self::imageIds(NewsBlockType::from($type), $data) as $id) {
                $positions[$id] ??= $index;
            }
        }

        return $positions;
    }
}
