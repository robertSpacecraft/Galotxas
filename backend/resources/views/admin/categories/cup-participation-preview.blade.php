@extends('admin.layout')

@section('title', 'Previsualización de participación en Copa')

@section('content')
    <div class="card page-card">
        <div class="card-body">
            @php($renunciation = $operation === 'renunciation')
            @php($entry = $entries[$preview['entry_id']] ?? null)
            <h1 class="h3">{{ $renunciation ? 'Previsualizar renuncia' : 'Previsualizar retirada' }} · {{ $category->name }}</h1>
            <p>{{ $entry['label'] ?? 'Inscripción '.$preview['entry_id'] }} · {{ $reason }}</p>
            @if ($preview['affected_player_id'] !== null && isset($entry['members'][$preview['affected_player_id']]))
                <p>Integrante afectado {{ $entry['members'][$preview['affected_player_id']] }}. La operación afecta a la pareja completa.</p>
            @endif
            @include('admin.categories._cup-participation-blockers', ['blockers' => $preview['blockers']])

            @if ($renunciation && $preview['eligible'])
                <p>La renuncia es irrevocable. Quedarán {{ $preview['available_after'] }} participantes disponibles.</p>
                @if ($preview['cup_possible_after'])
                    <h2 class="h5">Clasificados tras la renuncia</h2>
                    <ol>
                        @foreach ($preview['selection_after'] as $slot)
                            <li>{{ $entries[$slot['entry_id']]['label'] ?? $slot['entry_id'] }}</li>
                        @endforeach
                    </ol>
                @else
                    <p class="alert alert-warning" role="status">Con menos de cuatro participantes disponibles no se podrá generar la Copa.</p>
                @endif
            @elseif (!$renunciation && $preview['after'] !== null)
                @php($stage = $preview['withdrawal']['effective_stage'])
                @php($stageNames = ['semifinal' => 'Semifinal', 'final' => 'Final', 'third_place' => 'Tercer y cuarto puesto'])
                <p>Fase afectada · {{ $stageNames[$stage] }}</p>
                @if ($stage === 'semifinal')
                    <p>La inscripción retirada pierde el derecho a disputar el tercer y cuarto puesto.</p>
                @elseif (!isset($preview['after']['later'][$stage]) || $preview['after']['later'][$stage]['match_id'] === null)
                    <p>La retirada quedará vinculada a esta fase cuando se constituya el enfrentamiento correspondiente.</p>
                @endif
                <p>Los partidos genuinamente validados conservan su resultado. Las resoluciones por retirada carecen de marcador.</p>
                @include('admin.categories._cup-progress', ['progress' => $preview['after']])
            @endif
            @if ($preview['eligible'])
                <form method="POST" action="{{ route('admin.categories.cup-participation.confirm', $category) }}" class="d-inline">
                    @csrf
                    <input type="hidden" name="operation" value="{{ $operation }}">
                    <input type="hidden" name="entry_id" value="{{ $preview['entry_id'] }}">
                    <input type="hidden" name="affected_player_id" value="{{ $preview['affected_player_id'] }}">
                    <input type="hidden" name="reason" value="{{ $reason }}">
                    <input type="hidden" name="digest" value="{{ $preview['digest'] }}">
                    <button class="btn btn-primary" type="submit">{{ $renunciation ? 'Confirmar renuncia' : 'Confirmar retirada' }}</button>
                </form>
            @endif
            <a href="{{ route('admin.categories.cup-participation.index', $category) }}" class="btn btn-outline-secondary">Volver a participación en Copa</a>
        </div>
    </div>
@endsection
