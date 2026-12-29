<?php

namespace Tests\Unit;

use App\Services\NewsBlockDocument;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NewsBlockDocumentTest extends TestCase
{
    public function test_the_seven_types_are_accepted_and_normalized(): void
    {
        $document = $this->document([
            ['type' => 'heading', 'data' => ['level' => 3, 'text' => '  Final de liga ']],
            ['type' => 'text', 'data' => ['paragraphs' => [
                [
                    ['text' => ' Hola ', 'bold' => false],
                    ['text' => 'a', 'bold' => true],
                    ['text' => 'todos', 'bold' => true],
                    ['text' => ' desde ', 'italic' => true, 'bold' => true, 'href' => '/club'],
                ],
                [['text' => " \u{00A0}\n"]],
                [['text' => "Una línea\r\ny otra"]],
            ]]],
            ['type' => 'image', 'data' => ['image_id' => 7, 'caption' => ' Pie ']],
            ['type' => 'gallery', 'data' => ['images' => [['image_id' => 8, 'caption' => ''], ['image_id' => 7, 'caption' => null]]]],
            ['type' => 'list', 'data' => ['ordered' => true, 'items' => ['Uno', ' Dos ']]],
            ['type' => 'button', 'data' => ['label' => 'Escríbenos', 'url' => 'mailto:club@example.test']],
            ['type' => 'document_link', 'data' => ['label' => 'Bases', 'url' => 'https://example.test/bases.pdf?a=1#b']],
        ], [$this->image(7), $this->image(8)]);

        $this->assertSame([
            ['type' => 'heading', 'data' => ['level' => 3, 'text' => 'Final de liga']],
            ['type' => 'text', 'data' => ['paragraphs' => [
                [
                    ['text' => 'Hola '],
                    ['text' => 'atodos', 'bold' => true],
                    ['text' => ' desde', 'bold' => true, 'italic' => true, 'href' => '/club'],
                ],
                [['text' => "Una línea\ny otra"]],
            ]]],
            ['type' => 'image', 'data' => ['image_id' => 7, 'caption' => 'Pie']],
            ['type' => 'gallery', 'data' => ['images' => [['image_id' => 8, 'caption' => null], ['image_id' => 7, 'caption' => null]]]],
            ['type' => 'list', 'data' => ['ordered' => true, 'items' => ['Uno', 'Dos']]],
            ['type' => 'button', 'data' => ['label' => 'Escríbenos', 'url' => 'mailto:club@example.test']],
            ['type' => 'document_link', 'data' => ['label' => 'Bases', 'url' => 'https://example.test/bases.pdf?a=1#b']],
        ], $document->blocks);
        $this->assertSame([7 => 2, 8 => 3], $document->citedImages());
        $this->assertSame([], $document->publicationErrors());
        $this->assertSame(
            "Final de liga\n\nHola atodos desde\n\nUna línea\ny otra\n\n1. Uno\n2. Dos",
            $document->plainText('Resumen')
        );
    }

    public static function invalidBlocks(): iterable
    {
        yield 'unknown type' => [['type' => 'html', 'data' => ['text' => 'x']]];
        yield 'extra block key' => [['type' => 'heading', 'data' => ['level' => 2, 'text' => 'x'], 'style' => 'red']];
        yield 'extra data key' => [['type' => 'heading', 'data' => ['level' => 2, 'text' => 'x', 'class' => 'big']]];
        yield 'h1' => [['type' => 'heading', 'data' => ['level' => 1, 'text' => 'x']]];
        yield 'level as text' => [['type' => 'heading', 'data' => ['level' => '2', 'text' => 'x']]];
        yield 'empty heading' => [['type' => 'heading', 'data' => ['level' => 2, 'text' => "\u{200B} "]]];
        yield 'long heading' => [['type' => 'heading', 'data' => ['level' => 2, 'text' => str_repeat('a', 256)]]];
        yield 'html heading' => [['type' => 'heading', 'data' => ['level' => 2, 'text' => '<img src=x onerror=alert(1)>']]];
        yield 'control character' => [['type' => 'heading', 'data' => ['level' => 2, 'text' => "a\u{0007}b"]]];
        yield 'empty text' => [['type' => 'text', 'data' => ['paragraphs' => []]]];
        yield 'text as string' => [['type' => 'text', 'data' => ['paragraphs' => 'hola']]];
        yield 'html split in fragments' => [['type' => 'text', 'data' => ['paragraphs' => [[['text' => '<scr'], ['text' => 'ipt>alert(1)</script>', 'bold' => true]]]]]];
        yield 'fragment with style' => [['type' => 'text', 'data' => ['paragraphs' => [[['text' => 'x', 'color' => 'red']]]]]];
        yield 'mark as text' => [['type' => 'text', 'data' => ['paragraphs' => [[['text' => 'x', 'bold' => 'yes']]]]]];
        yield 'hostile inline link' => [['type' => 'text', 'data' => ['paragraphs' => [[['text' => 'x', 'href' => 'javascript:alert(1)']]]]]];
        yield 'null inline link' => [['type' => 'text', 'data' => ['paragraphs' => [[['text' => 'x', 'href' => null]]]]]];
        yield 'too much text' => [['type' => 'text', 'data' => ['paragraphs' => [[['text' => str_repeat('a', 20001)]]]]]];
        yield 'image without upload' => [['type' => 'image', 'data' => ['image_id' => null, 'caption' => null]]];
        yield 'image by url' => [['type' => 'image', 'data' => ['image_id' => 'https://example.test/a.png', 'caption' => null]]];
        yield 'empty gallery' => [['type' => 'gallery', 'data' => ['images' => []]]];
        yield 'oversized gallery' => [['type' => 'gallery', 'data' => ['images' => array_fill(0, 21, ['image_id' => 1, 'caption' => null])]]];
        yield 'empty list' => [['type' => 'list', 'data' => ['ordered' => false, 'items' => []]]];
        yield 'blank item' => [['type' => 'list', 'data' => ['ordered' => false, 'items' => ['a', ' ']]]];
        yield 'nested item' => [['type' => 'list', 'data' => ['ordered' => false, 'items' => [['a']]]]];
        yield 'button without label' => [['type' => 'button', 'data' => ['label' => '', 'url' => '/club']]];
        yield 'document by mail' => [['type' => 'document_link', 'data' => ['label' => 'x', 'url' => 'mailto:club@example.test']]];
    }

    #[DataProvider('invalidBlocks')]
    public function test_invalid_blocks_are_rejected_with_their_position(array $block): void
    {
        $valid = ['type' => 'heading', 'data' => ['level' => 2, 'text' => 'Título']];

        try {
            $this->document([$valid, $block], []);
            $this->fail('The block must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertSame(['blocks.1'], array_keys($exception->errors()));
            $this->assertStringStartsWith('Bloque 2', $exception->errors()['blocks.1'][0]);
        }
    }

    public static function hostileLinks(): iterable
    {
        foreach ([
            'javascript:alert(1)', 'JaVaScRiPt:alert(1)', "java\nscript:alert(1)", ' javascript:alert(1)', 'data:text/html,x',
            'vbscript:x', 'file:///etc/passwd', '//evil.test', '/\\evil.test', '\\\\evil.test', "/\tevil", 'https:evil.test',
            'https://', 'https:///evil.test', 'https://user@evil.test', 'https://club.test:pass@evil.test', 'https://club.test:1@evil.test',
            'https://a b.test', "https://evil.test/\u{202E}gpj", 'mailto:', 'mailto:a@example.test?bcc=b@example.test', 'club', '#x', '',
        ] as $link) {
            yield json_encode($link) => [$link];
        }
    }

    #[DataProvider('hostileLinks')]
    public function test_hostile_links_are_rejected(string $url): void
    {
        $this->expectException(ValidationException::class);
        $this->document([['type' => 'button', 'data' => ['label' => 'x', 'url' => $url]]], []);
    }

    public function test_the_document_itself_is_closed_and_bounded(): void
    {
        $heading = ['type' => 'heading', 'data' => ['level' => 2, 'text' => 'x']];
        foreach ([
            '', 'null', '[]', '{"blocks":[]}', '{"blocks":{"a":1},"images":[]}', '{"blocks":[],"images":[],"html":"x"}', '{"blocks":[',
            json_encode(['blocks' => array_fill(0, NewsBlockDocument::MAX_BLOCKS + 1, $heading), 'images' => []]),
            json_encode(['blocks' => [], 'images' => [], 'pad' => str_repeat('a', NewsBlockDocument::MAX_BYTES)]),
            json_encode(['blocks' => [['type' => 'image', 'data' => ['image_id' => 5, 'caption' => null]]], 'images' => []]),
            json_encode(['blocks' => [], 'images' => [['id' => '5']]]),
        ] as $json) {
            try {
                NewsBlockDocument::fromJson($json);
                $this->fail('The document must be rejected: '.substr($json, 0, 60));
            } catch (ValidationException $exception) {
                $this->assertSame(['document'], array_keys($exception->errors()));
            }
        }
        $this->assertCount(100, $this->document(array_fill(0, 100, $heading), [])->blocks);
    }

    public function test_projection_falls_back_to_the_excerpt_and_fits_the_column(): void
    {
        $this->assertSame('Resumen', $this->document([], [])->plainText('Resumen'));
        $this->assertSame('Resumen', $this->document([
            ['type' => 'image', 'data' => ['image_id' => 1, 'caption' => 'Pie']],
            ['type' => 'button', 'data' => ['label' => 'Inscríbete', 'url' => '/club']],
        ], [$this->image(1)])->plainText('Resumen'));

        $text = fn (string $character): array => [
            'type' => 'text', 'data' => ['paragraphs' => [[['text' => str_repeat($character, 15000)]]]],
        ];
        $this->assertSame(20000, mb_strlen($this->document([$text('ñ'), $text('ñ')], [])->plainText('R')));
        $body = $this->document([$text('🏐'), $text('🏐')], [])->plainText('R');
        $this->assertLessThanOrEqual(65535, strlen($body));
        $this->assertTrue(mb_check_encoding($body, 'UTF-8'));
    }

    public function test_publication_requires_content_and_complete_images(): void
    {
        $this->assertSame(['document'], array_keys($this->document([], [])->publicationErrors()));

        $gallery = [['type' => 'gallery', 'data' => ['images' => [['image_id' => 1, 'caption' => null], ['image_id' => 2, 'caption' => null]]]]];
        foreach ([['alt' => ' '], ['source' => null], ['rights_confirmed' => false]] as $missing) {
            $document = $this->document($gallery, [$this->image(1), [...$this->image(2), ...$missing]]);
            $this->assertSame(['blocks.0'], array_keys($document->publicationErrors()));
        }
    }

    private function document(array $blocks, array $images): NewsBlockDocument
    {
        return NewsBlockDocument::fromJson(json_encode(['blocks' => $blocks, 'images' => $images], JSON_THROW_ON_ERROR));
    }

    private function image(int $id): array
    {
        return ['id' => $id, 'alt' => 'Alt', 'credit' => null, 'source' => 'Archivo del Club', 'rights_confirmed' => true];
    }
}
