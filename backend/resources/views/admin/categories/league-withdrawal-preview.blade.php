@extends('admin.layout')

@section('title', 'Previsualización de retirada de Liga')

@section('content')
    @php
        $entry = $entries[$preview['entry_id']] ?? null;
        $blockerLabels = [
            'pending_reschedule' => 'Solicitud de reprogramación pendiente.',
            'unresolved_reports' => 'Reportes de resultado sin resolver en un partido sin resultado.',
            'unresolved_result' => 'Resultado pendiente de confirmación o en revisión.',
            'inconsistent_reschedule' => 'Solicitudes de reprogramación incoherentes.',
            'inconsistent_fixture' => 'Partido con coordenadas incoherentes.',
            'inconsistent_participants' => 'Participantes del partido incoherentes.',
            'inconsistent_withdrawal_evidence' => 'Evidencia de retirada incoherente.',
            'inconsistent_validated_result' => 'Resultado validado incoherente.',
            'inconsistent_incident_resolution' => 'Una resolución de incidencia no coincide con su evidencia.',
            'ambiguous_result' => 'Datos de resultado ambiguos.',
            'ordinary_cancellation' => 'Cancelación ordinaria sin causa de retirada: tras la retirada el partido quedaría protegido y la Liga no podría oficializarse.',
        ];
        $legacy = $preview['legacy_annulled_ids'];
    @endphp
    <div class="card page-card">
        <div class="card-body">
            <h1 class="h3">Previsualizar retirada · {{ $category->name }}</h1>
            <p><strong>{{ $entry['label'] ?? 'Inscripción '.$preview['entry_id'] }}</strong> · Motivo (interno): {{ $reason }}</p>
            @if (count($entry['members'] ?? []) > 1)
                <p>Pareja: {{ implode(' · ', $entry['members']) }}. La retirada afecta a la pareja completa, sin sustitución.
                    @if ($preview['affected_player_id'] !== null && isset($entry['members'][$preview['affected_player_id']]))
                        Integrante que abandona: {{ $entry['members'][$preview['affected_player_id']] }}.
                    @endif
                </p>
            @endif
            <p>Esta previsualización no modifica datos. Si cambia cualquier hecho de la competición, la confirmación se rechazará y tendrás que volver a previsualizar.</p>

            @if ($preview['requires_boundary'])
                <p class="alert alert-warning" role="alert">La categoría no tiene procedencia instrumentada de Liga. Las decisiones E1 y E2 excluyen la adopción legacy: esta retirada no puede registrarse desde el panel.</p>
            @endif

            @if ($preview['blocked'] !== [])
                <h2 class="h5">Bloqueos que deben resolverse</h2>
                <ul>
                    @foreach ($preview['blocked'] as $match)
                        @include('admin.categories._league-withdrawal-match', ['note' => $blockerLabels[$match['reason']] ?? $match['reason']])
                        @if (in_array($match['reason'], ['pending_reschedule', 'unresolved_reports'], true))
                            <form method="POST" action="{{ route('admin.categories.league-incidents.preview', $category) }}" class="mb-3">
                                @csrf
                                <input type="hidden" name="match_id" value="{{ $match['id'] }}">
                                <input type="hidden" name="type" value="{{ $match['reason'] === 'pending_reschedule' ? 'reschedule_request' : 'result_report' }}">
                                <button type="submit" class="btn btn-sm btn-outline-primary">
                                    {{ $match['reason'] === 'pending_reschedule' ? 'Resolver la solicitud pendiente' : 'Cerrar los reportes como incidencia' }}
                                </button>
                            </form>
                        @elseif ($match['reason'] === 'unresolved_result')
                            <p class="mb-3"><a href="{{ route('admin.match-conflicts.index') }}">Resolver el resultado por el recorrido ordinario</a></p>
                        @elseif ($match['reason'] === 'ordinary_cancellation')
                            <p class="mb-3"><a href="{{ route('admin.categories.show', $category) }}#league-match-{{ $match['id'] }}">Devolver el partido a «Programado» o «Aplazado» desde el calendario de Liga</a> y volver a previsualizar: la retirada lo propondrá como no disputado.</p>
                        @endif
                    @endforeach
                </ul>
            @endif

            <h2 class="h5">Resultados genuinos que se conservan</h2>
            @if ($preview['preserved'] === [] && $preview['proposed_legacy_annulled'] === [])
                <p>No hay resultados validados de esta inscripción.</p>
            @else
                <p>Un 10-0 no acredita por sí mismo un resultado artificial. Solo marca un resultado si es una asignación artificial heredada identificada expresamente.</p>
                <form method="POST" action="{{ route('admin.categories.league-withdrawals.preview', $category) }}">
                    @csrf
                    <input type="hidden" name="entry_id" value="{{ $preview['entry_id'] }}">
                    <input type="hidden" name="affected_player_id" value="{{ $preview['affected_player_id'] }}">
                    <input type="hidden" name="reason" value="{{ $reason }}">
                    <ul class="list-unstyled">
                        @foreach (array_merge($preview['preserved'], $preview['proposed_legacy_annulled']) as $match)
                            <li class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" name="legacy_annulled_ids[]" value="{{ $match['id'] }}" id="legacy-{{ $match['id'] }}" @checked(in_array($match['id'], $legacy, true))>
                                <label class="form-check-label" for="legacy-{{ $match['id'] }}">
                                    {{ $entries[$match['home_entry_id']]['label'] ?? $match['home_entry_id'] }} – {{ $entries[$match['away_entry_id']]['label'] ?? $match['away_entry_id'] }}
                                    · {{ $match['home_score'] }} – {{ $match['away_score'] }}
                                    · {{ in_array($match['id'], $legacy, true) ? 'Se anulará como asignación artificial heredada' : 'Se conserva' }}
                                </label>
                            </li>
                        @endforeach
                    </ul>
                    <button type="submit" class="btn btn-sm btn-outline-secondary">Actualizar la previsualización con esta selección</button>
                </form>
            @endif

            <h2 class="h5 mt-3">Partidos propuestos como no disputados por retirada ({{ count($preview['proposed_not_played']) }})</h2>
            @if ($preview['proposed_not_played'] === [])
                <p>No hay partidos pendientes que cerrar.</p>
            @else
                <ul>
                    @foreach ($preview['proposed_not_played'] as $match)
                        @include('admin.categories._league-withdrawal-match', ['note' => $match['verification_notice']])
                    @endforeach
                </ul>
            @endif

            @if ($preview['cancelled'] !== [])
                <h2 class="h5">Cancelaciones existentes que se conservan</h2>
                <ul>
                    @foreach ($preview['cancelled'] as $match)
                        @include('admin.categories._league-withdrawal-match')
                    @endforeach
                </ul>
            @endif

            @if ($preview['eligible'])
                <form method="POST" action="{{ route('admin.categories.league-withdrawals.confirm', $category) }}" class="border-top pt-3">
                    @csrf
                    <input type="hidden" name="entry_id" value="{{ $preview['entry_id'] }}">
                    <input type="hidden" name="affected_player_id" value="{{ $preview['affected_player_id'] }}">
                    <input type="hidden" name="reason" value="{{ $reason }}">
                    <input type="hidden" name="digest" value="{{ $preview['digest'] }}">
                    @foreach ($legacy as $id)
                        <input type="hidden" name="legacy_annulled_ids[]" value="{{ $id }}">
                    @endforeach
                    @foreach ($preview['proposed_not_played'] as $match)
                        <input type="hidden" name="not_played_ids[]" value="{{ $match['id'] }}">
                    @endforeach
                    @if ($preview['proposed_not_played'] === [])
                        <input type="hidden" name="not_played_ids" value="">
                    @endif
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" name="confirm_all_not_played" value="1" id="confirm-all" required>
                        <label class="form-check-label" for="confirm-all">
                            Declaro que ninguno de los {{ count($preview['proposed_not_played']) }} partidos propuestos se disputó. La declaración cubre el conjunto completo.
                        </label>
                    </div>
                    @if ($preview['requires_special_verification'])
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="attest_past_or_undated" value="1" id="attest-special" required>
                            <label class="form-check-label" for="attest-special">
                                Acredito, tras su verificación administrativa especial, que los {{ count($preview['special_verification_match_ids']) }} partidos con fecha pasada o sin fecha tampoco se disputaron.
                            </label>
                        </div>
                    @endif
                    <button class="btn btn-danger" type="submit">Confirmar retirada</button>
                </form>
            @endif
            <a href="{{ route('admin.categories.league-withdrawals.index', $category) }}" class="btn btn-outline-secondary mt-3">Volver a retiradas de Liga</a>
        </div>
    </div>
@endsection
