<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\AssertsNotifications;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;

/** 6.D-G3, G2-N1: the first read date survives simultaneous writes from other connections. */
class NotificationReadConcurrencyTest extends TestCase
{
    use AssertsNotifications;
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    private const URL = '/api/v1/me/notifications';

    /** Any later write uses the real clock, so it can never repeat this second by chance. */
    private const FIRST = '2026-01-02 03:04:05';

    private const UNTIL = '2026-01-01T00:00:00.000001Z';

    public static function races(): array
    {
        return [
            'two individual' => ['one', 'one', 2],
            'global first, individual waiting' => ['all', 'one', 1],
            'individual first, global waiting' => ['one', 'all', 1],
        ];
    }

    #[DataProvider('races')]
    public function test_a_waiting_write_never_replaces_the_first_read_date(string $first, string $waiting, int $workers): void
    {
        $user = User::factory()->create(['active' => true]);
        $other = User::factory()->create(['active' => true]);
        $this->deliver('evento', $user->id);
        $this->deliver('evento', $other->id);
        DB::table('notifications')->update(['created_at' => '2026-01-01 00:00:00.000001']);
        $id = DB::table('notifications')->where('notifiable_id', $user->id)->value('id');
        $requests = ['one' => ['PATCH', self::URL."/{$id}/read", []], 'all' => ['POST', self::URL.'/read-all', ['until' => self::UNTIL]]];

        $finished = $this->raceFor('notifications', $id, ['user' => $user->id, 'request' => $requests[$waiting]], $workers, function () use ($user, $requests, $first): void {
            $this->travelTo(self::FIRST);
            $this->send($user, ...$requests[$first])->assertOk();
            $this->travelBack();
        });

        $this->assertSame(self::FIRST, CarbonImmutable::parse(DB::table('notifications')->where('id', $id)->value('read_at'))->format('Y-m-d H:i:s'));
        $this->assertSame(1, $other->unreadNotifications()->count());
        foreach ($finished as $worker) {
            $this->assertStringContainsString('status:200', $worker->getOutput());
            $this->assertStringContainsString($waiting === 'one' ? '"read_at":"2026-01-02T03:04:05' : '"unread_count":0', $worker->getOutput());
        }
    }

    private function send(User $user, string $method, string $url, array $body): TestResponse
    {
        return $this->actingAs($user)->json($method, $url, $body);
    }
}
