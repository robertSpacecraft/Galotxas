@if ($image = $images->get($item['image_id']))
    <figure>
        <img
            src="{{ route('admin.news-articles.images.show', [$article, $image]) }}"
            alt="{{ $image->alt }}"
            width="{{ $image->width }}"
            height="{{ $image->height }}"
        >
        @if ($item['caption'] || $image->credit)
            <figcaption>
                {{ $item['caption'] }}
                @if ($image->credit)
                    <small>{{ $image->credit }}</small>
                @endif
            </figcaption>
        @endif
    </figure>
@endif
