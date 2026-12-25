<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\GameMatch;
use App\Models\User;
use App\Services\MatchResultService;
use App\Services\MatchWritePrecondition;
use App\Services\VenueOccupancyPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesAccreditedCupFixture;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\TestCase;

/**
 * G0.5b-FIX2: a resolved Cup fixture keeps its date, but only a fixture that
 * still holds its court under the existing occupancy policy is published as
 * reserved. The policy, the resolution and the fixture itself are untouched.
 */
final class CupResolvedFixtureReservationTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesAccreditedCupFixture;
    use CreatesOfficialLeagueFixture;
    use DatabaseTruncation;

    #[DataProvider('statuses')]
    public function test_a_walkover_publishes_its_reservation_only_while_the_fixture_occupies_its_court(string $status, bool $reserved): void
    {
        [$category, $admin, $first, $second] = $this->accreditedCup();
        if ($status !== 'scheduled') {
            $this->setStatus($category, $first, $admin, $status);
        }
        $this->confirmCupWithdrawal($category, $admin, $first->home_entry_id);
        $resolved = $first->fresh();
        $this->assertSame($status, $resolved->status->value);
        $this->assertNotNull($resolved->scheduled_date);
        $this->assertNotNull($resolved->venue_id);
        $this->assertSame($reserved, app(VenueOccupancyPolicy::class)->occupies($resolved->status, $resolved->venue_id, $resolved->scheduled_date));
        $this->makePublic($category);

        $this->getJson("/api/v1/matches/{$first->id}")->assertOk()
            ->assertJsonPath('data.status', $status)
            ->assertJsonPath('data.cup_sporting_state', ['outcome' => 'walkover', 'playable' => false, 'winning_side' => 'away', 'venue_reserved' => $reserved])
            ->assertJsonPath('data.scheduled_date', fn ($date) => is_string($date));
        $schedule = collect($this->getJson("/api/v1/categories/{$category->id}/schedule")->assertOk()->json('data'))
            ->flatMap(fn (array $round): array => $round['matches']);
        $this->assertSame($reserved, $schedule->firstWhere('id', $first->id)['cup_sporting_state']['venue_reserved']);
        $this->assertTrue($schedule->firstWhere('id', $second->id)['cup_sporting_state']['venue_reserved'], 'Una semifinal pendiente y programada conserva su pista.');
        $this->assertSame($resolved->getRawOriginal(), $first->fresh()->getRawOriginal(), 'La lectura no altera el partido.');
    }

    public static function statuses(): array
    {
        return ['programado' => ['scheduled', true], 'aplazado' => ['postponed', false], 'cancelado' => ['cancelled', false]];
    }

    private function setStatus(Category $category, GameMatch $match, User $admin, string $status): void
    {
        app(MatchResultService::class)->updateFromAdmin($match, $category->id, CarbonImmutable::parse($match->getRawOriginal('scheduled_date')),
            $match->venue_id, $status, null, null, $admin, app(MatchWritePrecondition::class)->token($match->fresh(), false));
    }

    private function makePublic(Category $category): void
    {
        $category->championship->season->forceFill(['is_public' => true])->save();
        $category->championship->forceFill(['is_public' => true])->save();
        $category->forceFill(['is_public' => true])->save();
    }
}
