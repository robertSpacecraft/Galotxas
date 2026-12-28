<?php

namespace Tests\Feature;

use App\Exceptions\ScheduleGenerationException;
use App\Exceptions\VenueOccupancyConflictException;
use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\Championship;
use App\Models\GameMatch;
use App\Models\Round;
use App\Models\User;
use App\Models\Venue;
use App\Services\MatchRescheduleRequestService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PDO;
use Symfony\Component\Process\Process;
use Tests\Concerns\CreatesMatchResultWorkflow;
use Tests\Support\AncestorConcurrencyPdo;
use Tests\Support\MonotonicDeadline;
use Tests\TestCase;

class VenueOccupancyConcurrencyTest extends TestCase
{
    use CreatesMatchResultWorkflow;
    use DatabaseTruncation;

    private array $waitObservations = [];

    protected function tearDown(): void
    {
        try {
            $this->truncateTablesForAllConnections();
        } finally {
            parent::tearDown();
        }
    }

    public function test_two_matches_racing_for_one_free_slot_yield_exactly_one_controlled_winner(): void
    {
        [$first] = $this->matchAt('2026-10-01 17:00:00');
        [$second] = $this->matchAt('2026-10-01 18:00:00');
        $venue = Venue::factory()->create();
        $admin = User::factory()->admin()->create();

        [$firstOutcome, $secondOutcome] = $this->blockingRace(
            'admin_update',
            $this->adminPayload($first, $venue, $admin),
            'admin_update',
            $this->adminPayload($second, $venue, $admin),
            'for update',
        );

        $this->assertSame('ok', $firstOutcome['status']);
        $this->assertSame('exception', $secondOutcome['status']);
        $this->assertSame(VenueOccupancyConflictException::class, $secondOutcome['class']);
        $this->assertSame(VenueOccupancyConflictException::MESSAGE, $secondOutcome['message']);
        $this->assertSame(1, GameMatch::query()
            ->where('venue_id', $venue->id)
            ->where('scheduled_date', '2026-10-10 19:00:00')
            ->whereIn('status', ['scheduled', 'submitted', 'under_review', 'validated'])
            ->count());
    }

    public function test_released_to_occupying_race_yields_exactly_one_winner(): void
    {
        [$first] = $this->matchAt('2026-10-01 17:00:00', 'cancelled');
        [$second] = $this->matchAt('2026-10-01 18:00:00', 'postponed');
        $venue = Venue::factory()->create();
        $admin = User::factory()->admin()->create();

        [$firstOutcome, $secondOutcome] = $this->blockingRace(
            'admin_update',
            $this->adminPayload($first, $venue, $admin),
            'admin_update',
            $this->adminPayload($second, $venue, $admin),
            'for update',
        );

        $this->assertSame('ok', $firstOutcome['status']);
        $this->assertSame(VenueOccupancyConflictException::class, $secondOutcome['class']);
        $this->assertSame('postponed', $second->fresh()->status->value);
    }

    public function test_admin_and_participant_confirmation_race_for_one_slot(): void
    {
        [$adminMatch] = $this->matchAt('2026-10-01 17:00:00');
        [$participantMatch, $homePlayer, $awayPlayer] = $this->matchAt('2026-10-01 18:00:00');
        $venue = Venue::factory()->create();
        $admin = User::factory()->admin()->create();

        app(MatchRescheduleRequestService::class)->submitRequest(
            $participantMatch,
            $homePlayer->user,
            '2026-10-10',
            '19:00',
            $venue->id,
        );

        [$adminOutcome, $participantOutcome] = $this->blockingRace(
            'admin_update',
            $this->adminPayload($adminMatch, $venue, $admin),
            'confirm_reschedule',
            [
                'match_id' => $participantMatch->id,
                'user_id' => $awayPlayer->user_id,
            ],
            'for update',
        );

        $this->assertSame('ok', $adminOutcome['status']);
        $this->assertSame(VenueOccupancyConflictException::class, $participantOutcome['class']);
        $this->assertDatabaseHas('match_reschedule_requests', [
            'game_match_id' => $participantMatch->id,
            'status' => 'submitted',
        ]);
    }

    public function test_reversed_origin_destination_batches_serialize_without_deadlock(): void
    {
        $firstVenue = Venue::factory()->create();
        $secondVenue = Venue::factory()->create();

        [$firstOutcome, $secondOutcome] = $this->blockingRace(
            'lock_venues',
            ['venue_ids' => [$firstVenue->id, $secondVenue->id]],
            'lock_venues',
            ['venue_ids' => [$secondVenue->id, $firstVenue->id]],
            'for update',
        );

        $this->assertSame('ok', $firstOutcome['status']);
        $this->assertSame('ok', $secondOutcome['status']);
        $this->assertSame([$firstVenue->id, $secondVenue->id], $firstOutcome['venue_ids']);
        $this->assertSame([$firstVenue->id, $secondVenue->id], $secondOutcome['venue_ids']);
    }

    public function test_two_championship_generators_serialize_and_create_no_global_collision(): void
    {
        Venue::factory()->create(['court_number' => 2]);
        $firstCategory = $this->categoryWithEntries();
        $secondCategory = $this->categoryWithEntries();

        [$firstOutcome, $secondOutcome] = $this->blockingRace(
            'generate_league',
            ['championship_id' => $firstCategory->championship_id],
            'generate_league',
            ['championship_id' => $secondCategory->championship_id],
            'for update',
        );

        $this->assertSame('ok', $firstOutcome['status']);
        $this->assertSame('ok', $secondOutcome['status']);
        foreach ([$firstOutcome, $secondOutcome] as $leagueResult) {
            $this->assertSame(['begins' => 1, 'commits' => 1, 'rollbacks' => 0, 'physical_active' => false, 'level' => 0], $leagueResult['root']);
            $this->assertNotified(4, $leagueResult);
        }
        $occupying = GameMatch::query()
            ->whereIn('status', ['scheduled', 'submitted', 'under_review', 'validated'])
            ->get();
        $keys = $occupying->map(
            fn (GameMatch $match): string => $match->venue_id.'|'.$match->scheduled_date->format('Y-m-d H:i:s')
        );
        $this->assertCount($occupying->count(), $keys->unique());
        $this->assertCount(12, $occupying);
    }

    public function test_competing_championship_capacity_failure_leaves_no_partial_calendar(): void
    {
        Venue::factory()->create(['court_number' => 2]);
        $first = $this->categoryWithEntries();
        $second = $this->categoryWithEntries();
        foreach ([$first, $second] as $category) {
            CategoryEntry::factory()->count(6)->playerEntry()->create([
                'category_id' => $category->id,
                'status' => 'approved',
            ]);
        }

        [$winner, $loser] = $this->blockingRace(
            'generate_league', ['championship_id' => $first->championship_id],
            'generate_league', ['championship_id' => $second->championship_id],
            'for update',
        );
        $this->assertSame('ok', $winner['status']);
        $this->assertSame('exception', $loser['status']);
        $this->assertSame(ScheduleGenerationException::class, $loser['class']);
        $this->assertSame(['begins' => 1, 'commits' => 1, 'rollbacks' => 0, 'physical_active' => false, 'level' => 0], $winner['root']);
        $this->assertSame(['begins' => 1, 'commits' => 0, 'rollbacks' => 1, 'physical_active' => false, 'level' => 0], $loser['root']);
        $this->assertNotified(10, $winner);
        $this->assertNotified(0, $loser);
        $this->assertSame(0, $second->rounds()->count());
        $this->assertSame(45, GameMatch::query()->count());
    }

    public function test_two_generations_of_the_same_championship_serialize_full_replacement(): void
    {
        Venue::factory()->create(['court_number' => 2]);
        $category = $this->categoryWithEntries();
        $payload = ['championship_id' => $category->championship_id];
        [$first, $second] = $this->blockingRace(
            'generate_league', $payload, 'generate_league', $payload, 'for update',
        );
        $this->assertSame('ok', $first['status']);
        $this->assertSame('ok', $second['status']);
        foreach ([$first, $second] as $leagueResult) {
            $this->assertSame(['begins' => 1, 'commits' => 1, 'rollbacks' => 0, 'physical_active' => false, 'level' => 0], $leagueResult['root']);
        }
        // The replacement has the same participants, who already know about their calendar.
        $this->assertNotified(4, $first);
        $this->assertNotified(0, $second);
        $this->assertSame(3, $category->rounds()->count());
        $this->assertSame(6, GameMatch::count());
    }

    public function test_different_venues_do_not_create_a_false_concurrent_conflict(): void
    {
        [$first] = $this->matchAt('2026-10-01 17:00:00');
        [$second] = $this->matchAt('2026-10-01 18:00:00');
        $firstVenue = Venue::factory()->create();
        $secondVenue = Venue::factory()->create();
        $admin = User::factory()->admin()->create();
        $directory = $this->barrierDirectory();
        $firstProcess = $this->worker('admin_update', $this->adminPayload($first, $firstVenue, $admin), $directory, 'first', true);
        $secondProcess = $this->worker('admin_update', $this->adminPayload($second, $secondVenue, $admin), $directory, 'second', false);

        try {
            $firstProcess->start();
            $this->waitForMarker($directory.'/first.acted');
            $secondProcess->run();
            $this->assertTrue($secondProcess->isSuccessful(), $secondProcess->getErrorOutput());
            $this->assertSame('ok', $this->decodeOutcome($secondProcess)['status']);

            touch($directory.'/first.release');
            $firstProcess->wait();
            $this->assertTrue($firstProcess->isSuccessful(), $firstProcess->getErrorOutput());
            $this->assertSame('ok', $this->decodeOutcome($firstProcess)['status']);
        } finally {
            if ($firstProcess->isRunning()) {
                $firstProcess->stop(1);
            }
            File::deleteDirectory($directory);
        }
    }

    public function test_venue_delete_waits_for_an_acquisition_and_then_refuses_deletion(): void
    {
        [$match] = $this->matchAt('2026-10-01 17:00:00');
        $venue = Venue::factory()->create();
        $admin = User::factory()->admin()->create();

        [$writerOutcome, $deleteOutcome] = $this->blockingRace(
            'admin_update',
            $this->adminPayload($match, $venue, $admin),
            'delete_venue',
            ['venue_id' => $venue->id],
            'for update',
        );

        $this->assertSame('ok', $writerOutcome['status']);
        $this->assertSame('ok', $deleteOutcome['status']);
        $this->assertFalse($deleteOutcome['deleted']);
        $this->assertDatabaseHas('venues', ['id' => $venue->id]);
        $this->assertDatabaseHas('game_matches', [
            'id' => $match->id,
            'venue_id' => $venue->id,
            'scheduled_date' => '2026-10-10 19:00:00',
        ]);
    }

    public function test_venue_delete_does_not_take_a_reverse_lock_on_a_referencing_match(): void
    {
        [$match] = $this->matchAt('2026-10-01 17:00:00');
        $venueId = (int) $match->venue_id;
        $directory = $this->barrierDirectory();
        $matchLocker = $this->worker(
            'lock_match',
            ['match_id' => $match->id],
            $directory,
            'match_locker',
            true,
        );
        $venueDeleter = $this->worker(
            'delete_venue',
            ['venue_id' => $venueId],
            $directory,
            'venue_deleter',
            false,
        );

        try {
            $matchLocker->start();
            $this->waitForMarker($directory.'/match_locker.acted');
            $venueDeleter->start();
            $this->waitForMarker($directory.'/venue_deleter.acted');
            $venueDeleter->wait();

            $this->assertTrue($venueDeleter->isSuccessful(), $venueDeleter->getErrorOutput());
            $deleteOutcome = $this->decodeOutcome($venueDeleter);
            $this->assertSame('ok', $deleteOutcome['status']);
            $this->assertFalse($deleteOutcome['deleted']);

            touch($directory.'/match_locker.release');
            $matchLocker->wait();
            $this->assertTrue($matchLocker->isSuccessful(), $matchLocker->getErrorOutput());
            $this->assertSame('ok', $this->decodeOutcome($matchLocker)['status']);
            $this->assertDatabaseHas('venues', ['id' => $venueId]);
            $this->assertDatabaseHas('game_matches', [
                'id' => $match->id,
                'venue_id' => $venueId,
            ]);
        } finally {
            foreach ([$matchLocker, $venueDeleter] as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
            File::deleteDirectory($directory);
        }

        [$waitingMatch] = $this->matchAt('2026-10-02 18:00:00');
        $originalVenueId = (int) $waitingMatch->venue_id;
        $destination = Venue::factory()->create();
        $admin = User::factory()->admin()->create();
        $directory = $this->barrierDirectory();
        $venueDeleter = $this->worker(
            'delete_venue_after_barrier',
            ['venue_id' => $destination->id],
            $directory,
            'venue_deleter',
            false,
        );
        $writer = $this->worker(
            'admin_update',
            $this->adminPayload($waitingMatch, $destination, $admin),
            $directory,
            'writer',
            false,
        );

        try {
            $venueDeleter->start();
            $this->waitForMarker($directory.'/venue_deleter.venue_locked');
            $writer->start();
            $this->waitForMarker($directory.'/writer.before_action');
            $this->waitUntilBlocked('for update');
            touch($directory.'/venue_deleter.proceed');
            $venueDeleter->wait();
            $writer->wait();

            $this->assertTrue($venueDeleter->isSuccessful(), $venueDeleter->getErrorOutput());
            $this->assertTrue($writer->isSuccessful(), $writer->getErrorOutput());
            $this->assertTrue($this->decodeOutcome($venueDeleter)['deleted']);
            $writerOutcome = $this->decodeOutcome($writer);
            $this->assertSame('exception', $writerOutcome['status']);
            $this->assertSame(\InvalidArgumentException::class, $writerOutcome['class']);
            $this->assertSame('La pista seleccionada no existe.', $writerOutcome['message']);
            $this->assertDatabaseMissing('venues', ['id' => $destination->id]);
            $this->assertDatabaseHas('game_matches', [
                'id' => $waitingMatch->id,
                'venue_id' => $originalVenueId,
                'scheduled_date' => '2026-10-02 18:00:00',
            ]);
        } finally {
            foreach ([$venueDeleter, $writer] as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
            File::deleteDirectory($directory);
        }
    }

    public function test_two_cup_generators_serialize_and_choose_disjoint_slots(): void
    {
        $venue = Venue::factory()->create(['court_number' => 2]);
        $first = $this->categoryWithEntries();
        $second = $this->categoryWithEntries();
        [$winner, $next] = $this->cupOccupancyRace('generate_cup', $first, $second, $venue);
        $this->assertSame('ok', $winner['status'], json_encode($winner));
        $this->assertSame('ok', $next['status'], json_encode($next));
        foreach ([$winner, $next] as $cupResult) {
            $this->assertSame(['begins' => 1, 'commits' => 1, 'rollbacks' => 0, 'physical_active' => false, 'level' => 0], $cupResult['root']);
            $this->assertNotified(4, $cupResult);
        }
        $matches = GameMatch::orderBy('scheduled_date')->get();
        $this->assertCount(4, $matches);
        $this->assertSame(['17:00', '18:00', '19:00', '20:00'], $matches->map(fn ($m) => $m->scheduled_date->format('H:i'))->all());
        $this->assertSame(4, $matches->pluck('scheduled_date')->unique()->count());
    }

    public function test_competing_cup_finals_cannot_acquire_the_only_required_slot_or_leave_a_partial_pair(): void
    {
        $venue = Venue::factory()->create(['court_number' => 2]);
        $required = Venue::factory()->create(['court_number' => 4]);
        $first = $this->categoryWithEntries();
        $second = $this->categoryWithEntries();
        foreach ([$first, $second] as $category) {
            $category->update(['gender' => 'male', 'level' => 1]);
            $entries = $category->entries()->orderBy('id')->get();
            $semi = Round::factory()->create([
                'category_id' => $category->id, 'type' => 'cup', 'phase' => 'cup', 'stage' => 'semifinal',
            ]);
            foreach ([0, 2] as $i) {
                GameMatch::factory()->create([
                    'round_id' => $semi->id, 'home_entry_id' => $entries[$i]->id, 'away_entry_id' => $entries[$i + 1]->id,
                    'status' => 'validated', 'home_score' => 10, 'away_score' => 5,
                    'venue_id' => null, 'scheduled_date' => null,
                ]);
            }
        }
        [$winner, $loser] = $this->cupOccupancyRace('generate_cup_finals', $first, $second, $venue);
        $this->assertSame('ok', $winner['status'], json_encode($winner));
        $this->assertSame(['begins' => 1, 'commits' => 1, 'rollbacks' => 0, 'physical_active' => false, 'level' => 0], $winner['root']);
        $this->assertSame('exception', $loser['status']);
        $this->assertSame(ScheduleGenerationException::class, $loser['class']);
        $this->assertStringContainsString('No hay pistas permitidas libres para Final', $loser['message']);
        $this->assertSame(['begins' => 1, 'commits' => 0, 'rollbacks' => 1, 'physical_active' => false, 'level' => 0], $loser['root']);
        $this->assertNotified(4, $winner);
        $this->assertNotified(0, $loser);
        $this->assertSame(1, GameMatch::where('venue_id', $required->id)->where('scheduled_date', '2026-09-11 20:00:00')->count());
        $this->assertSame(3, $first->rounds()->count());
        $this->assertSame(1, $second->rounds()->count());
        $this->assertSame(6, GameMatch::count());
    }

    private function matchAt(string $scheduledDate, string $status = 'scheduled'): array
    {
        return $this->createSinglesResultMatch([
            'scheduled_date' => $scheduledDate,
            'status' => $status,
        ]);
    }

    private function categoryWithEntries(): Category
    {
        $championship = Championship::factory()->create([
            'type' => 'singles',
            'start_date' => '2026-07-03',
            'end_date' => '2026-09-11',
        ]);
        $category = Category::factory()->create([
            'championship_id' => $championship->id,
            'age_group' => 'open',
            'gender' => 'female',
            'level' => 2,
        ]);
        CategoryEntry::factory()->count(4)->playerEntry()->create([
            'category_id' => $category->id,
            'status' => 'approved',
        ]);

        return $category;
    }

    /** @return array<string, int|string> */
    private function adminPayload(GameMatch $match, Venue $venue, User $admin): array
    {
        return [
            'match_id' => $match->id,
            'category_id' => $match->round->category_id,
            'scheduled_date' => '2026-10-10 19:00:00',
            'venue_id' => $venue->id,
            'status' => 'scheduled',
            'admin_id' => $admin->id,
        ];
    }

    /**
     * @param  array<string, mixed>  $firstPayload
     * @param  array<string, mixed>  $secondPayload
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private function blockingRace(
        string $firstAction,
        array $firstPayload,
        string $secondAction,
        array $secondPayload,
        string $secondBlocksOn,
    ): array {
        $directory = $this->barrierDirectory();
        $first = $this->worker($firstAction, $firstPayload, $directory, 'first', true);
        $second = $this->worker($secondAction, $secondPayload, $directory, 'second', false);

        try {
            $first->start();
            $this->waitForMarker($directory.'/first.acted');
            $second->start();
            $this->waitForMarker($directory.'/second.before_action');
            $this->waitUntilBlocked($secondBlocksOn);

            touch($directory.'/first.release');
            $first->wait();
            $second->wait();

            $this->assertTrue($first->isSuccessful(), $first->getErrorOutput());
            $this->assertTrue($second->isSuccessful(), $second->getErrorOutput());

            return [$this->decodeOutcome($first), $this->decodeOutcome($second)];
        } finally {
            foreach ([$first, $second] as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
            File::deleteDirectory($directory);
        }
    }

    private function cupOccupancyRace(string $action, Category $firstCategory, Category $secondCategory, Venue $venue): array
    {
        $this->assertNotSame($firstCategory->championship_id, $secondCategory->championship_id);
        $directory = $this->barrierDirectory();
        $owner = $this->worker('lock_venues', ['venue_ids' => [$venue->id], 'cup_barrier' => true], $directory, 'owner', true);
        $first = $this->worker($action, ['category_id' => $firstCategory->id], $directory, 'first', true);
        $second = $this->worker($action, ['category_id' => $secondCategory->id], $directory, 'second', false);
        $initialMatches = GameMatch::count();
        try {
            $owner->start();
            $this->waitForMarker($directory.'/owner.acted');
            $first->start();
            $venueWait = $this->waitForCupLock($directory, 'owner', 'first', ['venues' => [$venue->id]]);
            $this->assertSame($initialMatches, GameMatch::count());
            touch($directory.'/owner.release');
            $this->assertSame(0, $owner->wait(), $owner->getErrorOutput());

            $this->waitForMarker($directory.'/first.acted');
            $second->start();
            // The second generator can be serialized earlier by the optimizer's
            // scan of the first generator's locked entries in a small fixture.
            $entries = $firstCategory->entries()->pluck('id')->all();
            $generationWait = $this->waitForCupLock($directory, 'first', 'second', [
                'venues' => [$venue->id], 'category_entries' => $entries,
            ]);
            $this->assertSame($initialMatches, GameMatch::count(), 'Uncommitted Cup matches must be invisible');
            touch($directory.'/first.release');
            $this->assertSame(0, $first->wait(), $first->getErrorOutput());
            $this->assertSame(0, $second->wait(), $second->getErrorOutput());

            $held = $this->decodeOutcome($owner);
            $winner = $this->decodeOutcome($first);
            $next = $this->decodeOutcome($second);
            $this->assertCupLockResolution($venueWait, $held, $winner);
            $this->assertCupLockResolution($generationWait, $winner, $next);

            return [$winner, $next];
        } finally {
            foreach ([$owner, $first, $second] as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
            File::deleteDirectory($directory);
        }
    }

    private function waitForCupLock(string $directory, string $owner, string $contender, array $expected): array
    {
        $observer = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'root', 'root_test', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $identities = [AncestorConcurrencyPdo::identity($observer)];
        foreach ([$owner, $contender] as $label) {
            $path = $directory.'/'.$label.'.identity';
            $this->waitForMarker($path);
            $identities[] = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        }
        foreach ($identities as $position => $identity) {
            $this->assertSame('galotxas_testing', $identity['db']);
            $this->assertSame($position === 0 ? 'root' : 'galotxas_test', explode('@', $identity['account'], 2)[0]);
            $this->assertSame(getenv('GALOTXAS_TEST_DB_HOSTNAME'), $identity['server']);
            $this->assertSame(3306, (int) $identity['port']);
            $this->assertMatchesRegularExpression('/^11\.4\..*MariaDB/i', $identity['version']);
        }
        [$monitor, $blocker, $requester] = array_map('intval', array_column($identities, 'connection'));
        $this->assertCount(3, array_unique([$monitor, $blocker, $requester]));
        $deadline = MonotonicDeadline::start(8);
        do {
            $waits = AncestorConcurrencyPdo::lockWaits($observer, $requester, $blocker);
            if ($waits !== []) {
                $lock = $waits[0];
                $observed = hrtime(true);
                fwrite(STDERR, "\nE6 Cup occupancy wait ".json_encode(['observer' => $monitor, 'lock' => $lock, 'observed_ns' => $observed], JSON_THROW_ON_ERROR)."\n");
                $this->assertMatchesRegularExpression('/^`galotxas_testing`\.\`[a-z_]+\`$/', $lock['lock_table']);
                $table = explode('`', $lock['lock_table'])[3];
                $this->assertArrayHasKey($table, $expected);
                $this->assertSame($lock['lock_table'], $lock['blocking_table']);
                $this->assertSame('PRIMARY', $lock['lock_index']);
                $this->assertSame($lock['lock_index'], $lock['blocking_index']);
                $this->assertContains($lock['lock_data'], array_map('strval', $expected[$table]));
                $this->assertSame($lock['lock_data'], $lock['blocking_data']);
                $this->assertStringStartsWith('X', $lock['blocking_mode']);
                $this->assertSame('READ COMMITTED', $lock['blocker_isolation']);
                $this->assertSame('READ COMMITTED', $lock['requester_isolation']);

                return [$lock, $table, $observed];
            }
            usleep(100000);
        } while ($deadline->isBefore());
        $this->fail('No InnoDB wait in the Cup occupancy race');
    }

    private function assertCupLockResolution(array $proof, array $blocker, array $requester): void
    {
        [$lock, $table, $observed] = $proof;
        $this->assertSame((int) $lock['blocker'], (int) $blocker['identity']['connection']);
        $this->assertSame((int) $lock['requester'], (int) $requester['identity']['connection']);
        $commit = end($blocker['events']);
        $this->assertSame('commit_ack', $commit['event']);
        $this->assertGreaterThan($observed, $commit['sent_ns']);
        $queries = array_values(array_filter($requester['locks'], static fn ($row) => isset($row['ack_ns'])
            && $row['sent_ns'] <= $observed && $row['ack_ns'] >= $commit['sent_ns']));
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('from `'.$table.'`', $queries[0]['sql']);
        $resolution = end($requester['events']);
        $this->assertFalse($resolution['physical']);
        fwrite(STDERR, "\nE6 Cup occupancy resolution ".json_encode([$blocker['root'], $requester['root'], $commit, $resolution], JSON_THROW_ON_ERROR)."\n");
    }

    /** @param array<string, mixed> $payload */
    private function worker(
        string $action,
        array $payload,
        string $directory,
        string $label,
        bool $holdAfterAction,
    ): Process {
        return new Process([
            PHP_BINARY,
            base_path('tests/Support/VenueOccupancyRaceWorker.php'),
            $action,
            json_encode($payload, JSON_THROW_ON_ERROR),
            $directory,
            $label,
            $holdAfterAction ? '1' : '0',
        ], base_path(), timeout: 40);
    }

    private function barrierDirectory(): string
    {
        $directory = sys_get_temp_dir().'/galotxas-venue-race-'.Str::uuid();
        File::makeDirectory($directory, 0700, true);

        return $directory;
    }

    private function waitUntilBlocked(string $needle): void
    {
        $ownConnection = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
        $this->waitObservations = [];
        $deadline = MonotonicDeadline::start(15);

        while ($deadline->isBefore()) {
            if ($this->hasStatement($needle, $ownConnection)) {
                usleep(400_000);

                if ($this->hasStatement($needle, $ownConnection)) {
                    $this->deadlineTiming($deadline, 'double PROCESSLIST', ['observations' => $this->waitObservations]);

                    return;
                }
            }

            usleep(50_000);
        }

        $timing = $this->deadlineTiming($deadline, 'PROCESSLIST timeout', ['observations' => $this->waitObservations]);
        $this->fail('El segundo proceso no llegó a bloquearse esperando la pista del primero. Consultas activas: '.json_encode(
            collect(DB::select('SHOW FULL PROCESSLIST'))->pluck('Info')->filter()->values()->all()
        ).$timing);
    }

    private function hasStatement(string $needle, int $ownConnection): bool
    {
        foreach (DB::select('SHOW FULL PROCESSLIST') as $row) {
            if ((int) $row->Id !== $ownConnection && str_contains(strtolower((string) $row->Info), $needle)) {
                $this->waitObservations[] = ['connection' => (int) $row->Id, 'observer' => $ownConnection,
                    'sql' => (string) $row->Info, 'monotonic_ns' => hrtime(true)];

                return true;
            }
        }

        return false;
    }

    private function waitForMarker(string $path): void
    {
        $deadline = MonotonicDeadline::start(20);

        while (! is_file($path)) {
            if ($deadline->isAtOrAfter()) {
                $this->fail('Timeout esperando la barrera '.$path.$this->deadlineTiming($deadline, 'marker timeout '.$path));
            }

            usleep(10_000);
        }
        $this->deadlineTiming($deadline, 'marker '.$path);
    }

    private function deadlineTiming(MonotonicDeadline $deadline, string $description, array $context = []): string
    {
        try {
            $elapsed = $deadline->elapsedSeconds();
            $timing = $deadline->snapshot();
            fwrite(STDERR, "\nH2-WAIT ".json_encode(['description' => $description, 'pid' => getmypid(),
                'clock' => $timing, ...$context], JSON_THROW_ON_ERROR)."\n");

            return '; monotonic='.$elapsed.'s; wall='.$timing['wall_elapsed_seconds'].'s';
        } catch (\Throwable $diagnostic) {
            try {
                @fwrite(STDERR, "\nH2-RECORDER-FAILURE ".$diagnostic::class."\n");
            } catch (\Throwable) {
                // A diagnostic must never replace the primary harness result.
            }

            return '';
        }
    }

    /** @return array<string, mixed> */
    /** ADR-065 A3: each notice has its own transaction, only after the operation's physical COMMIT. */
    private function assertNotified(int $accounts, array $outcome): void
    {
        $this->assertSame([], $outcome['delivery_failures']);
        $this->assertSame($accounts, array_sum(array_column($outcome['deliveries'], 'commits')));
        foreach ($outcome['deliveries'] as $delivery) {
            $this->assertFalse($delivery['physical_on_start']);
            $this->assertSame('commit_ack', $delivery['previous_event']);
            $this->assertSame([$delivery['begins'], 0], [$delivery['commits'], $delivery['rollbacks']]);
        }
    }

    private function decodeOutcome(Process $process): array
    {
        $outcome = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
        $this->assertNotSame('harness_error', $outcome['status'] ?? null, $process->getOutput());
        try {
            fwrite(STDERR, "\nH2-WORKER ".json_encode(['command' => $process->getCommandLine(),
                'stderr' => $process->getErrorOutput()], JSON_THROW_ON_ERROR)."\n");
        } catch (\Throwable $diagnostic) {
            try {
                @fwrite(STDERR, "\nH2-RECORDER-FAILURE ".$diagnostic::class."\n");
            } catch (\Throwable) {
                // Preserve the outcome even when evidence cannot be emitted.
            }
        }

        return $outcome;
    }
}
