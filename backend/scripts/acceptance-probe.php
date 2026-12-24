<?php

/**
 * Sonda de solo lectura de G0.5c. La ejecuta scripts/acceptance-db.py dentro del
 * ejecutor aislado, con el código de producción o con el actual, y solo emite
 * configuración técnica, recuentos y huellas. Nunca datos ni mensajes de error.
 *
 * Los digests v1 se reproducen con el evaluador y el algoritmo canónicos. La
 * comprobación «ya oficial» se omite pasando una lista vacía de resultados.
 */

use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\Championship;
use App\Models\GameMatch;
use App\Models\Round;
use App\Models\Team;
use App\Services\CupCompetition\CupOfficialSchemaResolver;
use App\Services\EvaluateCupOfficializationReadinessService;
use App\Services\EvaluateLeagueOfficializationReadinessService;
use App\Services\EvaluateLegacyLeagueOfficializationReadinessService;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use App\Services\OfficialResultSourceDigestService;
use App\Services\Ranking\BuildCategoryRankingService;
use App\Services\Ranking\BuildChampionshipRankingService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

function evaluateIgnoringCurrent(object $service, Category $category): object
{
    $rounds = Round::query()->where('category_id', $category->id)->orderBy('id')->get();
    $teams = Team::query()->where('category_id', $category->id)->orderBy('id')->get();

    return (new ReflectionMethod($service, 'evaluateState'))->invoke(
        $service,
        $category,
        new EloquentCollection,
        $rounds,
        GameMatch::query()->whereIn('round_id', $rounds->modelKeys())->orderBy('round_id')->orderBy('id')->get(),
        CategoryEntry::query()->where('category_id', $category->id)->orderBy('id')->get(),
        $teams,
        DB::table('team_members')->whereIn('team_id', $teams->modelKeys())
            ->orderBy('team_id')->orderBy('player_id')->orderBy('id')->get(),
    );
}

/** Las filas guardadas coinciden, campo a campo, con la fuente reconstruida. */
function projects(string $table, int $id, string $order, array $expected): bool
{
    $rows = DB::table($table)->where('official_result_id', $id)->orderBy($order)->get()->map(fn ($row) => (array) $row)->all();
    usort($expected, fn (array $a, array $b): int => $a[$order] <=> $b[$order]);

    return count($rows) === count($expected) && array_all_match($rows, $expected);
}

function array_all_match(array $rows, array $expected): bool
{
    foreach ($expected as $index => $fields) {
        foreach ($fields as $name => $value) {
            if (! array_key_exists($name, $rows[$index]) || $rows[$index][$name] !== $value) {
                return false;
            }
        }
    }

    return true;
}

/** Huella de los valores numéricos: posiciones, puntos e identificadores, sin nombres. */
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

try {
    require '/var/www/vendor/autoload.php';
    $app = require '/var/www/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    $open = 0;
    $destinations = array_slice($argv, 1);
    foreach ($destinations as $destination) {
        [$host, $port] = explode(':', $destination);
        $socket = @fsockopen($host, (int) $port, $code, $message, 2);
        $open += is_resource($socket) ? 1 : 0;
    }
    $config = DB::connection()->getConfig();
    $report = [
        'php' => PHP_VERSION,
        'memory_limit' => ini_get('memory_limit'),
        'environment' => app()->environment(),
        'debug' => config('app.debug'),
        'env_file' => file_exists(base_path('.env')),
        'target' => [$config['driver'], $config['host'], (string) $config['port'], $config['database'], $config['username']],
        'server' => DB::scalar('SELECT @@hostname'),
        'effects' => [config('mail.default'), config('queue.default'), config('cache.default'), config('logging.default')],
        'journals' => [config('league_provenance_migration.journal_directory'), config('result_revision_migration.journal_directory')],
        'destinations' => count($destinations),
        'open' => $open,
        'dns' => gethostbyname('example.com') !== 'example.com',
        'current_code' => class_exists(CupOfficialSchemaResolver::class),
    ];

    $digests = app(OfficialResultSourceDigestService::class);
    $evaluators = [
        'league' => app(class_exists(EvaluateLegacyLeagueOfficializationReadinessService::class)
            ? EvaluateLegacyLeagueOfficializationReadinessService::class : EvaluateLeagueOfficializationReadinessService::class),
        'cup' => app(EvaluateCupOfficializationReadinessService::class),
    ];
    $official = ['league' => ['total' => 0, 'digest' => 0, 'rows' => 0, 'schema' => 0], 'cup' => ['total' => 0, 'digest' => 0, 'rows' => 0, 'schema' => 0]];
    $issues = [];
    foreach (DB::table('category_official_results')->where('status', 'official')->orderBy('id')->get() as $root) {
        $part = $root->competition_part;
        $official[$part]['total']++;
        // El evaluador vigente exige una transacción de quien lo llama. No escribe.
        $readiness = DB::transaction(fn (): object => evaluateIgnoringCurrent(
            $evaluators[$part],
            Category::query()->with('championship')->findOrFail($root->category_id),
        ));
        if (! $readiness->isReady()) {
            foreach ($readiness->reasonCodes() as $reason) {
                $issues[$part.':'.$reason] = ($issues[$part.':'.$reason] ?? 0) + 1;
            }

            continue;
        }
        $source = $readiness->source;
        $digest = $part === 'league' ? $digests->leagueDigest($source) : $digests->cupDigest($source);
        $official[$part]['digest'] += (int) hash_equals($root->source_digest, $digest);
        $official[$part]['rows'] += (int) (projects('category_official_result_match_snapshots', $root->id, 'source_game_match_id', $source->matches)
            && projects('category_official_league_rows', $root->id, 'position', $part === 'league' ? $source->ranking : [])
            && projects('category_official_cup_winners', $root->id, 'source_entry_id', $part === 'cup' ? [$source->champion] : []));
        if ($report['current_code']) {
            // Los verificadores vigentes lanzan una excepción si la raíz no es v1 íntegra.
            $official[$part]['schema'] += (int) ($part === 'league'
                ? app(VerifyLeagueOfficialResult::class)->verify($root->id, 'league-source-v1', $source) !== []
                : app(CupOfficialSchemaResolver::class)->resolve($root->id) === CupOfficialSchemaResolver::V1);
        }
    }

    $rankings = [];
    foreach (Category::query()->orderBy('id')->get() as $category) {
        $rankings['category:'.$category->id] = rankingHash(app(BuildCategoryRankingService::class)->build($category));
    }
    foreach (Championship::query()->orderBy('id')->get() as $championship) {
        $rankings['championship:'.$championship->id] = rankingHash(app(BuildChampionshipRankingService::class)->build($championship));
    }

    ksort($issues);
    echo json_encode($report + compact('official', 'issues', 'rankings') + ['peak_mb' => intdiv(memory_get_peak_usage(true), 1 << 20)], JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $failure) {
    // STDERR no existe cuando PHP lee el guion por la entrada estándar.
    file_put_contents('php://stderr', $failure::class.' '.$failure->getMessage()."\n".$failure->getTraceAsString()."\n");
    exit(1);
}
