<?php

namespace Tests\Concerns;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Models\Category;
use App\Models\Championship;
use App\Models\Player;
use App\Models\Season;
use App\Models\User;
use App\Services\Media\MediaObjectKeyGenerator;
use App\Services\Media\MediaPurpose;
use App\Services\OfficialResultProtectedDeletionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PDO;

trait CreatesAncestorDeletionFixtures
{
    public static function ancestors(): array
    {
        return [['championship'], ['season']];
    }

    private function ancestorFixture(string $kind): array
    {
        $season = Season::factory()->create();
        $first = Championship::factory()->create(['season_id' => $season->id]);
        $sibling = Category::factory()->create(['championship_id' => $first->id]);
        $championship = $kind === 'season' ? Championship::factory()->create(['season_id' => $season->id]) : $first;
        $category = Category::factory()->create(['championship_id' => $championship->id]);
        $root = $kind === 'season' ? $season : $championship;

        return compact('root', 'season', 'first', 'sibling', 'championship', 'category');
    }

    private function deleteAncestor(Season|Championship $root): void
    {
        $service = app(OfficialResultProtectedDeletionService::class);
        try {
            $root instanceof Season ? $service->deleteSeason($root) : $service->deleteChampionship($root);
        } catch (CompetitionTransactionFailureException $failure) {
            fwrite(STDERR, "\nC1.2-B failure diagnostic: ".json_encode(['outcome' => $failure->outcome,
                'cause' => $failure->getPrevious()::class, 'message' => $failure->getPrevious()->getMessage()], JSON_THROW_ON_ERROR)."\n");
            throw $failure;
        }
    }

    private function registrationRequest(int $championship, string $payment = 'pending', ?int $suggestion = null): int
    {
        return DB::table('championship_registration_requests')->insertGetId([
            'championship_id' => $championship, 'suggested_category_id' => $suggestion,
            'user_id' => User::factory()->create()->id, 'player_id' => Player::factory()->create()->id,
            'payment_status' => $payment,
        ]);
    }

    private function ancestorCover(Season|Championship|Category $entity, ?string $key = null): string
    {
        $key ??= app(MediaObjectKeyGenerator::class)->generate(MediaPurpose::Banner, 'png');
        $entity->forceFill(['image_path' => $key])->save();
        Storage::disk('media_local')->put($key, 'existing banner');

        return $key;
    }

    private function ancestorObserver(bool $root = false): PDO
    {
        return new PDO('mysql:host=test-db;dbname=galotxas_testing', $root ? 'root' : 'galotxas_test', $root ? 'root_test' : 'galotxas_test', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function ancestorSnapshot(?PDO $observer = null): array
    {
        $observer ??= $this->ancestorObserver();
        $snapshot = [];
        foreach (['seasons', 'championships', 'categories', 'rounds', 'game_matches', 'category_entries', 'category_registrations',
            'teams', 'team_members', 'players', 'users', 'championship_registration_requests', 'match_result_reports',
            'match_reschedule_requests', 'category_entry_withdrawals', 'category_entry_withdrawal_matches', 'league_category_geneses',
            'league_generation_manifests', 'category_entry_withdrawal_observations', 'game_match_result_revisions',
            'category_official_results', 'category_official_league_rows', 'category_official_cup_winners', 'category_official_result_match_snapshots'] as $table) {
            $snapshot[$table] = $observer->query("SELECT * FROM `{$table}` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        }

        return $snapshot;
    }
}
