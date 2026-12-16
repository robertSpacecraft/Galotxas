<?php

namespace Tests\Concerns;

use App\Models\CategoryEntry;
use App\Models\GameMatch;
use App\Models\Round;
use App\Models\User;
use App\Models\Venue;
use App\Services\CategoryEntryWithdrawalService;
use Illuminate\Support\Facades\DB;

trait CreatesWithdrawalWriterFixtures
{
    use CreatesCategoryParticipantFixtures;

    private function writerFixture(string $type = 'singles', bool $withMatch = true): array
    {
        $category = $this->categoryOfType($type);
        $category->update(['age_group' => 'open', 'gender' => 'female', 'level' => 2]);
        $category->championship->update(['start_date' => '2027-07-02', 'end_date' => '2027-09-10']);
        $players = [];
        $entries = [];
        for ($i = 0; $i < 4; $i++) {
            if ($type === 'singles') {
                $players[] = $player = $this->registeredPlayer($category);
                $entries[] = CategoryEntry::factory()->playerEntry()->create([
                    'category_id' => $category->id, 'status' => 'approved', 'player_id' => $player->id,
                ]);
            } else {
                $team = $this->doublesTeam($category);
                $players[] = $team['front'];
                $entries[] = CategoryEntry::factory()->create([
                    'category_id' => $category->id, 'status' => 'approved',
                    'entry_type' => 'team', 'team_id' => $team['team']->id, 'player_id' => null,
                ]);
            }
        }
        $admin = User::factory()->admin()->create(['active' => true]);
        $venue = Venue::query()->where('court_number', 2)->first() ?? Venue::factory()->create(['court_number' => 2]);
        $match = $withMatch ? GameMatch::factory()->create([
            'round_id' => Round::factory()->create([
                'category_id' => $category->id, 'type' => 'league', 'phase' => 'league', 'stage' => 'matchday',
            ])->id,
            'home_entry_id' => $entries[0]->id, 'away_entry_id' => $entries[1]->id,
            'status' => 'scheduled', 'venue_id' => $venue->id, 'scheduled_date' => '2027-07-02 17:00:00',
        ]) : null;

        return compact('category', 'players', 'entries', 'admin', 'venue', 'match');
    }

    private function withdrawalPayload(array $f, array $legacy = []): array
    {
        $service = app(CategoryEntryWithdrawalService::class);
        $service->establishLegacyBoundary($f['category']->id, $f['admin']);
        $p = $service->preview($f['category']->id, $f['entries'][0]->id, legacyAnnulledIds: $legacy);

        return [
            'categoryId' => $f['category']->id, 'entryId' => $f['entries'][0]->id,
            'actor' => $f['admin']->id, 'reason' => 'Abandono comunicado', 'expectedDigest' => $p['digest'],
            'confirmAllNotPlayed' => true, 'confirmedNotPlayedIds' => array_column($p['proposed_not_played'], 'id'),
            'legacyAnnulledIds' => $legacy, 'attestPastOrUndatedNotPlayed' => true,
        ];
    }

    private function withdraw(array $payload): void
    {
        $payload['actor'] = User::findOrFail($payload['actor']);
        app(CategoryEntryWithdrawalService::class)->confirm(...$payload);
    }

    private function writerPayload(array $f, string $operation): array
    {
        return [
            'operation' => $operation, 'match' => $f['match']?->id,
            'user' => match ($operation) {
                'report', 'request' => $f['players'][0]->user_id,
                'confirm' => $f['players'][1]->user_id,
                default => $f['admin']->id,
            },
            'venue' => $f['venue']->id,
        ];
    }

    private function writerSnapshot(): array
    {
        $snapshot = [];
        foreach (['category_entries', 'teams', 'team_members', 'rounds', 'game_matches', 'match_result_reports',
            'match_reschedule_requests', 'category_entry_withdrawals', 'category_entry_withdrawal_matches'] as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }

        return $snapshot;
    }
}
