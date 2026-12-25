@if ($blockers !== [])
    @php($texts = [
        'resolve_pending_report' => 'Valida o rechaza primero el reporte en el recorrido ordinario de resultados. Después, vuelve a previsualizar la retirada.',
        'entry_outside_draw' => 'La inscripción está fuera del cuadro acreditado.',
        'entry_not_eligible' => 'La inscripción no figura en la clasificación oficial disponible.',
        'affected_player_outside_entry' => 'El jugador no pertenece a la inscripción seleccionada.',
        'already_withdrawn' => 'La retirada ya está registrada.',
        'already_renounced' => 'La renuncia ya está registrada.',
        'participation_complete' => 'La participación deportiva ya ha concluido.',
        'no_accredited_draw' => 'La Copa todavía no dispone de un cuadro acreditado.',
        'archived_category' => 'La categoría está archivada.',
        'cup_already_official' => 'La Copa ya tiene un resultado oficial vigente.',
        'cup_official_history' => 'La oficialización anterior cerró la participación de Copa.',
        'cup_draw_constituted' => 'El cuadro ya está constituido.',
        'league_not_official' => 'Oficializa la Liga antes de consultar la clasificación para Copa.',
        'league_source_not_v2' => 'La versión oficial de Liga no dispone de evidencia v2.',
        'league_source_unverifiable' => 'La evidencia oficial de Liga no se ha podido verificar.',
        'league_source_live_mismatch' => 'La evidencia oficial de Liga no coincide con la categoría actual.',
    ])
    <ul class="alert alert-warning mb-3">
        @foreach ($blockers as $blocker)
            <li>{{ $texts[$blocker] ?? $blocker }}</li>
        @endforeach
    </ul>
@endif
