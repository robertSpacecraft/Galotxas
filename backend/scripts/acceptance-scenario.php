<?php

/**
 * Escenario sintético de la aceptación G0.5c.4. Lo envía acceptance-db.py por la
 * entrada estándar al contenedor de aplicación; nunca se instala en él.
 *
 * `prepare` crea la competición enviando peticiones a las rutas administrativas
 * y usando los servicios de jugador: la procedencia, las revisiones y los
 * manifests los escriben los mecanismos ordinarios. Aquí no se insertan filas.
 * `evidence` solo lee y devuelve comprobaciones sin nombres ni valores.
 */

use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Championship;
use App\Models\ChampionshipRegistrationRequest;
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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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

    return send($admin, 'PATCH', 'admin.categories.matches.update', [$match->round->category_id, $id], [
        'write_precondition' => app(MatchWritePrecondition::class)->form($id)->writePrecondition,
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

function leagueMatches(int $category): Illuminate\Support\Collection
{
    return GameMatch::query()->whereHas('round', fn ($query) => $query->where('category_id', $category)->where('type', 'league'))->orderBy('id')->get();
}

function prepare(array $input): array
{
    $admin = administrator($input['admin']);
    // Cada intento usa su propio prefijo: un intento incompleto no se reutiliza ni se borra.
    $run = 1;
    while (Season::query()->where('name', 'like', $input['marker'].$run.']%')->exists()) {
        $run++;
    }
    $prefix = $input['marker'].$run.'] ';
    // Los calendarios usan las pistas 2 a 5. Las que falten se crean; las existentes no se modifican.
    foreach (array_diff([2, 3, 4, 5], DB::table('venues')->pluck('court_number')->all()) as $court) {
        accepted($admin, 'pista', 'POST', 'admin.venues.store', [], ['name' => $prefix.'Pista '.$court, 'court_number' => $court]);
    }

    // Planificada: solo puede haber una temporada activa y la histórica no se toca.
    $season = function (string $name) use ($admin, $prefix): int {
        accepted($admin, 'temporada', 'POST', 'admin.seasons.store', [], ['name' => $prefix.$name, 'status' => 'planned', 'is_public' => 1]);

        return Season::query()->where('name', $prefix.$name)->sole()->id;
    };
    $championship = function (int $season, string $name, string $type, int $week) use ($admin, $prefix): int {
        accepted($admin, 'campeonato', 'POST', 'admin.championships.store', $season, [
            'season_id' => $season, 'name' => $prefix.$name, 'type' => $type, 'status' => 'active', 'is_public' => 1, 'registration_status' => 'open',
            'start_date' => today()->addWeeks($week)->toDateString(), 'end_date' => today()->addWeeks($week + 10)->toDateString()]);

        return Championship::query()->where('name', $prefix.$name)->sole()->id;
    };
    $category = function (int $championship, string $name) use ($admin, $prefix): int {
        accepted($admin, 'categoria', 'POST', 'admin.categories.store', $championship, ['name' => $prefix.$name, 'level' => 3,
            'gender' => 'female', 'age_group' => 'open', 'status' => 'active', 'is_public' => 1]);

        return Category::query()->where('championship_id', $championship)->where('name', $prefix.$name)->sole()->id;
    };

    $main = $season('Aceptación');
    $ids = ['season' => $main, 'empty_season' => $season('Temporada vacía')];
    $ids['championships'] = ['singles' => $championship($main, 'Individual', 'singles', 2), 'doubles' => $championship($main, 'Dobles', 'doubles', 14),
        'archive' => $championship($main, 'Archivo', 'singles', 26), 'empty' => $championship($main, 'Campeonato vacío', 'singles', 38)];
    $ids['categories'] = ['singles' => $category($ids['championships']['singles'], 'Liga y Copa'), 'doubles' => $category($ids['championships']['doubles'], 'Parejas'),
        'archive' => $category($ids['championships']['archive'], 'Para archivar'), 'sister' => $category($ids['championships']['archive'], 'Hermana'),
        'empty' => $category($ids['championships']['empty'], 'Categoría vacía')];

    $players = $users = [];
    for ($number = 1; $number <= 7; $number++) {
        $email = "jugadora{$number}.r{$run}@{$input['domain']}";
        accepted($admin, 'usuario', 'POST', 'admin.users.store', [], ['name' => 'Jugadora '.$number, 'lastname' => 'Prueba G05C', 'email' => $email,
            'password' => $input['password'], 'password_confirmation' => $input['password'], 'role' => UserRole::USER->value, 'active' => 1]);
        $user = User::query()->where('email', $email)->sole();
        accepted($admin, 'jugador', 'POST', 'admin.players.store', [], ['user_id' => $user->id, 'nickname' => "G05C{$run} J{$number}",
            'dni' => sprintf('G05C%d-%d', $run, $number), 'birth_date' => '1990-01-01', 'gender' => 'female', 'level' => 3, 'active' => 1]);
        $users[$number] = $user->fresh();
        $players[$number] = $users[$number]->player->id;
    }
    // La séptima queda aprobada en el campeonato y sin categoría: es el alta tardía.
    foreach (['singles' => range(1, 7), 'doubles' => range(1, 6), 'archive' => range(1, 4)] as $key => $numbers) {
        $target = Championship::query()->findOrFail($ids['championships'][$key]);
        foreach ($numbers as $number) {
            $request = app(ChampionshipRegistrationRequestService::class)->submit($target, $users[$number]);
            accepted($admin, 'solicitud', 'POST', 'admin.championships.registration-requests.approve', [$target->id, $request->id]);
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

function boot(): array
{
    $input = json_decode(getenv('SCENARIO'), true, flags: JSON_THROW_ON_ERROR);
    putenv('SCENARIO');
    require '/var/www/vendor/autoload.php';
    $app = require '/var/www/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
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
        'prepare' => prepare($input),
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
