<?php

namespace Tests\Feature;

use App\Enums\NotificationType;
use App\Exceptions\ScheduleGenerationException;
use App\Models\CategoryEntry;
use App\Models\CategoryEntryWithdrawal;
use App\Models\User;
use App\Models\Venue;
use App\Services\CategoryArchiveService;
use App\Services\CategoryEntryService;
use App\Services\CupCompetition\CupRenunciationService;
use App\Services\GenerateCupService;
use App\Services\GenerateLeagueScheduleService;
use App\Services\Notifications\CompetitionNotifier;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\AssertsNotifications;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesAccreditedCupFixture;
use Tests\Concerns\CreatesOfficialCupFixture;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\TestCase;

/** 6.D.3-b: league withdrawals, calendars and cup phases, with real commits. */
class CompetitionNotificationTest extends TestCase
{
    use AssertsNotifications;
    use CleansTruncatedDatabase;
    use CreatesAccreditedCupFixture;
    use CreatesOfficialCupFixture;
    use CreatesWithdrawalWriterFixtures;
    use DatabaseTruncation;

    private const WITHDRAWN = 'league.entry_withdrawn';

    private const CALENDAR = 'league.calendar_available';

    private const PHASE = 'cup.phase_qualified';

    public static function types(): array
    {
        return ['singles' => ['singles'], 'doubles' => ['doubles']];
    }

    #[DataProvider('types')]
    public function test_a_withdrawal_notifies_the_whole_category_once(string $type): void
    {
        $f = $this->writerFixture($type);
        CategoryEntry::factory()->playerEntry()->create(['category_id' => $f['category']->id, 'status' => 'pending']);
        $all = $this->accountsOf($f['entries']);
        $this->assertCount($type === 'singles' ? 4 : 8, $all);
        $inactive = array_pop($all);
        User::query()->whereKey($inactive)->update(['active' => false]);
        $payload = $this->withdrawalPayload($f);
        $this->assertNotSame([], $payload['confirmedNotPlayedIds']);

        $this->withdraw($payload);
        // Neither the cancelled fixtures nor each member of the pair add their own notice.
        $this->assertSame('cancelled', $f['match']->fresh()->status->value);
        $this->assertDelivered([self::WITHDRAWN => $all]);
        $withdrawal = DB::table('category_entry_withdrawals')->sole();
        $this->assertSame([['version' => 1, 'withdrawal_id' => $withdrawal->id]],
            DB::table('notifications')->pluck('data')->map(fn ($data) => json_decode($data, true))->unique()->values()->all());

        // An exact retry is not a new event, not even after a purge.
        $this->withdraw($payload);
        $this->assertDelivered([self::WITHDRAWN => $all]);
        DB::table('notifications')->delete();
        $this->withdraw($payload);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_whoever_executes_the_withdrawal_is_not_notified_and_a_reverted_one_notifies_nobody(): void
    {
        $f = $this->writerFixture();
        $f['players'][0]->user->forceFill(['role' => 'admin'])->save();
        $payload = ['actor' => $f['players'][0]->user_id] + $this->withdrawalPayload($f);
        $this->assertThrows(fn () => DB::transaction(function () use ($payload): void {
            $this->withdraw($payload);
            throw new RuntimeException('Reversión exterior.');
        }), RuntimeException::class);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('category_entry_withdrawals', 0);

        $this->withdraw($payload);
        $this->assertDelivered([self::WITHDRAWN => $this->accountsOf(array_slice($f['entries'], 1))]);
    }

    public function test_archiving_a_category_does_not_notify(): void
    {
        $f = $this->writerFixture();
        $archive = app(CategoryArchiveService::class);
        $archive->confirm($f['category'], 'archived', $f['admin'], 'Cierre administrativo', $archive->preview($f['category'], 'archived', $f['admin'])['digest']);
        $this->assertSame('postponed', $f['match']->fresh()->status->value);
        $this->assertDatabaseCount('notifications', 0);
    }

    #[DataProvider('types')]
    public function test_a_calendar_notifies_its_participants_only_the_first_time(string $type): void
    {
        $f = $this->writerFixture($type, withMatch: false);
        $f['category']->update(['is_public' => false]);
        CategoryEntry::factory()->playerEntry()->create(['category_id' => $f['category']->id, 'status' => 'pending']);
        $all = $this->accountsOf($f['entries']);
        $this->generate($f);
        $this->assertDelivered([self::CALENDAR => $all]);
        $this->generate($f);
        $this->assertDelivered([self::CALENDAR => $all]);
        // The replaced fixtures prove who already had it, also after a purge.
        DB::table('notifications')->delete();
        $this->generate($f);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_a_composition_change_notifies_only_who_joins(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $generator = app(GenerateLeagueScheduleService::class);
        $entries = app(CategoryEntryService::class);
        // Without a calendar there is nothing to announce.
        $early = $this->registeredPlayer($f['category']);
        $generator->changeComposition($f['category'], fn ($lock) => $entries->createForPlayer($lock, $early->id), $f['admin'], newPlayerIds: [$early->id]);
        $this->assertDatabaseCount('notifications', 0);
        $this->generate($f);
        $all = [...$this->accountsOf($f['entries']), $early->user_id];
        $this->assertDelivered([self::CALENDAR => $all]);

        $new = $this->registeredPlayer($f['category']);
        $this->assertThrows(fn () => $generator->changeComposition($f['category'], function ($lock) use ($entries, $new): never {
            $entries->createForPlayer($lock, $new->id);
            throw new RuntimeException('Fallo con el calendario anterior ya eliminado.');
        }, $f['admin'], newPlayerIds: [$new->id]));
        $this->assertDelivered([self::CALENDAR => $all]);

        $generator->changeComposition($f['category'], fn ($lock) => $entries->createForPlayer($lock, $new->id), $f['admin'], newPlayerIds: [$new->id]);
        $this->assertDelivered([self::CALENDAR => [...$all, $new->user_id]]);
    }

    public function test_a_failed_generation_notifies_nobody_and_a_failed_delivery_keeps_the_calendar(): void
    {
        $f = $this->writerFixture(withMatch: false);
        CategoryEntry::query()->whereKey(array_column(array_slice($f['entries'], 1), 'id'))->update(['status' => 'pending']);
        $this->assertThrows(fn () => $this->generate($f), ScheduleGenerationException::class);
        $this->assertDatabaseCount('notifications', 0);
        CategoryEntry::query()->where('category_id', $f['category']->id)->update(['status' => 'approved']);

        DB::unprepared("CREATE TRIGGER notifications_test_failure BEFORE INSERT ON notifications FOR EACH ROW SIGNAL SQLSTATE '45000'");
        try {
            $this->generate($f);
        } finally {
            DB::unprepared('DROP TRIGGER notifications_test_failure');
        }
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('game_matches', 6);
    }

    #[DataProvider('types')]
    public function test_cup_phases_notify_only_who_is_drawn_and_regenerations_are_silent(string $type): void
    {
        [$category, $admin, $first, $second] = $this->accreditedCup($type === 'doubles', 5);
        $cup = app(GenerateCupService::class);
        $semifinalists = $this->accountsOf(CategoryEntry::query()->whereKey([$first->home_entry_id, $first->away_entry_id, $second->home_entry_id, $second->away_entry_id])->get());
        $this->assertCount($type === 'doubles' ? 8 : 4, $semifinalists);
        $this->assertPhases($category->id, ['semifinal' => $semifinalists]);

        $cup->generateSemifinalsFromOfficialLeague($category, $admin);
        $cup->deleteCup($category);
        $cup->generateSemifinalsFromOfficialLeague($category, $admin);
        $this->assertPhases($category->id, ['semifinal' => $semifinalists]);
        DB::table('notifications')->delete();
        $cup->generateSemifinalsFromOfficialLeague($category, $admin);
        $this->assertDatabaseCount('notifications', 0);

        $this->assertThrows(fn () => $cup->generateFinals($category, $admin), ScheduleGenerationException::class);
        $this->assertDatabaseCount('notifications', 0);
        foreach ($this->cupFixtures($category, 'semifinal') as $match) {
            $this->cupResult($category, $match, $admin, target: $type === 'doubles' ? 12 : 10);
        }
        $cup->generateFinals($category, $admin);
        $expected = [];
        foreach (['final', 'third_place'] as $stage) {
            [$match] = $this->cupFixtures($category, $stage);
            $expected[$stage] = $this->accountsOf(CategoryEntry::query()->whereKey([$match->home_entry_id, $match->away_entry_id])->get());
        }
        $this->assertPhases($category->id, $expected);
        $cup->generateFinals($category, $admin);
        $this->assertPhases($category->id, $expected);
    }

    public function test_an_entry_withdrawn_from_the_cup_is_not_told_it_qualified(): void
    {
        [$category, $admin, $first, $second] = $this->accreditedCup();
        $this->confirmCupWithdrawal($category, $admin, $first->home_entry_id);
        $this->cupResult($category, $second, $admin);
        DB::table('notifications')->delete();
        app(GenerateCupService::class)->generateFinals($category, $admin);
        [$third] = $this->cupFixtures($category, 'third_place');
        $this->assertSame($first->home_entry_id, $third->home_entry_id);
        $accounts = fn (int ...$ids): array => $this->accountsOf(CategoryEntry::query()->whereKey($ids)->get());
        $this->assertPhases($category->id, ['final' => $accounts($first->away_entry_id, $second->home_entry_id), 'third_place' => $accounts($second->away_entry_id)]);
    }

    public function test_a_collective_delivery_shares_one_wait_and_reaches_everyone_available(): void
    {
        $f = $this->writerFixture('doubles');
        $payload = $this->withdrawalPayload($f);
        $all = $this->accountsOf($f['entries']);
        $blocker = $this->blockAccounts(array_slice($all, 0, 5));
        Log::spy();
        // The withdrawal itself locks those accounts, so only its delivery is measured here.
        $withdrawal = new CategoryEntryWithdrawal(['category_entry_id' => $f['entries'][0]->id]);
        $withdrawal->id = 1;
        $start = hrtime(true);
        app(CompetitionNotifier::class)->leagueEntryWithdrawn($withdrawal, $f['category']->id, $f['admin']);
        $seconds = (hrtime(true) - $start) / 1_000_000_000;
        $blocker->rollBack();

        $this->assertLessThan(10, $seconds, 'Cinco esperas acumuladas serían unos veinticinco segundos.');
        $this->assertDelivered([self::WITHDRAWN => array_slice($all, 5)]);
        Log::shouldHaveReceived('error')->times(5)->withArgs(fn (string $message, array $context): bool => $context['driver_code'] === 1205
            && array_keys($context) === ['type', 'event_id', 'exception', 'driver_code']);
        $this->withdraw($payload);
        $this->assertDatabaseCount('category_entry_withdrawals', 1);
    }

    public function test_one_league_generation_shares_the_wait_between_its_categories(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $sibling = $this->writerFixture(withMatch: false);
        $sibling['category']->update(['championship_id' => $f['category']->championship_id]);
        $all = [$this->accountsOf($f['entries']), $this->accountsOf($sibling['entries'])];
        // One blocked account in each category: two separate waits would take about ten seconds.
        $seconds = $this->secondsWithBlocked([$all[0][0], $all[1][0]], fn () => $this->generate($f));

        $this->assertLessThan(8, $seconds);
        $this->assertDatabaseCount('league_generation_manifests', 2);
        $this->assertDelivered([self::CALENDAR => [...array_slice($all[0], 1), ...array_slice($all[1], 1)]]);
    }

    public function test_one_cup_generation_shares_the_wait_between_its_phases(): void
    {
        [$category, $admin] = $this->accreditedCup();
        foreach ($this->cupFixtures($category, 'semifinal') as $match) {
            $this->cupResult($category, $match, $admin);
        }
        DB::table('notifications')->delete();
        [$first, $second] = $this->cupFixtures($category, 'semifinal');
        // Two entries of the same semifinal always meet in different phases.
        $blocked = $this->accountsOf(CategoryEntry::query()->whereKey([$first->home_entry_id, $first->away_entry_id])->get());
        $others = $this->accountsOf(CategoryEntry::query()->whereKey([$second->home_entry_id, $second->away_entry_id])->get());
        $seconds = $this->secondsWithBlocked($blocked, fn () => app(GenerateCupService::class)->generateFinals($category, $admin));

        $this->assertLessThan(8, $seconds);
        $this->assertCount(1, $this->cupFixtures($category, 'final'));
        $this->assertCount(1, $this->cupFixtures($category, 'third_place'));
        $this->assertDelivered([self::PHASE => $others]);
        $this->assertSame(['final', 'third_place'], DB::table('notifications')->pluck('data')
            ->map(fn ($data) => json_decode($data, true)['stage'])->sort()->values()->all());
    }

    /** G2-N6: the second generation finishes before the recipients of the first one are resolved. */
    public function test_consecutive_calendars_notify_the_entries_and_exclude_the_actor_of_each_one(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $new = $this->registeredPlayer($f['category']);
        $new->user->forceFill(['role' => 'admin', 'active' => true])->save();
        $firstActor = $f['players'][0]->user;
        $firstActor->forceFill(['role' => 'admin'])->save();

        $this->beforeDelivering(fn () => app(GenerateLeagueScheduleService::class)->changeComposition($f['category'],
            fn ($lock) => app(CategoryEntryService::class)->createForPlayer($lock, $new->id), $new->user, newPlayerIds: [$new->id]));
        $this->generate(['admin' => $firstActor] + $f);

        // The player who joins executes the second one: nobody is notified of their own action.
        $this->assertDatabaseCount('category_entries', 5);
        $this->assertDelivered([self::CALENDAR => $this->accountsOf(array_slice($f['entries'], 1))]);
    }

    public function test_consecutive_cup_draws_notify_the_entries_and_exclude_the_actor_of_each_one(): void
    {
        [$category, $admin, $entries] = $this->accreditedCup(count: 5, draw: false);
        $user = fn (int $entryId): User => CategoryEntry::query()->with('player.user')->findOrFail($entryId)->player->user;
        $drawn = fn (): array => collect($this->cupFixtures($category, 'semifinal'))->flatMap(fn ($match) => [$match->home_entry_id, $match->away_entry_id])->all();
        $original = [];

        $this->beforeDelivering(function () use ($category, $admin, $user, $drawn, $entries, &$original): void {
            $original = $drawn();
            [$reserve] = array_values(array_diff(collect($entries)->pluck('id')->all(), $original));
            app(GenerateCupService::class)->deleteCup($category);
            $renunciations = app(CupRenunciationService::class);
            $renunciations->confirm($category->id, $original[0], $admin, 'Renuncia', $renunciations->preview($category->id, $original[0])['digest']);
            $actor = $user($reserve);
            $actor->forceFill(['role' => 'admin', 'active' => true])->save();
            app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $actor);
            $this->assertContains($reserve, $drawn());
            $this->assertNotContains($original[0], $drawn());
        });
        app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $admin);
        $this->assertCount(4, $original);

        // The replacement generated the second draw; the first one still belongs to its four entries.
        $this->assertPhases($category->id, ['semifinal' => $this->accountsOf(CategoryEntry::query()->whereKey($original)->get())]);
    }

    /** Runs once, after the commit of the first operation and before its delivery. */
    private function beforeDelivering(callable $barrier): void
    {
        $this->app->instance(NotificationDispatcher::class, new class($barrier) extends NotificationDispatcher
        {
            private mixed $barrier;

            public function __construct(callable $barrier)
            {
                $this->barrier = $barrier;
            }

            public function afterCommitBatch(NotificationType $type, array $events, ?int $actorId = null): void
            {
                [$barrier, $this->barrier] = [$this->barrier, null];
                if ($barrier !== null) {
                    TestCase::assertSame(0, DB::transactionLevel());
                    $barrier();
                }
                parent::afterCommitBatch($type, $events, $actorId);
            }
        });
    }

    /** @param  list<int>  $blocked */
    private function secondsWithBlocked(array $blocked, callable $operation): float
    {
        $blocker = $this->blockAccounts($blocked);
        try {
            $start = hrtime(true);
            $operation();

            return (hrtime(true) - $start) / 1_000_000_000;
        } finally {
            $blocker->rollBack();
        }
    }

    /** @param  array<string, list<int>>  $expected  user ids by stage */
    private function assertPhases(int $categoryId, array $expected): void
    {
        $actual = [];
        foreach (DB::table('notifications')->where('type', self::PHASE)->orderBy('notifiable_id')->get() as $row) {
            $data = json_decode($row->data, true);
            $this->assertSame([1, $categoryId], [$data['version'], $data['category_id']]);
            $actual[$data['stage']][] = (int) $row->notifiable_id;
        }
        ksort($actual);
        ksort($expected);
        $this->assertSame($expected, $actual);
    }

    private function generate(array $f): void
    {
        foreach ([3, 4, 5] as $court) {
            Venue::query()->where('court_number', $court)->exists() || Venue::factory()->create(['court_number' => $court]);
        }
        app(GenerateLeagueScheduleService::class)->generate($f['category']->championship, $f['admin']);
    }
}
