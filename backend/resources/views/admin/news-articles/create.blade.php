@extends('admin.layout')

@section('content')
    <div class="container-fluid px-0">
        <div class="d-flex justify-content-between align-items-center gap-3 mb-4">
            <div>
                <h1 class="mb-2">Crear noticia</h1>
                <p class="text-secondary mb-0">
                    Se guardará como borrador y se abrirá el editor para añadir el contenido, la portada y la publicación.
                </p>
            </div>
            <a href="{{ route('admin.news-articles.index') }}" class="btn btn-outline-secondary">Volver</a>
        </div>

        <div class="card shadow-sm">
            <div class="card-body">
                <form method="POST" action="{{ route('admin.news-articles.store') }}">
                    @csrf
                    <div class="mb-3">
                        <label for="title" class="form-label">Título</label>
                        <input
                            id="title"
                            type="text"
                            name="title"
                            class="form-control @error('title') is-invalid @enderror"
                            value="{{ old('title') }}"
                            maxlength="255"
                            required
                        >
                        @error('title')
                        <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                    <div class="mb-3">
                        <label for="excerpt" class="form-label">Resumen</label>
                        <textarea
                            id="excerpt"
                            name="excerpt"
                            rows="3"
                            class="form-control @error('excerpt') is-invalid @enderror"
                            maxlength="500"
                            required
                        >{{ old('excerpt') }}</textarea>
                        <div class="form-text">
                            Se muestra en la portada y en el listado. Podrás cambiarlo después.
                        </div>
                        @error('excerpt')
                        <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary">Crear borrador</button>
                        <a href="{{ route('admin.news-articles.index') }}" class="btn btn-outline-secondary">Cancelar</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection
