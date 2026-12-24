@if ($progress !== null)
    @php($stages = ['semifinal' => 'Semifinal', 'final' => 'Final', 'third_place' => 'Tercer y cuarto puesto'])
    @php($outcomes = [
        'pending' => 'Pendiente',
        'pending_report' => 'Reporte pendiente',
        'played' => 'Resultado de partido disputado',
        'walkover' => 'Resolución por retirada',
        'double_withdrawal' => 'Doble retirada. Impedimento para oficializar la Copa.',
    ])
    <ul class="list-group mb-3">
        @foreach ([...$progress['semifinals'], ...array_values($progress['later'])] as $match)
            <li class="list-group-item">
                <strong>{{ $stages[$match['stage']] }}</strong>
                {{ $entries[$match['entry_ids'][0]]['label'] ?? $match['entry_ids'][0] }}
                – {{ $entries[$match['entry_ids'][1]]['label'] ?? $match['entry_ids'][1] }}
                <span class="d-block">{{ $outcomes[$match['outcome']] }}</span>
                @if ($match['winner_entry_id'] !== null)
                    <span class="d-block">Ganador {{ $entries[$match['winner_entry_id']]['label'] ?? $match['winner_entry_id'] }}</span>
                @endif
            </li>
        @endforeach
    </ul>
    @if (!$progress['classification_complete'] && $progress['impediments'] !== [])
        <p class="alert alert-warning" role="status">La clasificación de Copa está incompleta por una doble retirada.</p>
    @endif
    @if ($progress['positions'] !== [])
        <h2 class="h5">Posiciones acreditadas</h2>
        <ul>
            @foreach ($progress['positions'] as $row)
                <li>{{ $row['position'] }}.º {{ $entries[$row['entry_id']]['label'] ?? $row['entry_id'] }} · {{ $outcomes[$row['source']] }}</li>
            @endforeach
        </ul>
    @endif
@endif
