<div class="card shadow-sm mb-3">
    <div class="card-header fw-semibold">Al compartir el enlace</div>
    <div class="card-body">
        <div class="news-social-card">
            @if ($article->image_key)
                <img
                    src="{{ route('admin.news-articles.social-image', $article) }}"
                    alt="Imagen que se mostrará al compartir la noticia"
                    width="1200"
                    height="630"
                >
            @else
                <p class="news-social-empty">Sin portada guardada</p>
            @endif
            <div class="news-social-text">
                <span class="news-social-domain">{{ parse_url((string) config('app.frontend_url'), PHP_URL_HOST) }}</span>
                <strong>{{ $article->seo_title ?: $article->title }}</strong>
                <span>{{ $article->seo_description ?: $article->excerpt }}</span>
            </div>
        </div>
        <p class="form-text mb-0">
            Orientativa y según lo último guardado. Usa el título y la descripción SEO o, si faltan, el título y el
            resumen. Cada red puede recortarla de otra forma.
        </p>
    </div>
</div>
