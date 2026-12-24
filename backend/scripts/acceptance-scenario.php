<?php

/**
 * Escenario sintético de la aceptación de retiradas. En local lo envía
 * acceptance-db.py por la entrada estándar. En staging lo ejecuta el operador en
 * el contenedor de la aplicación (docs/27). Cualquier otro destino se rechaza.
 *
 * `official-v1` se ejecuta con el código ANTERIOR a las migraciones: crea el
 * histórico oficial que después debe seguir siendo reproducible.
 * `prepare` crea la competición enviando peticiones a las rutas administrativas
 * y usando los servicios de jugador: la procedencia, las revisiones y los
 * manifests los escriben los mecanismos ordinarios. Aquí no se insertan filas.
 * `deletions` acredita D02, D04 y D06 en las rutas de la API.
 * `evidence` solo lee y devuelve comprobaciones sin nombres ni valores.
 */

use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Championship;
use App\Models\GameMatch;
use App\Models\Season;
use App\Models\User;
use App\Services\ChampionshipRegistrationRequestService;
use App\Services\CupCompetition\CupDrawReader;
use App\Services\CupCompetition\VerifyCupOfficialResult;
use App\Services\LeagueCompetition\LeagueOfficialSourceV2;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use App\Services\MatchRescheduleRequestService;
use App\Services\MatchResultReportService;
use App\Services\MatchWritePrecondition;
use App\Services\Ranking\BuildCategoryRankingService;
use App\Services\Ranking\BuildChampionshipRankingService;
use App\Services\Ranking\BuildSeasonRankingService;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/** Envía una petición del panel por el kernel completo: ruta, permisos, validación y controlador. */
function send(User $admin, string $method, string $route, array|int $parameters = [], array $data = []): array
{
    Auth::forgetGuards();
    Auth::guard('web')->setUser($admin);
    $request = Request::create(route($route, $parameters), $method, $data);
    $response = app(Kernel::class)->handle($request);
    $session = $request->hasSession() ? $request->session() : null;
    $errors = $session?->get('errors')?->all() ?? [];

    return ['status' => $response->getStatusCode(), 'success' => $session?->get('success'),
        'error' => $session?->get('error') ?? ($errors === [] ? null : implode(' ', $errors)), 'response' => $response];
}

function accepted(User $admin, string $step, string $method, string $route, array|int $parameters = [], array $data = []): void
{
    $result = send($admin, $method, $route, $parameters, $data);
    if ($result['success'] === null || $result['error'] !== null) {
        throw new RuntimeException("Paso rechazado: {$step} ({$result['status']}) ".$result['error']);
    }
}

function administrator(string $email): User
{
    return User::query()->where('email', $email)->where('role', UserRole::ADMIN->value)->where('active', true)->sole();
}

function editMatch(User $admin, int $id, string $status, ?int $home = null, ?int $away = null): array
{
    $match = GameMatch::query()->with('round')->findOrFail($id);

    // El código anterior a las migraciones no tiene precondición de escritura.
    $precondition = class_exists(MatchWritePrecondition::class)
        ? ['write_precondition' => app(MatchWritePrecondition::class)->form($id)->writePrecondition] : [];

    return send($admin, 'PATCH', 'admin.categories.matches.update', [$match->round->category_id, $id], $precondition + [
        'scheduled_date' => $match->scheduled_date->format('Y-m-d'), 'scheduled_time' => $match->scheduled_date->format('H:i'),
        'venue_id' => $match->venue_id, 'status' => $status, 'home_score' => $home, 'away_score' => $away,
    ]);
}

/** Gana la inscripción más antigua. */
function play(User $admin, GameMatch $match, int $target): void
{
    $home = $match->home_entry_id < $match->away_entry_id;
    $result = editMatch($admin, $match->id, 'validated', $home ? $target : 6, $home ? 6 : $target);
    if ($result['success'] === null) {
        throw new RuntimeException('Resultado rechazado: '.$result['error']);
    }
}

function leagueMatches(int $category): Collection
{
    return GameMatch::query()->whereHas('round', fn ($query) => $query->where('category_id', $category)->where('type', 'league'))->orderBy('id')->get();
}

/** Cada intento usa su propio prefijo: un intento incompleto no se reutiliza ni se borra. */
function nextRun(string $marker): int
{
    $run = 1;
    while (Season::query()->where('name', 'like', $marker.$run.']%')->exists()) {
        $run++;
    }

    return $run;
}

/** Los calendarios usan las pistas 2 a 5. Las que falten se crean; las existentes no se modifican. */
function createCourts(User $admin, string $prefix): void
{
    foreach (array_diff([2, 3, 4, 5], DB::table('venues')->pluck('court_number')->all()) as $court) {
        accepted($admin, 'pista', 'POST', 'admin.venues.store', [], ['name' => $prefix.'Pista '.$court, 'court_number' => $court]);
    }
}

/** Planificada: solo puede haber una temporada activa y la histórica no se toca. */
function createSeason(User $admin, string $name): int
{
    accepted($admin, 'temporada', 'POST', 'admin.seasons.store', [], ['name' => $name, 'status' => 'planned', 'is_public' => 1]);

    return Season::query()->where('name', $name)->sole()->id;
}

function createChampionship(User $admin, int $season, string $name, string $type, int $week): int
{
    accepted($admin, 'campeonato', 'POST', 'admin.championships.store', $season, [
        'season_id' => $season, 'name' => $name, 'type' => $type, 'status' => 'active', 'is_public' => 1, 'registration_status' => 'open',
        'start_date' => today()->addWeeks($week)->toDateString(), 'end_date' => today()->addWeeks($week + 10)->toDateString()]);

    return Championship::query()->where('name', $name)->sole()->id;
}

function createCategory(User $admin, int $championship, string $name): int
{
    accepted($admin, 'categoria', 'POST', 'admin.categories.store', $championship, ['name' => $name, 'level' => 3,
        'gender' => 'female', 'age_group' => 'open', 'status' => 'active', 'is_public' => 1]);

    return Category::query()->where('championship_id', $championship)->where('name', $name)->sole()->id;
}

/** @return array{array<int, User>, array<int, int>} usuarias y sus jugadoras, desde 1 */
function createPlayers(User $admin, array $input, int $run, int $total): array
{
    $code = trim($input['marker'], '[-');
    $players = $users = [];
    for ($number = 1; $number <= $total; $number++) {
        $email = "jugadora{$number}.r{$run}@{$input['domain']}";
        accepted($admin, 'usuario', 'POST', 'admin.users.store', [], ['name' => 'Jugadora '.$number, 'lastname' => 'Prueba '.$code, 'email' => $email,
            'password' => $input['password'], 'password_confirmation' => $input['password'], 'role' => UserRole::USER->value, 'active' => 1]);
        $user = User::query()->where('email', $email)->sole();
        accepted($admin, 'jugador', 'POST', 'admin.players.store', [], ['user_id' => $user->id, 'nickname' => "{$code}{$run} J{$number}",
            'dni' => sprintf('%s%d-%d', $code, $run, $number), 'birth_date' => '1990-01-01', 'gender' => 'female', 'level' => 3, 'active' => 1]);
        $users[$number] = $user->fresh();
        $players[$number] = $users[$number]->player->id;
    }

    return [$users, $players];
}

/** Solicitud de la jugadora y aprobación del panel. */
function enrol(User $admin, int $championship, User $user): void
{
    $target = Championship::query()->findOrFail($championship);
    $request = app(ChampionshipRegistrationRequestService::class)->submit($target, $user);
    accepted($admin, 'solicitud', 'POST', 'admin.championships.registration-requests.approve', [$target->id, $request->id]);
}

/**
 * Histórico oficial v1 de staging: Individual y Dobles con Liga y Copa
 * oficiales, creados y oficializados por el panel del código desplegado.
 */
function prepareOfficialV1(array $input): array
{
    if (Schema::hasTable('category_entry_withdrawals') || class_exists(MatchWritePrecondition::class)) {
        throw new RuntimeException('El histórico v1 solo puede crearse con el código y el esquema anteriores a las migraciones.');
    }
    $admin = administrator($input['admin']);
    $run = nextRun($input['marker']);
    $prefix = $input['marker'].$run.'] ';
    createCourts($admin, $prefix);
    $ids = ['run' => $run, 'season' => createSeason($admin, $prefix.'Histórico oficial'), 'categories' => []];
    [$users, $players] = createPlayers($admin, $input, $run, 8);

    foreach (['singles' => [10, 4, 52], 'doubles' => [12, 8, 66]] as $type => [$target, $total, $week]) {
        $championship = createChampionship($admin, $ids['season'], $prefix.$type, $type, $week);
        $category = $ids['categories'][$type] = createCategory($admin, $championship, $prefix.$type);
        for ($number = 1; $number <= $total; $number++) {
            enrol($admin, $championship, $users[$number]);
            accepted($admin, 'inscripcion', 'POST', 'admin.categories.registrations.store', $category, ['player_id' => $players[$number]]);
        }
        for ($pair = 1; $type === 'doubles' && $pair <= 4; $pair++) {
            accepted($admin, 'pareja', 'POST', 'admin.categories.teams.store', $category, ['name' => $prefix.'Pareja '.$pair,
                'front_player_id' => $players[2 * $pair - 1], 'back_player_id' => $players[2 * $pair]]);
        }
        accepted($admin, 'calendario de Liga', 'POST', 'admin.championships.generate-league', $championship);
        foreach (leagueMatches($category) as $match) {
            play($admin, $match, $target);
        }
        accepted($admin, 'Liga oficial', 'POST', 'admin.categories.official-results.league.officialize', $category);
        if ($type === 'doubles') {
            // Una versión reabierta también forma parte del histórico.
            $current = DB::table('category_official_results')->where('category_id', $category)->where('status', 'official')->value('id');
            accepted($admin, 'reapertura', 'POST', 'admin.categories.official-results.reopen', [$category, $current], ['reason' => 'Prueba']);
            accepted($admin, 'Liga oficial de nuevo', 'POST', 'admin.categories.official-results.league.officialize', $category);
        }
        $cup = fn (array $stages) => GameMatch::query()->whereHas('round', fn ($query) => $query->where('category_id', $category)
            ->whereIn('stage', $stages))->orderBy('id')->get();
        accepted($admin, 'Copa', 'POST', 'admin.categories.generate-cup', $category);
        foreach ($cup(['semifinal']) as $match) {
            play($admin, $match, $target);
        }
        accepted($admin, 'finales', 'POST', 'admin.categories.generate-finals', $category);
        foreach ($cup(['final', 'third_place']) as $match) {
            play($admin, $match, $target);
        }
        accepted($admin, 'Copa oficial', 'POST', 'admin.categories.official-results.cup.officialize', $category);
    }

    return $ids + ['official' => DB::table('category_official_results')->whereIn('category_id', $ids['categories'])
        ->orderBy('id')->get(['competition_part', 'version', 'status'])->all()];
}

function prepare(array $input): array
{
    $admin = administrator($input['admin']);
    $run = nextRun($input['marker']);
    $prefix = $input['marker'].$run.'] ';
    createCourts($admin, $prefix);
    $championship = fn (int $season, string $name, string $type, int $week): int => createChampionship($admin, $season, $prefix.$name, $type, $week);
    $category = fn (int $championship, string $name): int => createCategory($admin, $championship, $prefix.$name);

    $main = createSeason($admin, $prefix.'Aceptación');
    $ids = ['season' => $main, 'empty_season' => createSeason($admin, $prefix.'Temporada vacía')];
    $ids['championships'] = ['singles' => $championship($main, 'Individual', 'singles', 2), 'doubles' => $championship($main, 'Dobles', 'doubles', 14),
        'archive' => $championship($main, 'Archivo', 'singles', 26), 'empty' => $championship($main, 'Campeonato vacío', 'singles', 38)];
    $ids['categories'] = ['singles' => $category($ids['championships']['singles'], 'Liga y Copa'), 'doubles' => $category($ids['championships']['doubles'], 'Parejas'),
        'archive' => $category($ids['championships']['archive'], 'Para archivar'), 'sister' => $category($ids['championships']['archive'], 'Hermana'),
        'empty' => $category($ids['championships']['empty'], 'Categoría vacía')];
    [$users, $players] = createPlayers($admin, $input, $run, 7);
    // La séptima queda aprobada en el campeonato y sin categoría: es el alta tardía.
    foreach (['singles' => range(1, 7), 'doubles' => range(1, 6), 'archive' => range(1, 4)] as $key => $numbers) {
        foreach ($numbers as $number) {
            enrol($admin, $ids['championships'][$key], $users[$number]);
        }
    }
    foreach (['singles' => range(1, 6), 'doubles' => range(1, 6), 'archive' => [1, 2], 'sister' => [3, 4]] as $key => $numbers) {
        foreach ($numbers as $number) {
            accepted($admin, 'inscripcion', 'POST', 'admin.categories.registrations.store', $ids['categories'][$key], ['player_id' => $players[$number]]);
        }
    }
    foreach ([[1, 2], [3, 4], [5, 6]] as $index => [$front, $back]) {
        accepted($admin, 'pareja', 'POST', 'admin.categories.teams.store', $ids['categories']['doubles'],
            ['name' => $prefix.'Pareja '.($index + 1), 'front_player_id' => $players[$front], 'back_player_id' => $players[$back]]);
    }
    foreach (['singles', 'doubles', 'archive'] as $key) {
        accepted($admin, 'calendario de Liga', 'POST', 'admin.championships.generate-league', $ids['championships'][$key]);
    }

    // Individual: la jugadora 1 gana un partido y deja cuatro pendientes, dos con incidencia.
    $entries = DB::table('category_entries')->where('category_id', $ids['categories']['singles'])->orderBy('id')->pluck('id')->all();
    $retired = $entries[0];
    [$own, $others] = leagueMatches($ids['categories']['singles'])->partition(fn (GameMatch $m): bool => in_array($retired, [$m->home_entry_id, $m->away_entry_id], true));
    $own = $own->values();
    play($admin, $own[0], 10);
    foreach ($others as $match) {
        play($admin, $match, 10);
    }
    $date = $own[1]->scheduled_date;
    app(MatchRescheduleRequestService::class)->submitRequest($own[1], $users[1], $date->copy()->addWeeks(9)->format('Y-m-d'), $date->format('H:i'), $own[1]->venue_id);
    app(MatchResultReportService::class)->submitReport($own[2], $users[1], 10, 4);
    if (editMatch($admin, $own[2]->id, 'scheduled')['success'] === null) {
        throw new RuntimeException('No se ha podido devolver el partido al calendario.');
    }

    // Dobles: la pareja 1 gana un partido y deja otro pendiente.
    $pairs = DB::table('category_entries')->where('category_id', $ids['categories']['doubles'])->orderBy('id')->pluck('id')->all();
    $doubles = leagueMatches($ids['categories']['doubles']);
    $pending = $doubles->first(fn (GameMatch $m): bool => ! array_diff([$m->home_entry_id, $m->away_entry_id], [$pairs[0], $pairs[2]]));
    foreach ($doubles as $match) {
        if ($match->id !== $pending->id) {
            play($admin, $match, 12);
        }
    }
    $genuine = DB::table('game_matches')->whereIn('id', [$own[0]->id, $doubles->first(fn (GameMatch $m): bool => $m->id !== $pending->id
        && in_array($pairs[0], [$m->home_entry_id, $m->away_entry_id], true))->id])->orderBy('id')->get()->all();

    return $ids + ['run' => $run, 'players' => $players, 'entries' => $entries, 'pairs' => $pairs, 'pending' => $own->slice(1)->pluck('id')->values()->all(),
        'genuine' => array_map(fn ($row): string => hash('sha256', json_encode($row)), $genuine), 'genuine_ids' => array_column($genuine, 'id')];
}

/** Huella de los valores numéricos, igual que en acceptance-probe.php. */
function rankingHash(iterable $rows): string
{
    $result = [];
    foreach ($rows as $row) {
        $numbers = array_filter((array) $row, is_int(...));
        ksort($numbers);
        $result[] = $numbers;
    }

    return hash('sha256', json_encode($result, JSON_THROW_ON_ERROR));
}

/**
 * Solo dos historias exactas: la prevista y la corregida, en la que la renuncia
 * se registró tras tres cuadros. Cada renuncia es la de la primera clasificada
 * y la excluye de la selección del cuadro que la recoge.
 */
function acceptedDraws(array $payloads): bool
{
    $renunciations = array_map(fn (array $payload): int => count($payload['renunciations']), $payloads);
    if (! in_array($renunciations, [[1, 1, 1], [0, 0, 0, 1]], true)
        || array_column($payloads, 'draw_sequence') !== range(1, count($payloads))) {
        return false;
    }
    foreach ($payloads as $payload) {
        foreach ($payload['renunciations'] as $renunciation) {
            if ($renunciation['entry_id'] !== $payload['classification'][0]['entry_id'] || $renunciation['league_position'] !== 1
                || in_array($renunciation['entry_id'], array_column($payload['selection'], 'entry_id'), true)) {
                return false;
            }
        }
    }

    return true;
}

/** Documentos de los cuadros, con huella, secuencia y semifinales verificadas por el lector del producto. */
function drawPayloads(int $category): array
{
    $draws = DB::transaction(fn (): array => app(CupDrawReader::class)->read($category));

    return array_column([...$draws['historical'], ...array_filter([$draws['current']])], 'payload');
}

/** @return list<array{string, string, bool}> tipo (invariante o paso), texto y resultado */
function evidence(array $input): array
{
    $ids = $input['scenario'];
    $categories = $ids['categories'];
    $count = fn (string $table, array $where): int => DB::table($table)->where($where)->count();
    $manifests = fn (string $key): int => DB::table('league_generation_manifests')->where('category_id', $categories[$key])->count();
    $official = fn (string $key, string $part): array => DB::table('category_official_results')->where('category_id', $categories[$key])
        ->where('competition_part', $part)->orderBy('version')->get()->all();
    $verified = function (array $results, string $part): bool {
        foreach ($results as $result) {
            // Lanzan una excepción si la fuente v2 o sus proyecciones no son íntegras.
            $part === 'league' ? app(VerifyLeagueOfficialResult::class)->verify($result->id, LeagueOfficialSourceV2::SCHEMA)
                : app(VerifyCupOfficialResult::class)->verify($result->id);
        }

        return true;
    };
    $withdrawals = fn (int $entry): int => $count('category_entry_withdrawals', ['category_entry_id' => $entry]);
    $genuine = DB::table('game_matches')->whereIn('id', $ids['genuine_ids'])->orderBy('id')->get()->map(fn ($row): string => hash('sha256', json_encode($row)))->all();
    $ranked = fn (string $key): array => app(BuildCategoryRankingService::class)->build(Category::query()->with('championship')->findOrFail($categories[$key]))->pluck('entry_id')->all();
    $instrumented = DB::table('league_category_geneses')->whereIn('category_id', [$categories['singles'], $categories['doubles'], $categories['archive'], $categories['sister']])
        ->where('boundary_kind', 'empty_instrumented')->count();

    $checks = [
        ['invariante', 'A. Procedencia instrumentada y manifest en las cuatro categorias', $instrumented === 4
            && min(array_map($manifests, ['singles', 'doubles', 'archive', 'sister'])) >= 1],
        ['invariante', 'A. La jugadora 7 no figura como alta tardia', $count('category_registrations', ['category_id' => $categories['singles'], 'player_id' => $ids['players'][7]]) === 0],
        ['invariante', 'B. Resultados genuinos de las retiradas sin cambios', $genuine === $ids['genuine']],
        ['invariante', 'E. Los resultados genuinos siguen en el ranking de temporada', in_array($ids['players'][1],
            app(BuildSeasonRankingService::class)->build(Season::query()->findOrFail($ids['season']))->pluck('player_id')->all(), true)],
        ['invariante', 'F. Temporada, campeonatos y categorias con historia conservados', Season::query()->whereKey($ids['season'])->exists()
            && Championship::query()->whereKey(array_values(array_diff_key($ids['championships'], ['empty' => 0])))->count() === 3
            && Category::query()->whereKey(array_values(array_diff_key($categories, ['empty' => 0])))->count() === 4],
    ];

    $resolutions = DB::table('league_incident_resolutions')->where('category_id', $categories['singles'])->distinct()->pluck('evidence_type')->all();
    $checks[] = ['paso', 'C. Incidencias de reprogramacion y de reporte resueltas', count($resolutions) === 2];
    $notPlayed = DB::table('game_matches')->whereIn('id', $ids['pending'])->where('status', 'cancelled')->whereNull('home_score')->whereNull('away_score')->whereNull('winner_entry_id')->count();
    $checks[] = ['paso', 'B. Retirada individual: cuatro partidos no disputados y sin tanteo', $withdrawals($ids['entries'][0]) === 1 && $notPlayed === 4];
    $checks[] = ['paso', 'B. Retirada de la pareja completa', $withdrawals($ids['pairs'][0]) === 1];
    $checks[] = ['paso', 'E. Las retiradas no ocupan posicion en su clasificacion', $withdrawals($ids['entries'][0]) === 1 && $withdrawals($ids['pairs'][0]) === 1
        && $ranked('singles') === array_slice($ids['entries'], 1) && $ranked('doubles') === array_slice($ids['pairs'], 1)
        && ! in_array($ids['players'][1], app(BuildChampionshipRankingService::class)->build(Championship::query()->findOrFail($ids['championships']['singles']))->pluck('player_id')->all(), true)];
    $league = $official('singles', 'league');
    $checks[] = ['paso', 'D. Liga individual oficial v2 verificada', $verified($league, 'league') && array_column($league, 'status') === ['official']];
    $pairs = $official('doubles', 'league');
    $checks[] = ['paso', 'D. Liga de dobles: version 1 reabierta y version 2 oficial, ambas verificadas', $verified($pairs, 'league') && array_column($pairs, 'status') === ['reopened', 'official']];
    $checks[] = ['paso', 'B. Renuncia y retirada de Copa', $count('cup_renunciations', ['category_id' => $categories['singles']]) === 1
        && DB::table('cup_withdrawals')->whereIn('category_entry_id', $ids['entries'])->count() === 1];
    $cup = $official('singles', 'cup');
    $checks[] = ['paso', 'D. Copa: version 1 reabierta y version 2 oficial, ambas verificadas', $verified($cup, 'cup') && array_column($cup, 'status') === ['reopened', 'official']];
    $checks[] = ['paso', 'F. D08 y D09: cuadros sucesivos del recorrido previsto (1,1,1) o del corregido (0,0,0,1)', acceptedDraws(drawPayloads($categories['singles']))];
    $events = DB::table('category_archive_events')->where('category_id', $categories['archive'])->orderBy('id')->pluck('action')->all();
    $checks[] = ['paso', 'F. DM-2: archivada, reactivada y con su partido aplazado', $events === ['archived', 'reactivated']
        && leagueMatches($categories['archive'])->every(fn (GameMatch $m): bool => $m->status->value === 'postponed')];
    $checks[] = ['paso', 'F. D07: la hermana se regenero y la archivada quedo intacta', $manifests('archive') === 2 && $manifests('sister') === 3];
    $checks[] = ['paso', 'F. D01, D03 y D05: vacios eliminados desde el panel', ! Category::query()->whereKey($categories['empty'])->exists()
        && ! Championship::query()->whereKey($ids['championships']['empty'])->exists() && ! Season::query()->whereKey($ids['empty_season'])->exists()];

    // Proyecciones históricas: solo las que existían antes de crear el escenario.
    $changed = 0;
    foreach ($input['rankings'] as $key => $hash) {
        [$kind, $id] = explode(':', $key);
        $rows = $kind === 'category' ? app(BuildCategoryRankingService::class)->build(Category::query()->findOrFail($id))
            : app(BuildChampionshipRankingService::class)->build(Championship::query()->findOrFail($id));
        $changed += (int) (rankingHash($rows) !== $hash);
    }
    $checks[] = ['invariante', 'E. Rankings historicos de categoria y campeonato sin cambios ('.count($input['rankings']).')', $changed === 0 && $input['rankings'] !== []];

    return $checks;
}

/** @return list<array{string, bool}> rechazo con historia y borrado de entidades vacías creadas aquí */
function deletions(array $input): array
{
    $admin = administrator($input['admin']);
    $ids = $input['scenario'];
    $name = $input['marker'].$ids['run'].'] API '.bin2hex(random_bytes(3));
    $marked = Season::query()->whereKey($ids['season'])->where('name', 'like', $input['marker'].$ids['run'].']%')->exists()
        && Championship::query()->whereKey($ids['championships']['singles'])->where('season_id', $ids['season'])->exists()
        && Category::query()->whereKey($ids['categories']['singles'])->where('championship_id', $ids['championships']['singles'])->exists();
    if (! $marked) {
        throw new RuntimeException('Las entidades indicadas no son del escenario sintético.');
    }
    $call = function (string $method, string $path, array $data = [], bool $authenticated = true) use ($admin): Response {
        Auth::forgetGuards();
        if ($authenticated) {
            Auth::guard('web')->setUser($admin);
        }

        return app(Kernel::class)->handle(Request::create('/api/v1/admin/'.$path, $method, $data, server: ['HTTP_ACCEPT' => 'application/json']));
    };
    $checks = [];
    $expect = function (string $label, int $status, Response $response) use (&$checks): void {
        $checks[] = ["{$label}: HTTP {$response->getStatusCode()} (previsto {$status})", $response->getStatusCode() === $status];
    };
    $targets = ['D02' => "categories/{$ids['categories']['singles']}", 'D04' => "championships/{$ids['championships']['singles']}", 'D06' => "seasons/{$ids['season']}"];
    foreach ($targets as $label => $path) {
        $expect("{$label} sin sesion", 401, $call('DELETE', $path, authenticated: false));
        $expect("{$label} con historia", 409, $call('DELETE', $path));
    }
    if (in_array(false, array_column($checks, 1), true)) {
        return $checks;
    }
    $create = function (string $path, array $data) use ($call, $name): int {
        $response = $call('POST', $path, ['name' => $name, 'is_public' => false] + $data);
        if ($response->getStatusCode() !== 201) {
            throw new RuntimeException("Creación rechazada en {$path}: HTTP {$response->getStatusCode()}");
        }

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']['id'];
    };
    $season = $create('seasons', ['status' => 'planned']);
    $championship = $create('championships', ['season_id' => $season, 'type' => 'singles', 'status' => 'pending', 'registration_status' => 'closed']);
    $category = $create('categories', ['championship_id' => $championship, 'gender' => 'female', 'age_group' => 'open', 'status' => 'pending']);
    foreach (['D02' => "categories/{$category}", 'D04' => "championships/{$championship}", 'D06' => "seasons/{$season}"] as $label => $path) {
        $expect("{$label} vacia", 204, $call('DELETE', $path));
    }

    return $checks;
}

/**
 * Solo dos destinos exactos: la aceptación local aislada y staging, que exige
 * además el destino escrito por el operador. Producción se rechaza siempre.
 */
function authorizeDestination(array $input): array
{
    $config = DB::connection()->getConfig();
    $target = sprintf('%s@%s', $config['database'], $config['host']);
    $railway = strtolower((string) getenv('RAILWAY_ENVIRONMENT_NAME'));
    $environment = app()->environment();
    $urls = [config('app.url'), config('app.frontend_url')];
    if ($environment === 'production' || str_contains($railway, 'prod')
        || array_intersect($urls, ['https://api.galotxesmonover.es', 'https://galotxesmonover.es']) !== []) {
        throw new RuntimeException('Producción no admite datos sintéticos.');
    }
    if ($environment === 'local' && $railway === '' && [$target, $config['username'], $urls[0]] === ['galotxas@db', 'galotxas', 'http://127.0.0.1:8091']) {
        return $input;
    }
    if ($environment !== 'staging' || $urls !== ['https://api-staging.galotxesmonover.es', 'https://staging.galotxesmonover.es']
        || ($input['target'] ?? null) !== 'staging '.$target || ! in_array($input['action'], ['official-v1', 'prepare', 'evidence', 'deletions'], true)) {
        throw new RuntimeException('Destino no autorizado para datos sintéticos.');
    }

    // Prefijo y dominio fijos. Sin contraseña, las cuentas quedan inaccesibles hasta que el panel la cambie.
    return ['marker' => $input['action'] === 'official-v1' ? '[G05EV1-' : '[G05E-',
        'domain' => $input['action'] === 'official-v1' ? 'g05ev1.example.test' : 'g05e.example.test'] + $input + ['password' => bin2hex(random_bytes(16))];
}

function boot(): array
{
    $input = json_decode((string) getenv('SCENARIO'), true, flags: JSON_THROW_ON_ERROR);
    putenv('SCENARIO');
    require '/var/www/vendor/autoload.php';
    $app = require '/var/www/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $input = authorizeDestination($input);
    config(['session.driver' => 'array']);
    // Sin navegador no hay token CSRF que comprobar. Autenticación, permisos y validación siguen activos.
    $app->bind(ValidateCsrfToken::class, fn () => new class
    {
        public function handle(Request $request, Closure $next): Response
        {
            return $next($request);
        }
    });

    return $input;
}

try {
    $input = boot();
    $result = match ($input['action']) {
        'official-v1' => prepareOfficialV1($input),
        'prepare' => prepare($input),
        'deletions' => deletions($input),
        'evidence' => evidence($input),
        // Las dos siguientes solo existen en el ensayo sintético.
        'walkthrough' => walkthrough($input),
        'draws' => drawCases($input),
    };
    echo json_encode($result, JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $failure) {
    // STDERR no existe cuando PHP lee el guion por la entrada estándar.
    file_put_contents('php://stderr', $failure::class.' '.$failure->getMessage()."\n".$failure->getTraceAsString()."\n");
    exit(1);
}
