@extends('admin.layout')

@push('styles')
    <link href="{{ asset('css/news-editor.css') }}" rel="stylesheet">
@endpush

@php
    // Internal paths belong to the public website, not to this panel.
    $href = fn (string $url): string => str_starts_with($url, '/')
        ? rtrim((string) config('app.frontend_url'), '/').$url
        : $url;
    // Built here because Blade line breaks would add spaces between fragments. Every value is escaped.
    $richText = function (array $fragments) use ($href): string {
        $html = '';
        foreach ($fragments as $fragment) {
            $text = e($fragment['text']);
            $text = ($fragment['italic'] ?? false) ? "<em>{$text}</em>" : $text;
            $text = ($fragment['bold'] ?? false) ? "<strong>{$text}</strong>" : $text;
            $html .= isset($fragment['href'])
                ? '<a href="'.e($href($fragment['href'])).'" target="_blank" rel="noopener noreferrer">'.$text.'</a>'
                : $text;
        }

        return $html;
    };
    $state = $article->publicationState();
@endphp

@section('content')
    <div class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-3">
        <span>
            Vista previa de lo último guardado
            <span class="badge {{ $state->badgeClass() }}">{{ $state->label() }}</span>
            Es orientativa y solo se ve en el panel.
        </span>
        <a href="{{ route('admin.news-articles.edit', $article) }}" class="btn btn-sm btn-outline-secondary">Editar</a>
    </div>

    <article class="news-preview">
        <h1>{{ $article->title }}</h1>
        <p class="news-preview-date">{{ $article->published_at?->format('d/m/Y') ?? 'Sin fecha de publicación' }}</p>
        <p class="news-preview-excerpt">{{ $article->excerpt }}</p>
        @if ($article->image_key)
            <figure>
                <img
                    src="{{ route('admin.news-articles.image', $article) }}"
                    alt="{{ $article->image_alt }}"
                    width="{{ $article->image_width }}"
                    height="{{ $article->image_height }}"
                >
                @if ($article->image_credit)
                    <figcaption>{{ $article->image_credit }}</figcaption>
                @endif
            </figure>
        @endif

        <div class="news-preview-body">
            @forelse ($article->blocks as $block)
                @php($data = $block->data)
                @switch($block->type)
                    @case(\App\Enums\NewsBlockType::HEADING)
                        <h{{ (int) $data['level'] }}>{{ $data['text'] }}</h{{ (int) $data['level'] }}>
                        @break
                    @case(\App\Enums\NewsBlockType::TEXT)
                        @foreach ($data['paragraphs'] as $fragments)
                            <p>{!! $richText($fragments) !!}</p>
                        @endforeach
                        @break
                    @case(\App\Enums\NewsBlockType::IMAGE)
                        @include('admin.news-articles._preview-image', ['item' => $data])
                        @break
                    @case(\App\Enums\NewsBlockType::GALLERY)
                        <div class="news-preview-gallery">
                            @foreach ($data['images'] as $item)
                                @include('admin.news-articles._preview-image')
                            @endforeach
                        </div>
                        @break
                    @case(\App\Enums\NewsBlockType::LIST)
                        <{{ $data['ordered'] ? 'ol' : 'ul' }}>
                            @foreach ($data['items'] as $item)
                                <li>{{ $item }}</li>
                            @endforeach
                        </{{ $data['ordered'] ? 'ol' : 'ul' }}>
                        @break
                    @case(\App\Enums\NewsBlockType::BUTTON)
                        <p><a class="btn btn-primary" href="{{ $href($data['url']) }}" target="_blank" rel="noopener noreferrer">{{ $data['label'] }}</a></p>
                        @break
                    @case(\App\Enums\NewsBlockType::DOCUMENT_LINK)
                        <p><a class="btn btn-outline-primary" href="{{ $href($data['url']) }}" target="_blank" rel="noopener noreferrer">Documento: {{ $data['label'] }}</a></p>
                        @break
                @endswitch
            @empty
                <p class="text-secondary">La noticia todavía no tiene contenido.</p>
            @endforelse
        </div>
    </article>
@endsection
