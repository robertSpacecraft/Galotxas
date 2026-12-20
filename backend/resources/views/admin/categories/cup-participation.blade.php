@extends('admin.layout')

@section('title', 'Participación en Copa')

@section('content')
    <div class="card page-card">
        <div class="card-body">
            <h1 class="h3">Participación en Copa · {{ $category->name }}</h1>
            @if ($renunciation)
                <p>* Las renuncias anteriores a generar Copa son irrevocables. Su plaza será ocupada por el siguiente participante disponible según la clasificación oficial de Liga.</p>
            @else
                <p>La retirada es irrevocable.</p>
            @endif
            <p>* Las retiradas de Copa no afectan a la clasificación oficial de Liga. Los partidos pendientes se resolverán conforme a las reglas de retirada de Copa, sin asignar marcadores ficticios.</p>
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
            @include('admin.categories._cup-participation-blockers', ['blockers' => $state['blockers']])
            @include('admin.categories._cup-progress', ['progress' => $state['progress'] ?? null])

            @if (!empty($state['withdrawals']))
                <h2 class="h5">Retiradas registradas</h2>
                <ul>
                    @foreach ($state['withdrawals'] as $row)
                        <li>
                            <strong>{{ $entries[$row['category_entry_id']]['label'] ?? $row['category_entry_id'] }}</strong>
                            · {{ $row['actor_name_snapshot'] }} · {{ $row['withdrawn_at'] }}
                            <span class="d-block">{{ $row['reason'] }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($renunciation)
                <p>{{ $state['available'] }} participantes disponibles según la clasificación oficial.</p>
            @endif
            @foreach ($state['participants'] as $candidate)
                @php($id = $renunciation ? $candidate['id'] : $candidate['participant']['id'])
                @php($blockers = $renunciation ? (in_array($id, $state['renounced_entry_ids'], true) ? ['already_renounced'] : []) : $candidate['blockers'])
                <section class="border-top py-3">
                    <h2 class="h5">{{ $entries[$id]['label'] ?? $id }}</h2>
                    @include('admin.categories._cup-participation-blockers')
                    @if ($blockers === [] && $state['blockers'] === [])
                        <form method="POST" action="{{ route('admin.categories.cup-participation.preview', $category) }}">
                            @csrf
                            <input type="hidden" name="entry_id" value="{{ $id }}">
                            <input type="hidden" name="operation" value="{{ $renunciation ? 'renunciation' : 'withdrawal' }}">
                            @if (count($entries[$id]['members'] ?? []) > 1)
                                <div class="mb-3">
                                    <label for="cup-member-{{ $id }}" class="form-label">Integrante afectado</label>
                                    <select name="affected_player_id" id="cup-member-{{ $id }}" class="form-select">
                                        <option value="">Pareja completa</option>
                                        @foreach ($entries[$id]['members'] as $playerId => $name)
                                            <option value="{{ $playerId }}">{{ $name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            @endif
                            <div class="mb-3">
                                <label for="cup-reason-{{ $id }}" class="form-label">Motivo</label>
                                <textarea id="cup-reason-{{ $id }}" name="reason" class="form-control" rows="2" maxlength="2000" required>{{ old('entry_id') == $id ? old('reason') : '' }}</textarea>
                            </div>
                            <button type="submit" class="btn btn-primary">Previsualizar {{ $renunciation ? 'renuncia' : 'retirada' }}</button>
                        </form>
                    @endif
                </section>
            @endforeach
            <a href="{{ route('admin.categories.show', $category) }}" class="btn btn-outline-secondary">Volver a la categoría</a>
        </div>
    </div>
@endsection
