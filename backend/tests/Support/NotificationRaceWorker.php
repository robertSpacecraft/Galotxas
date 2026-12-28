<?php

declare(strict_types=1);

use App\Enums\NotificationType;
use App\Models\ChampionshipRegistrationRequest;
use App\Models\User;
use App\Services\ChampionshipRegistrationRequestService;
use App\Services\ClubUpdateViewService;
use App\Services\Notifications\NotificationDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$payload = json_decode($_SERVER['argv'][1], true, flags: JSON_THROW_ON_ERROR);
fwrite(STDOUT, DB::selectOne('SELECT CONNECTION_ID() AS id')->id."\n");
// The whole HTTP path, so that validation also runs before the row is available.
$request = static function (string $method, string $url, array $body) use ($app, $payload): void {
    $app['auth']->guard()->setUser(User::query()->findOrFail($payload['user']));
    $response = $app->make(HttpKernel::class)->handle(Request::create($url, $method, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
        content: json_encode($body, JSON_THROW_ON_ERROR)));
    fwrite(STDOUT, 'status:'.$response->getStatusCode()."\n".$response->getContent()."\n");
};
match (true) {
    isset($payload['request']) => $request(...$payload['request']),
    isset($payload['approve']) => app(ChampionshipRegistrationRequestService::class)->approve(ChampionshipRegistrationRequest::query()->findOrFail($payload['approve'])),
    isset($payload['seen']) => app(ClubUpdateViewService::class)->markSeen((new User)->forceFill(['id' => $payload['user']]), CarbonImmutable::parse($payload['seen'], 'UTC')),
    default => app(NotificationDispatcher::class)->afterCommit(NotificationType::MATCH_RESULT_RECORDED, $payload['event'], ['match_id' => 1], fn () => [$payload['user']]),
};
fwrite(STDOUT, "done\n");
