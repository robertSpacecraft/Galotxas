<?php

/**
 * Competición sintética para test-acceptance-db.py. Se ejecuta con el código de
 * producción: Liga y Copa las oficializan los escritores v1 auténticos.
 */

use App\Models\User;
use App\Services\OfficializeCupResultService;
use App\Services\OfficializeLeagueResultService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require '/var/www/vendor/autoload.php';
(require '/var/www/bootstrap/app.php')->make(Kernel::class)->bootstrap();

$insert = fn (string $table, array $row): int => DB::table($table)->insertGetId($row);
$actor = User::query()->findOrFail(1);
$people = 0;
$player = function () use ($insert, &$people): int {
    $people++;
    $user = $insert('users', ['name' => 'SENTINEL', 'lastname' => 'L'.$people, 'email' => "sentinel-c{$people}@example.test", 'password' => 'x', 'role' => 'user']);

    return $insert('players', ['user_id' => $user, 'slug' => 'c'.$people, 'nickname' => 'SENTINEL-n'.$people, 'birth_date' => '1990-01-01', 'gender' => 'male']);
};

foreach (['singles' => 10, 'doubles' => 12] as $type => $target) {
    $championship = $insert('championships', ['season_id' => 1, 'name' => $type, 'slug' => $type, 'type' => $type, 'status' => 'active']);
    $category = $insert('categories', ['championship_id' => $championship, 'name' => $type, 'slug' => $type, 'gender' => 'male']);
    $entries = [];
    for ($index = 0; $index < 4; $index++) {
        if ($type === 'singles') {
            $entries[] = $insert('category_entries', ['category_id' => $category, 'entry_type' => 'player', 'player_id' => $player(), 'status' => 'approved']);

            continue;
        }
        $team = $insert('teams', ['category_id' => $category, 'name' => 'SENTINEL-t'.$index]);
        foreach (['front', 'back'] as $role) {
            DB::table('team_members')->insert(['team_id' => $team, 'player_id' => $player(), 'role_in_team' => $role]);
        }
        $entries[] = $insert('category_entries', ['category_id' => $category, 'entry_type' => 'team', 'team_id' => $team, 'status' => 'approved']);
    }
    $round = fn (string $name, int $order, string $phase, string $stage): int => $insert('rounds', [
        'category_id' => $category, 'name' => $name, 'order' => $order, 'type' => $phase, 'phase' => $phase, 'stage' => $stage]);
    // Gana siempre la primera entrada. Tanteo del perdedor: 0 reproduce un antiguo 10–0.
    $match = fn (int $round, int $home, int $away, int $loser): int => $insert('game_matches', [
        'round_id' => $round, 'home_entry_id' => $entries[$home], 'away_entry_id' => $entries[$away], 'home_score' => $target,
        'away_score' => $loser, 'winner_entry_id' => $entries[$home], 'status' => 'validated', 'submitted_by' => 1, 'validated_by' => 1]);
    foreach ([[[0, 3, 0], [1, 2, 8]], [[0, 2, 0], [1, 3, 5]], [[0, 1, 9], [2, 3, 0]]] as $number => $pairs) {
        $matchday = $round('J'.($number + 1), $number + 1, 'league', 'matchday');
        foreach ($pairs as [$home, $away, $loser]) {
            $match($matchday, $home, $away, $loser);
        }
    }
    app(OfficializeLeagueResultService::class)->officialize($category, $actor);
    $semifinals = $round('Semifinales', 100, 'cup', 'semifinal');
    $match($semifinals, 0, 3, 4);
    $match($semifinals, 1, 2, 7);
    $match($round('Final', 200, 'cup', 'final'), 0, 1, 6);
    $match($round('3º y 4º', 201, 'cup', 'third_place'), 2, 3, 0);
    app(OfficializeCupResultService::class)->officialize($category, $actor);
}

echo DB::table('category_official_results')->count(), ' ', DB::table('category_official_result_match_snapshots')->count(), "\n";
