<?php

declare(strict_types=1);

use App\Models\GameMatch;
use App\Models\User;
use App\Services\ChampionshipMutationService;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$payload = json_decode($_SERVER['argv'][1], true, flags: JSON_THROW_ON_ERROR);
$directory = $payload['directory'];
$signal = static function (string $name, mixed $value = true) use ($directory): void {
    $temporary = $directory.'/'.$name.'.tmp';
    file_put_contents($temporary, json_encode($value, JSON_THROW_ON_ERROR), LOCK_EX);
    rename($temporary, $directory.'/'.$name);
};
$signal('connection', DB::selectOne('SELECT CONNECTION_ID() AS id')->id);
DB::listen(function (QueryExecuted $event) use ($signal): void {
    if (str_contains($event->sql, 'inner join `rounds`') && ! str_contains($event->sql, 'for update')) {
        $signal('coordinates');
    }
});
try {
    if ($payload['ambient'] ?? false) {
        DB::beginTransaction();
        DB::table('game_matches')->get();
        DB::table('match_result_reports')->get();
        DB::table('game_match_result_revisions')->get();
    }
    $match = GameMatch::findOrFail($payload['match']);
    $user = User::findOrFail($payload['user']);
    match ($payload['action']) {
        'report' => app(MatchResultReportService::class)->submitReport($match, $user, $payload['home'], $payload['away'], confirmed: true),
        'dispute' => app(MatchResultReportService::class)->disputeResult($match, $user, $payload['home'], $payload['away']),
        'validate' => app(MatchResultService::class)->validateExistingResult($match, $user, $payload['token']),
        'admin' => app(MatchResultService::class)->updateFromAdmin($match, $payload['category'], CarbonImmutable::parse($payload['scheduled'] ?? '2027-07-02 17:00:00'), $payload['venue'], 'scheduled', null, null, $user, $payload['token']),
        'type' => app(ChampionshipMutationService::class)->update(
            $match->round->category->championship,
            [...$match->round->category->championship->getAttributes(), 'type' => 'doubles'],
        ),
    };
    if ($payload['ambient'] ?? false) {
        DB::commit();
    }
    $outcome = ['status' => 'ok'];
} catch (Throwable $exception) {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    $outcome = ['status' => 'exception', 'class' => $exception::class, 'message' => $exception->getMessage()];
}
$signal('outcome', $outcome);
fwrite(STDOUT, json_encode($outcome, JSON_THROW_ON_ERROR).PHP_EOL);
