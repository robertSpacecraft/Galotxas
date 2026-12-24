<?php

/**
 * Ensayo de la guía manual de G0.5c.4 con datos sintéticos. Lo añade
 * test-acceptance-db.py a acceptance-scenario.php; la herramienta real no lo usa.
 * Cada paso se envía a la misma ruta que usa el botón del panel.
 */
function walkthrough(array $input): array
{
    $ids = $input['scenario'];
    $admin = administrator($input['admin']);
    ['singles' => $singles, 'doubles' => $doubles, 'archive' => $archive, 'sister' => $sister] = $ids['categories'];
    $steps = [];
    $step = function (string $label, bool $accepted, array $result) use (&$steps): void {
        $done = $result['success'] !== null && $result['error'] === null;
        // Un aviso técnico no acredita un rechazo de dominio.
        $domain = $result['error'] !== null && ! str_contains($result['error'], 'revisión técnica');
        $steps[] = [$label, $result['status'] < 500 && $done === $accepted && ($accepted || $domain), $result['error'] ?? $result['success'] ?? (string) $result['status']];
    };
    $post = fn (string $route, array|int $parameters, array $data = []): array => send($admin, 'POST', $route, $parameters, $data);
    $delete = fn (string $route, int $id): array => send($admin, 'DELETE', $route, $id);
    $preview = fn (string $route, int $category, array $data): array => $post($route, $category, $data)['response']->original->getData()['preview'];
    $incident = function (int $match, string $type) use ($post, $preview, $singles): array {
        $data = ['match_id' => $match, 'type' => $type];
        $shown = $preview('admin.categories.league-incidents.preview', $singles, $data);

        return $post('admin.categories.league-incidents.confirm', $singles, $data + ['reason' => 'Prueba', 'digest' => $shown['digest'],
            'evidence_ids' => array_column($shown['evidence'], 'id')]);
    };
    $withdraw = function (int $category, int $entry, ?int $player) use ($post, $preview): array {
        $data = ['entry_id' => $entry, 'affected_player_id' => $player, 'reason' => 'Prueba'];
        $shown = $preview('admin.categories.league-withdrawals.preview', $category, $data);

        return $post('admin.categories.league-withdrawals.confirm', $category, $data + ['digest' => $shown['digest'],
            'confirm_all_not_played' => 1, 'not_played_ids' => array_column($shown['proposed_not_played'], 'id')]);
    };
    $cup = function (string $operation, int $entry) use ($post, $preview, $singles): array {
        $data = ['operation' => $operation, 'entry_id' => $entry, 'reason' => 'Prueba'];

        return $post('admin.categories.cup-participation.confirm', $singles, $data
            + ['digest' => $preview('admin.categories.cup-participation.preview', $singles, $data)['digest']]);
    };
    $reopen = function (int $category, string $part) use ($post): array {
        $current = DB::table('category_official_results')->where('category_id', $category)->where('competition_part', $part)->where('status', 'official')->value('id');

        return $post('admin.categories.official-results.reopen', [$category, $current], ['reason' => 'Prueba']);
    };
    $archiving = function (string $action) use ($admin, $post, $archive): array {
        $shown = send($admin, 'GET', 'admin.categories.archive.preview', [$archive, $action])['response']->original->getData()['preview'];

        return $post('admin.categories.archive.confirm', [$archive, $action], ['reason' => 'Prueba', 'digest' => $shown['digest']]);
    };
    $officialize = fn (int $category, string $part): array => $post("admin.categories.official-results.{$part}.officialize", $category);
    $stage = fn (string $stage): array => GameMatch::query()->whereHas('round', fn ($query) => $query->where('category_id', $singles)->where('stage', $stage))->orderBy('id')->get()->all();
    $cupGame = fn (GameMatch $match): array => editMatch($admin, $match->id, 'validated', 10, 6);

    $step('1 alta tardia rechazada', false, $post('admin.categories.registrations.store', $singles, ['player_id' => $ids['players'][7]]));
    $step('1 regenerar Liga con resultados rechazado (D07)', false, $post('admin.championships.generate-league', $ids['championships']['singles']));

    $step('2 oficializar con incidencias rechazado', false, $officialize($singles, 'league'));
    $step('2 retirada con incidencias rechazada', false, $withdraw($singles, $ids['entries'][0], null));
    $step('2 incidencia de reprogramacion resuelta', true, $incident($ids['pending'][0], 'reschedule_request'));
    $step('2 incidencia de reporte resuelta', true, $incident($ids['pending'][1], 'result_report'));

    $step('3 retirada individual', true, $withdraw($singles, $ids['entries'][0], null));
    $data = ['entry_id' => $ids['pairs'][0], 'affected_player_id' => $ids['players'][1], 'reason' => 'Prueba'];
    $stale = $preview('admin.categories.league-withdrawals.preview', $doubles, $data);
    $pending = array_column($stale['proposed_not_played'], 'id');
    $step('3 partido aplazado tras previsualizar', true, editMatch($admin, $pending[0], 'postponed'));
    $step('3 previsualizacion caducada rechazada', false, $post('admin.categories.league-withdrawals.confirm', $doubles,
        $data + ['digest' => $stale['digest'], 'confirm_all_not_played' => 1, 'not_played_ids' => $pending]));
    $step('3 retirada de pareja por una integrante', true, $withdraw($doubles, $ids['pairs'][0], $ids['players'][1]));

    $step('4 Copa sin Liga oficial rechazada', false, $post('admin.categories.generate-cup', $singles));
    $step('4 Liga de dobles v1', true, $officialize($doubles, 'league'));
    $step('4 reapertura sin motivo rechazada', false, $post('admin.categories.official-results.reopen',
        [$doubles, DB::table('category_official_results')->where('category_id', $doubles)->value('id')], ['reason' => '']));
    $step('4 reapertura de dobles', true, $reopen($doubles, 'league'));
    $step('4 Liga de dobles v2', true, $officialize($doubles, 'league'));
    $step('4 Copa con dos parejas rechazada', false, $post('admin.categories.generate-cup', $doubles));
    $step('4 Liga individual v1', true, $officialize($singles, 'league'));

    // El recorrido corregido omite la renuncia y la registra tras la tercera generación.
    $corrected = $input['corrected'] ?? false;
    if (! $corrected) {
        $step('5 renuncia de Copa', true, $cup('renunciation', $ids['entries'][1]));
    }
    $step('5 Copa generada', true, $post('admin.categories.generate-cup', $singles));
    $step('5 Copa regenerada (D08)', true, $post('admin.categories.generate-cup', $singles));
    $step('5 Copa eliminada (D09)', true, $delete('admin.categories.delete-cup', $singles));
    $step('5 Copa generada de nuevo', true, $post('admin.categories.generate-cup', $singles));
    $step('5 reabrir Liga con Copa rechazado', false, $reopen($singles, 'league'));
    if ($corrected) {
        $step('5 renuncia con cuadro rechazada', false, $post('admin.categories.cup-participation.confirm', $singles,
            ['operation' => 'renunciation', 'entry_id' => $ids['entries'][1], 'reason' => 'Prueba', 'digest' => str_repeat('0', 64)]));
        $step('5 cuadro sin renuncia eliminado', true, $delete('admin.categories.delete-cup', $singles));
        $step('5 renuncia de Copa', true, $cup('renunciation', $ids['entries'][1]));
        $step('5 Copa generada por cuarta vez', true, $post('admin.categories.generate-cup', $singles));
    }
    foreach ($stage('semifinal') as $match) {
        $step('5 semifinal jugada', true, $cupGame($match));
    }
    $step('5 regenerar Copa con historia rechazado (D08)', false, $post('admin.categories.generate-cup', $singles));
    $step('5 eliminar Copa con historia rechazado (D09)', false, $delete('admin.categories.delete-cup', $singles));
    $step('5 finales generadas', true, $post('admin.categories.generate-finals', $singles));
    $step('5 finales intactas regeneradas (D10)', true, $post('admin.categories.generate-finals', $singles));
    $step('5 oficializar Copa sin final rechazado', false, $officialize($singles, 'cup'));
    $step('5 final jugada', true, $cupGame($stage('final')[0]));
    $step('5 regenerar finales con historia rechazado (D10)', false, $post('admin.categories.generate-finals', $singles));
    $step('5 retirada de Copa en el tercer puesto', true, $cup('withdrawal', $stage('third_place')[0]->home_entry_id));
    $step('5 regenerar finales protegidas por la retirada rechazado (D10)', false, $post('admin.categories.generate-finals', $singles));
    $step('5 Copa v1', true, $officialize($singles, 'cup'));
    $step('5 reapertura de Copa', true, $reopen($singles, 'cup'));
    $step('5 Copa v2', true, $officialize($singles, 'cup'));

    $step('6 calendario intacto regenerado (D07)', true, $post('admin.championships.generate-league', $ids['championships']['archive']));
    $step('6 archivo', true, $archiving('archived'));
    $step('6 alta en categoria archivada rechazada', false, $post('admin.categories.registrations.store', $archive, ['player_id' => $ids['players'][3]]));
    $step('6 hermana regenerada con la otra archivada (D07)', true, $post('admin.championships.generate-league', $ids['championships']['archive']));
    $step('6 reactivacion', true, $archiving('reactivated'));
    $step('6 regenerar con historia de archivo rechazado (D07)', false, $post('admin.championships.generate-league', $ids['championships']['archive']));

    $step('7 borrar categoria con historia rechazado (D01)', false, $delete('admin.categories.destroy', $singles));
    $step('7 borrar campeonato con historia rechazado (D03)', false, $delete('admin.championships.destroy', $ids['championships']['singles']));
    $step('7 borrar temporada con historia rechazado (D05)', false, $delete('admin.seasons.destroy', $ids['season']));
    $step('7 borrar categoria vacia (D01)', true, $delete('admin.categories.destroy', $ids['categories']['empty']));
    $step('7 borrar campeonato vacio (D03)', true, $delete('admin.championships.destroy', $ids['championships']['empty']));
    $step('7 borrar temporada vacia (D05)', true, $delete('admin.seasons.destroy', $ids['empty_season']));

    return $steps;
}

/** Historias de cuadros que la evidencia debe rechazar, derivadas de una admitida. */
function drawCases(array $input): array
{
    $draws = drawPayloads($input['scenario']['categories']['singles']);
    $with = end($draws);
    $without = ['renunciations' => []] + $with;
    $sequence = fn (array $payloads): array => array_map(fn (array $payload, int $index): array => ['draw_sequence' => $index + 1] + $payload,
        $payloads, array_keys($payloads));
    $other = $with;
    $other['renunciations'][0]['entry_id'] = $with['classification'][1]['entry_id'];
    $selected = $with;
    $selected['selection'][0]['entry_id'] = $with['renunciations'][0]['entry_id'];
    $position = $with;
    $position['renunciations'][0]['league_position'] = 2;
    $gap = $sequence([$with, $with, $with]);
    $gap[2]['draw_sequence'] = 4;
    $cases = ['sin cuadros' => [], 'dos cuadros' => $sequence([$with, $with]), 'tres sin renuncia' => $sequence([$without, $without, $without]),
        'tres con renuncia tardia' => $sequence([$without, $without, $with]), 'cuatro con renuncia' => $sequence([$with, $with, $with, $with]),
        'cuatro sin renuncia' => $sequence([$without, $without, $without, $without]), 'renuncia desde el tercero' => $sequence([$without, $without, $with, $with]),
        'cinco cuadros' => $sequence([$without, $without, $without, $without, $with]), 'secuencia con salto' => $gap,
        'renuncia de otra clasificada' => $sequence([$without, $without, $without, $other]), 'posicion distinta' => $sequence([$without, $without, $without, $position]),
        'renunciante seleccionada' => $sequence([$without, $without, $without, $selected])];

    return ['admitidas' => array_map(acceptedDraws(...), ['prevista' => $sequence([$with, $with, $with]), 'corregida' => $sequence([$without, $without, $without, $with]), 'real' => $draws]),
        'rechazadas' => array_map(acceptedDraws(...), $cases)];
}
