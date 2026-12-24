@extends('admin.layout')

@section('title', 'Retiradas de Liga')

@section('content')
    <div class="card page-card">
        <div class="card-body">
            <h1 class="h3">Retiradas de Liga · {{ $category->name }}</h1>
            <p>La retirada es irrevocable y afecta a la inscripción completa: en dobles, a la pareja entera, sin sustitución.</p>
            <p>Los resultados genuinos se conservan. Los partidos pendientes se proponen como no disputados por retirada, sin marcador.</p>
            @foreach (['error' => 'danger', 'success' => 'success'] as $key => $style)
                @if (session($key))
                    <p class="alert alert-{{ $style }}" role="status">{{ session($key) }}</p>
                @endif
            @endforeach
            @if ($errors->any())
                <ul class="alert alert-danger" role="alert">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            @endif
            @if ($category->archived_at)
                <p class="alert alert-warning" role="status">La categoría está archivada. Reactívala antes de registrar retiradas.</p>
            @elseif (! $hasLeague)
                <p class="alert alert-secondary" role="status">La categoría todavía no tiene calendario de Liga.</p>
            @elseif ($hasCup)
                <p class="alert alert-secondary" role="status">Con Copa generada, las retiradas se gestionan desde Participación en Copa.</p>
            @endif

            @foreach ($entries as $id => $entry)
                @php($record = $records[$id] ?? null)
                <section class="border-top py-3">
                    <h2 class="h5">
                        {{ $entry['label'] }}
                        @if ($entry['status'] === 'withdrawn')
                            <span class="badge text-bg-secondary">Retirado</span>
                        @endif
                    </h2>
                    @if (count($entry['members']) > 1)
                        <p class="mb-2">Pareja: {{ implode(' · ', $entry['members']) }}</p>
                    @endif
                    @if ($record)
                        <p class="mb-0">
                            Registrada el {{ $record->withdrawn_at }} por {{ trim(($record->actor_name ?? '').' '.($record->actor_lastname ?? '')) ?: 'administrador' }}.
                            @if ($record->affected_player_id && isset($entry['members'][$record->affected_player_id]))
                                Integrante que abandonó: {{ $entry['members'][$record->affected_player_id] }}.
                            @endif
                        </p>
                        <p class="mb-0">Motivo (interno): {{ $record->reason }}</p>
                    @elseif ($entry['status'] === 'approved' && ! $category->archived_at && $hasLeague && ! $hasCup)
                        <form method="POST" action="{{ route('admin.categories.league-withdrawals.preview', $category) }}">
                            @csrf
                            <input type="hidden" name="entry_id" value="{{ $id }}">
                            @if (count($entry['members']) > 1)
                                <div class="mb-3">
                                    <label for="league-member-{{ $id }}" class="form-label">Integrante que abandona</label>
                                    <select name="affected_player_id" id="league-member-{{ $id }}" class="form-select">
                                        <option value="">Sin determinar (la retirada afecta a la pareja completa)</option>
                                        @foreach ($entry['members'] as $playerId => $name)
                                            <option value="{{ $playerId }}">{{ $name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            @endif
                            <div class="mb-3">
                                <label for="league-reason-{{ $id }}" class="form-label">Motivo</label>
                                <textarea id="league-reason-{{ $id }}" name="reason" class="form-control" rows="2" maxlength="2000" required>{{ old('entry_id') == $id ? old('reason') : '' }}</textarea>
                            </div>
                            <button type="submit" class="btn btn-primary">Previsualizar retirada</button>
                        </form>
                    @endif
                </section>
            @endforeach
            <a href="{{ route('admin.categories.show', $category) }}" class="btn btn-outline-secondary">Volver a la categoría</a>
        </div>
    </div>
@endsection
