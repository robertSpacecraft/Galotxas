@extends('admin.layout')

@section('title', $preview['action'] === 'archived' ? 'Archivar categoría' : 'Reactivar categoría')

@section('content')
    @php($archiving = $preview['action'] === 'archived')
    <div class="card page-card">
        <div class="card-body">
            <h1 class="h3">{{ $archiving ? 'Archivar' : 'Reactivar' }} {{ $category->name }}</h1>
            <p>Se conservan los resultados, las versiones oficiales y la historia de la categoría.</p>
            @if ($archiving && $preview['deletable'])
                <p>El borrado ordinario está disponible con la evidencia actual. Tras archivar, la historia de archivo impedirá el borrado aunque se reactive la categoría.</p>
            @elseif ($archiving)
                <p>El evento de archivo se conservará y protegerá la categoría frente al borrado físico.</p>
            @endif

            @if (session('error'))
                <p class="alert alert-danger" role="alert">{{ session('error') }}</p>
            @endif
            @if ($errors->any())
                <ul class="alert alert-danger" role="alert">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            @endif

            @if ($preview['blockers'])
                <h2 class="h5">Impedimentos</h2>
                <ul class="alert alert-warning">
                    @foreach ($preview['blockers'] as $blocker)
                        <li>{{ $blocker }}</li>
                    @endforeach
                </ul>
            @endif

            @if ($archiving && $preview['releases'])
                <h2 class="h5">Partidos que se aplazarán</h2>
                <p>Estos partidos pasarán a aplazados. Su fecha y pista quedarán en la historia, junto con la revisión.</p>
                <ul>
                    @foreach ($preview['releases'] as $match)
                        <li>Partido {{ $match['id'] }} · {{ $match['date'] }} · {{ $match['occupies'] ? 'pista '.$match['venue_id'].' (se libera)' : 'sin reserva' }}</li>
                    @endforeach
                </ul>
            @elseif ($archiving)
                <p>No hay reservas que puedan liberarse en esta previsualización.</p>
            @else
                <p>La reactivación no restablece partidos, fechas ni reservas.</p>
            @endif

            @if ($preview['blockers'] === [])
                <form method="POST" action="{{ route('admin.categories.archive.confirm', [$category, $preview['action']]) }}">
                    @csrf
                    <input type="hidden" name="digest" value="{{ $preview['digest'] }}">
                    <div class="mb-3">
                        <label for="archive-reason" class="form-label">Motivo</label>
                        <textarea id="archive-reason" name="reason" class="form-control" rows="3" maxlength="1000" required>{{ old('reason') }}</textarea>
                    </div>
                    <button class="btn btn-primary" type="submit">{{ $archiving ? 'Confirmar archivo' : 'Confirmar reactivación' }}</button>
                    <a href="{{ route('admin.categories.show', $category) }}" class="btn btn-outline-secondary">Cancelar</a>
                </form>
            @else
                <a href="{{ route('admin.categories.show', $category) }}" class="btn btn-outline-secondary">Volver a la categoría</a>
            @endif
        </div>
    </div>
@endsection
