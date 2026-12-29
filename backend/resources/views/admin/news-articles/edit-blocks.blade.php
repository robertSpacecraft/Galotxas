@extends('admin.layout')

@push('styles')
    <link href="{{ asset('css/news-editor.css') }}" rel="stylesheet">
@endpush

@push('scripts')
    <script src="{{ asset('js/news-editor.js') }}" defer></script>
@endpush

@php
    $state = $article->publicationState();
@endphp

@section('content')
    <div class="container-fluid px-0">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
            <div>
                <h1 class="mb-2">Editar noticia</h1>
                <p class="text-secondary mb-0">{{ $article->title }}</p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <a
                    href="{{ route('admin.news-articles.preview', $article) }}"
                    class="btn btn-outline-primary"
                    target="_blank"
                    aria-describedby="news-preview-help"
                >Vista previa</a>
                <a href="{{ route('admin.news-articles.index') }}" class="btn btn-outline-secondary">Volver</a>
            </div>
            <p id="news-preview-help" class="form-text w-100 mt-0 mb-0">
                La vista previa se abre en otra pestaña y muestra lo último guardado.
            </p>
        </div>

        @if (session('success'))
            <div class="alert alert-success" role="status">{{ session('success') }}</div>
        @endif

        <noscript>
            <div class="alert alert-danger">El editor de noticias necesita JavaScript.</div>
        </noscript>

        <form
            id="news-editor"
            method="POST"
            action="{{ route('admin.news-articles.update', $article) }}"
            enctype="multipart/form-data"
            autocomplete="off"
            data-upload-url="{{ route('admin.news-articles.images.store', $article) }}"
            novalidate
        >
            @csrf
            @method('PUT')
            <input type="hidden" name="edit_version" value="{{ $article->edit_version }}">
            <input type="hidden" name="image_rights_confirmed" value="0">
            <input type="hidden" name="remove_image" value="0">

            <div id="news-errors" class="alert alert-danger" role="alert" tabindex="-1" hidden></div>

            <div class="news-editor-layout">
                <div class="news-editor-main">
                    <div class="card shadow-sm mb-3">
                        <div class="card-body">
                            <div class="mb-3">
                                <label for="title" class="form-label">Título</label>
                                <input
                                    id="title"
                                    type="text"
                                    name="title"
                                    class="form-control"
                                    value="{{ $article->title }}"
                                    maxlength="255"
                                    required
                                >
                            </div>
                            <div>
                                <label for="excerpt" class="form-label">Resumen</label>
                                <textarea
                                    id="excerpt"
                                    name="excerpt"
                                    rows="3"
                                    class="form-control"
                                    maxlength="500"
                                    required
                                >{{ $article->excerpt }}</textarea>
                                <div class="form-text">
                                    Se muestra en la portada y en el listado, y sirve de descripción SEO de respaldo.
                                </div>
                            </div>
                        </div>
                    </div>

                    <section aria-labelledby="news-content-title">
                        <h2 id="news-content-title" class="fs-5 mb-2">Contenido</h2>
                        <div id="news-blocks"></div>
                        <div id="news-status" class="visually-hidden" role="status" aria-live="polite"></div>
                    </section>
                </div>

                <aside class="news-editor-side" aria-label="Configuración editorial">
                    <div class="card shadow-sm mb-3">
                        <div class="card-header fw-semibold">Publicación</div>
                        <div class="card-body">
                            <p class="mb-3">
                                Estado efectivo:
                                <span class="badge {{ $state->badgeClass() }}">{{ $state->label() }}</span>
                            </p>
                            <div class="mb-3">
                                <label for="status" class="form-label">Estado editorial</label>
                                <select id="status" name="status" class="form-select" required>
                                    @foreach ($statusOptions as $value => $label)
                                        <option value="{{ $value }}" @selected($article->status->value === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                                <div class="form-text">
                                    Publicada sin fecha futura se publica ahora; una fecha futura la deja programada.
                                </div>
                            </div>
                            <div class="mb-3">
                                <label for="published_at" class="form-label">Fecha de publicación</label>
                                <input
                                    id="published_at"
                                    type="datetime-local"
                                    name="published_at"
                                    class="form-control"
                                    value="{{ $article->published_at?->format('Y-m-d\TH:i') }}"
                                    @readonly($article->hasBeenEffectivelyPublished())
                                >
                                <div class="form-text">
                                    Zona horaria: {{ $appTimezone }}. La fecha queda bloqueada tras la publicación efectiva.
                                </div>
                            </div>
                            <button type="submit" class="btn btn-primary w-100">Guardar noticia</button>
                            <p id="news-save-state" class="form-text mb-0" aria-live="polite"></p>
                        </div>
                    </div>

                    <div class="card shadow-sm mb-3">
                        <div class="card-header fw-semibold">Imagen de portada</div>
                        <div class="card-body">
                            @if ($article->image_key)
                                <img
                                    src="{{ route('admin.news-articles.image', $article) }}"
                                    alt="{{ $article->image_alt ?: 'Vista previa administrativa' }}"
                                    width="{{ $article->image_width }}"
                                    height="{{ $article->image_height }}"
                                    class="news-editor-preview mb-3"
                                >
                            @endif
                            <div class="mb-3">
                                <label for="image" class="form-label">
                                    Imagen principal {{ $article->image_key ? 'nueva (opcional)' : '(opcional en borrador)' }}
                                </label>
                                <input
                                    id="image"
                                    type="file"
                                    name="image"
                                    class="form-control"
                                    accept="image/jpeg,image/png,image/webp"
                                >
                                <div class="form-text">
                                    JPEG, PNG o WebP; máximo 8 MB y 6000 × 6000 px. Se recomienda una composición 16:9.
                                </div>
                            </div>
                            <div class="mb-3">
                                <label for="image_alt" class="form-label">Texto alternativo de la portada</label>
                                <input
                                    id="image_alt"
                                    type="text"
                                    name="image_alt"
                                    class="form-control"
                                    value="{{ $article->image_alt }}"
                                    maxlength="255"
                                >
                                <div class="form-text">Obligatorio para publicar.</div>
                            </div>
                            <div class="mb-3">
                                <label for="image_credit" class="form-label">Crédito público de la portada (opcional)</label>
                                <input
                                    id="image_credit"
                                    type="text"
                                    name="image_credit"
                                    class="form-control"
                                    value="{{ $article->image_credit }}"
                                    maxlength="255"
                                >
                            </div>
                            <div class="mb-3">
                                <label for="image_source" class="form-label">Procedencia privada de la portada</label>
                                <input
                                    id="image_source"
                                    type="text"
                                    name="image_source"
                                    class="form-control"
                                    value="{{ $article->image_source }}"
                                    maxlength="500"
                                >
                                <div class="form-text">Obligatoria para publicar. Nunca se muestra al público.</div>
                            </div>
                            <div class="form-check">
                                <input
                                    id="image_rights_confirmed"
                                    type="checkbox"
                                    name="image_rights_confirmed"
                                    value="1"
                                    class="form-check-input"
                                >
                                <label for="image_rights_confirmed" class="form-check-label">
                                    Confirmo que ya he verificado los derechos y autorizaciones aplicables a la portada.
                                </label>
                            </div>
                            @if ($article->image_rights_confirmed_at)
                                <div class="form-text">
                                    Última confirmación registrada:
                                    {{ $article->image_rights_confirmed_at->format('d/m/Y H:i') }}
                                    @if ($article->rightsConfirmedBy)
                                        por {{ $article->rightsConfirmedBy->name }}.
                                    @endif
                                    Debes confirmar de nuevo para guardar la noticia como publicada.
                                </div>
                            @endif
                            @if ($article->image_key)
                                <div class="form-check mt-3">
                                    <input
                                        id="remove_image"
                                        type="checkbox"
                                        name="remove_image"
                                        value="1"
                                        class="form-check-input"
                                    >
                                    <label for="remove_image" class="form-check-label">Retirar la portada actual</label>
                                    <div class="form-text">Sólo es posible si la noticia queda como borrador.</div>
                                </div>
                            @endif
                        </div>
                    </div>

                    <div class="card shadow-sm mb-3">
                        <div class="card-header fw-semibold">URL y SEO</div>
                        <div class="card-body">
                            <div class="mb-3">
                                <label for="slug" class="form-label">Slug</label>
                                <input
                                    id="slug"
                                    type="text"
                                    name="slug"
                                    class="form-control"
                                    value="{{ $article->slug }}"
                                    maxlength="255"
                                    required
                                    @readonly(! $article->isSlugEditable())
                                >
                                <div class="form-text">
                                    @if ($article->isSlugEditable())
                                        Minúsculas, números y guiones. Se bloquea al programar o publicar.
                                    @else
                                        Bloqueado desde la primera programación o publicación.
                                    @endif
                                </div>
                            </div>
                            <div class="mb-3">
                                <label for="seo_title" class="form-label">Título SEO (opcional)</label>
                                <input
                                    id="seo_title"
                                    type="text"
                                    name="seo_title"
                                    class="form-control"
                                    value="{{ $article->seo_title }}"
                                    maxlength="255"
                                >
                            </div>
                            <div>
                                <label for="seo_description" class="form-label">Descripción SEO (opcional)</label>
                                <textarea
                                    id="seo_description"
                                    name="seo_description"
                                    rows="3"
                                    class="form-control"
                                    maxlength="500"
                                >{{ $article->seo_description }}</textarea>
                            </div>
                        </div>
                    </div>

                    @include('admin.news-articles._social-card')

                    <div class="alert alert-warning small">
                        Confirmar los derechos de la portada o de una imagen interior no crea un consentimiento: declara
                        que ya has verificado que el Club dispone de derechos y autorizaciones suficientes. La identidad
                        pública deportiva y el avatar privado no autorizan fotografías; las imágenes con personas,
                        especialmente menores, requieren evidencia específica previa.
                    </div>
                </aside>
            </div>
        </form>
    </div>

    <script type="application/json" id="news-document">@json($document)</script>
@endsection
