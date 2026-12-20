@extends('admin.layout')

@section('title', 'Resolver incidencia de Liga')

@section('content')
    @php
        $match = $preview['match'];
        $report = $preview['type'] === 'result_report';
        $statusLabels = ['submitted' => 'Enviado', 'validated' => 'Validado', 'conflict' => 'En conflicto'];
    @endphp
    <div class="card page-card">
        <div class="card-body">
            <h1 class="h3">{{ $report ? 'Cerrar reportes como incidencia' : 'Resolver solicitud de reprogramación pendiente' }} · {{ $category->name }}</h1>
            <p>
                <strong>{{ $entries[$match['home_entry_id']]['label'] ?? $match['home_entry_id'] }}</strong>
                – <strong>{{ $entries[$match['away_entry_id']]['label'] ?? $match['away_entry_id'] }}</strong>
                · Estado del partido: {{ $match['status'] }}
            </p>
            @if ($report)
                <p>El cierre conserva los reportes sin cambios y no crea ningún resultado. Tampoco acredita que el partido no se disputara: una retirada posterior seguirá exigiendo sus declaraciones. Si el partido se jugó, registra el resultado por la edición administrativa ordinaria.</p>
                <p>Después del cierre, los jugadores no podrán confirmar ni reutilizar estos reportes.</p>
            @else
                <p>La solicitud se conserva sin cambios y no podrá confirmarse, sobrescribirse ni reutilizarse. El resultado del partido no se modifica. Los cambios de horario posteriores se harán desde la edición administrativa del partido.</p>
            @endif

            @if ($preview['blockers'] !== [])
                <ul class="alert alert-warning" role="alert">
                    @foreach ($preview['blockers'] as $blocker)
                        <li>{{ $blockerMessages[$blocker] ?? $blocker }}</li>
                    @endforeach
                </ul>
            @endif

            <h2 class="h5">Evidencia abierta que se cerrará ({{ count($preview['evidence']) }})</h2>
            <ul>
                @foreach ($preview['evidence'] as $row)
                    <li>
                        {{ $row['side'] === 'home' ? 'Local' : 'Visitante' }} · {{ $players[$row['player_id']] ?? 'Jugador '.$row['player_id'] }}
                        @if ($report)
                            · {{ $row['home_score'] }} – {{ $row['away_score'] }} · {{ $statusLabels[$row['status']] ?? $row['status'] }}
                        @else
                            · Propuesta: {{ \Carbon\CarbonImmutable::parse($row['requested_scheduled_date'])->format('d/m/Y H:i') }} · {{ $venues[$row['requested_venue_id']] ?? 'Pista '.$row['requested_venue_id'] }}
                        @endif
                    </li>
                @endforeach
            </ul>

            @if ($preview['eligible'])
                <form method="POST" action="{{ route('admin.categories.league-incidents.confirm', $category) }}">
                    @csrf
                    <input type="hidden" name="match_id" value="{{ $match['id'] }}">
                    <input type="hidden" name="type" value="{{ $preview['type'] }}">
                    <input type="hidden" name="digest" value="{{ $preview['digest'] }}">
                    @foreach ($preview['open_ids'] as $id)
                        <input type="hidden" name="evidence_ids[]" value="{{ $id }}">
                    @endforeach
                    <div class="mb-3">
                        <label for="incident-reason" class="form-label">Motivo de la resolución</label>
                        <textarea id="incident-reason" name="reason" class="form-control" rows="2" maxlength="2000" required></textarea>
                    </div>
                    <button type="submit" class="btn btn-primary">Confirmar la resolución</button>
                </form>
            @endif
            <a href="{{ route('admin.categories.league-withdrawals.index', $category) }}" class="btn btn-outline-secondary mt-3">Volver a retiradas de Liga</a>
        </div>
    </div>
@endsection
