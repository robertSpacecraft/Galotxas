<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\AssertsNotifications;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;

class PurgeNotificationsCommandTest extends TestCase
{
    use AssertsNotifications;
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    public function test_it_simulates_by_default_and_deletes_only_with_the_exact_confirmation(): void
    {
        $user = User::factory()->create(['active' => true, 'email' => 'privado@example.test']);
        $dates = ['a' => '2026-05-31 10:00:00.000000', 'b' => '2026-05-31 23:59:59.999999', 'c' => '2026-06-01 00:00:00.000000', 'd' => '2026-06-02 10:00:00.000000'];
        foreach (array_keys($dates) as $event) {
            $this->deliver($event, $user->id, ['match_id' => 1]);
        }
        $rows = DB::table('notifications')->orderBy('created_at')->pluck('id')->all();
        foreach (array_values($dates) as $i => $date) {
            DB::table('notifications')->where('id', $rows[$i])->update(['created_at' => $date, 'read_at' => $i === 0 ? $date : null]);
        }

        $this->artisan('notifications:purge', ['--before' => '2026-06-01'])
            ->expectsOutputToContain('Notificaciones que se eliminarían: 2 (1 sin leer)')
            ->doesntExpectOutputToContain('privado@example.test')->assertSuccessful();
        $this->assertDatabaseCount('notifications', 4);
        $this->artisan('notifications:purge', ['--before' => '2026-06-01', '--confirm' => 'purge-notifications'])->assertFailed();
        $this->assertDatabaseCount('notifications', 4);

        $this->artisan('notifications:purge', ['--before' => '2026-06-01', '--confirm' => 'PURGE-NOTIFICATIONS', '--chunk' => '1'])
            ->expectsOutputToContain('Notificaciones eliminadas: 2 (previstas: 2, 1 sin leer)')->assertSuccessful();
        $this->assertEqualsCanonicalizing(array_slice($rows, 2), DB::table('notifications')->pluck('id')->all());
        $this->actingAs($user)->getJson('/api/v1/me/notifications')->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/me/notifications/unread-count')->assertJsonPath('data.unread_count', 2);
        $this->artisan('notifications:purge', ['--before' => '2026-06-01', '--confirm' => 'PURGE-NOTIFICATIONS'])
            ->expectsOutputToContain('Notificaciones eliminadas: 0')->assertSuccessful();
    }

    public static function invalidOptions(): array
    {
        return ['sin límite' => [[]], 'fecha imposible' => [['--before' => '2026-02-31']], 'formato' => [['--before' => '6 months ago']],
            'futura' => [['--before' => '2999-01-01']], 'lote' => [['--before' => '2026-06-01', '--chunk' => '0']]];
    }

    #[DataProvider('invalidOptions')]
    public function test_invalid_options_change_nothing(array $options): void
    {
        $this->deliver('evento', User::factory()->create(['active' => true])->id);
        DB::table('notifications')->update(['created_at' => '2020-01-01 00:00:00']);
        $this->artisan('notifications:purge', $options + ['--confirm' => 'PURGE-NOTIFICATIONS'])->assertFailed();
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_it_is_never_scheduled(): void
    {
        $this->assertStringNotContainsString('notifications:purge', collect(app(Schedule::class)->events())->pluck('command')->implode(' '));
    }
}
