<?php

namespace App\Services;

use App\Enums\GameMatchStatus;
use App\Exceptions\VenueOccupancyConflictException;
use App\Models\GameMatch;
use App\Models\Venue;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use PDOException;

class VenueOccupancyService
{
    private const OCCUPANCY_SECONDS = 3600;

    public const UNIQUE_INDEX = 'game_matches_venue_occupancy_unique';

    public const GENERATED_COLUMN = 'occupancy_guard';

    /** Exact installed definition of the occupancy UNIQUE, in key order. */
    public const UNIQUE_COLUMNS = ['venue_id', 'scheduled_date', self::GENERATED_COLUMN];

    public function __construct(
        private readonly VenueOccupancyPolicy $policy,
        private readonly MatchScheduleTimePolicy $timePolicy,
    ) {}

    /**
     * @return EloquentCollection<int, Venue>
     */
    public function lockAllVenues(): EloquentCollection
    {
        $this->assertInsideTransaction();

        return Venue::query()
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * Lock every origin/destination Venue in one deterministic batch.
     *
     * @param  iterable<int|null>  $venueIds
     * @return EloquentCollection<int, Venue>
     */
    public function lockVenues(iterable $venueIds): EloquentCollection
    {
        $this->assertInsideTransaction();

        $ids = collect($venueIds)
            ->filter(static fn ($id): bool => $id !== null)
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->sort()
            ->values();

        if ($ids->isEmpty()) {
            return new EloquentCollection;
        }

        /** @var EloquentCollection<int, Venue> $venues */
        $venues = Venue::query()
            ->whereKey($ids->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($venues->count() !== $ids->count()) {
            throw new InvalidArgumentException('La pista seleccionada no existe.');
        }

        return $venues;
    }

    public function assertTargetCanBePersisted(
        GameMatch $lockedMatch,
        ?CarbonInterface $scheduledAt,
        ?int $venueId,
        GameMatchStatus|string|null $status,
    ): void {
        $this->lockVenues([$lockedMatch->venue_id, $venueId]);

        $targetOccupies = $this->policy->occupies($status, $venueId, $scheduledAt);

        if (! $targetOccupies) {
            return;
        }

        $keepsCurrentOccupancy = $this->policy->occupies(
            $lockedMatch->status,
            $lockedMatch->venue_id,
            $lockedMatch->scheduled_date,
        )
            && (int) $lockedMatch->venue_id === $venueId
            && $lockedMatch->scheduled_date->equalTo($scheduledAt);

        if ($keepsCurrentOccupancy) {
            return;
        }

        $this->timePolicy->assertCanonicalStart($scheduledAt);
        $this->assertAvailable($lockedMatch->id, $scheduledAt, $venueId);
    }

    public function assertSoftAvailable(
        GameMatch $match,
        CarbonInterface $scheduledAt,
        int $venueId,
    ): void {
        $this->timePolicy->assertCanonicalStart($scheduledAt);
        $this->assertAvailable($match->id, $scheduledAt, $venueId);
    }

    /**
     * @param  list<array{venue_id: int, scheduled_at: CarbonInterface}>  $slots
     * @return list<array{venue_id: int, scheduled_at: CarbonInterface}>
     */
    public function availableSlots(array $slots): array
    {
        if ($slots === []) {
            return [];
        }

        $venueIds = collect($slots)->pluck('venue_id')->unique()->values()->all();
        $slotStarts = collect($slots)
            ->pluck('scheduled_at')
            ->sortBy(static fn (CarbonInterface $date): int => $date->getTimestamp())
            ->values();
        $windowStart = $slotStarts->first()->copy()->subHour();
        $windowEnd = $slotStarts->last()->copy()->addHour();

        $occupied = GameMatch::query()
            ->whereIn('venue_id', $venueIds)
            ->where('scheduled_date', '>', $windowStart->format('Y-m-d H:i:s'))
            ->where('scheduled_date', '<', $windowEnd->format('Y-m-d H:i:s'))
            ->whereIn('status', VenueOccupancyPolicy::OCCUPYING_STATUSES)
            ->get(['venue_id', 'scheduled_date'])
            ->groupBy('venue_id');

        return array_values(array_filter(
            $slots,
            fn (array $slot): bool => $occupied
                ->get($slot['venue_id'], collect())
                ->doesntContain(
                    fn (GameMatch $match): bool => $this->intervalsOverlap(
                        $match->scheduled_date,
                        $slot['scheduled_at']
                    )
                )
        ));
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    public function withConflictTranslation(Closure $write): mixed
    {
        try {
            return $write();
        } catch (QueryException $exception) {
            throw $this->conflictFrom($exception) ?? $exception;
        }
    }

    public function conflictFrom(QueryException $exception): ?VenueOccupancyConflictException
    {
        return $this->isOccupancyViolation($exception)
            ? new VenueOccupancyConflictException($exception)
            : null;
    }

    /**
     * Driver proof only. Requires the original PDOException, SQLSTATE 23000,
     * errno 1062 and MariaDB's own ER_DUP_ENTRY text whose final key is this
     * index. The SQL, bindings and the duplicated value are never trusted: the
     * key is anchored at the end of the driver text, after any value.
     * MariaDB 11.4 does not qualify the key with its table; whether that name
     * is unambiguous is a property of the installed schema, verified apart by
     * installedIndexIsUnambiguous().
     */
    public function isOccupancyViolation(QueryException $exception): bool
    {
        $driver = $exception->getPrevious();
        if (! $driver instanceof PDOException || ! is_array($driver->errorInfo)
            || $exception->errorInfo !== $driver->errorInfo) {
            return false;
        }
        [$state, $errno, $text] = array_pad($driver->errorInfo, 3, null);

        return $state === '23000' && $errno === 1062 && is_string($text)
            && preg_match("/\\ADuplicate entry '.*' for key '"
                .preg_quote(self::UNIQUE_INDEX, '/')."'\\z/s", $text) === 1;
    }

    /**
     * Installed-schema proof, read-only: within the connection's database the
     * key name designates exactly the game_matches UNIQUE on UNIQUE_COLUMNS and
     * nothing else. Never call it inside a write unit: an E6 unit is already
     * poisoned after its SQL failure and legacy translations must not add I/O.
     */
    public function installedIndexIsUnambiguous(ConnectionInterface $connection): bool
    {
        $rows = $connection->select(
            'SELECT TABLE_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME FROM information_schema.STATISTICS '
            .'WHERE TABLE_SCHEMA = DATABASE() AND INDEX_NAME = ? ORDER BY TABLE_NAME, SEQ_IN_INDEX',
            [self::UNIQUE_INDEX]
        );
        $actual = array_map(static fn (object $row): array => [
            (string) $row->TABLE_NAME, (int) $row->NON_UNIQUE, (int) $row->SEQ_IN_INDEX, (string) $row->COLUMN_NAME,
        ], $rows);
        $expected = array_map(static fn (string $column, int $position): array => [
            'game_matches', 0, $position + 1, $column,
        ], self::UNIQUE_COLUMNS, array_keys(self::UNIQUE_COLUMNS));

        return $actual === $expected;
    }

    private function assertAvailable(
        int $excludedMatchId,
        CarbonInterface $scheduledAt,
        int $venueId,
    ): void {
        $occupied = GameMatch::query()
            ->whereKeyNot($excludedMatchId)
            ->where('venue_id', $venueId)
            ->where(
                'scheduled_date',
                '>',
                $scheduledAt->copy()->subHour()->format('Y-m-d H:i:s')
            )
            ->where(
                'scheduled_date',
                '<',
                $scheduledAt->copy()->addHour()->format('Y-m-d H:i:s')
            )
            ->whereIn('status', VenueOccupancyPolicy::OCCUPYING_STATUSES)
            ->exists();

        if ($occupied) {
            throw new VenueOccupancyConflictException;
        }
    }

    private function intervalsOverlap(
        CarbonInterface $existingStart,
        CarbonInterface $targetStart,
    ): bool {
        $existingTimestamp = $existingStart->getTimestamp();
        $targetTimestamp = $targetStart->getTimestamp();

        return $existingTimestamp < $targetTimestamp + self::OCCUPANCY_SECONDS
            && $existingTimestamp + self::OCCUPANCY_SECONDS > $targetTimestamp;
    }

    private function assertInsideTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Los locks de ocupación de pistas requieren una transacción activa.');
        }
    }
}
