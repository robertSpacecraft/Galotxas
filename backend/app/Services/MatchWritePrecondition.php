<?php

namespace App\Services;

use App\Exceptions\StaleMatchWritePreconditionException;
use App\Models\GameMatch;
use App\Services\CupCompetition\CupMatchSportingState;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class MatchWritePrecondition
{
    public const RULES = ['required', 'string', 'regex:/^gmrs1\.[0-9a-f]{64}$/D'];

    public function __construct(private readonly GameMatchResultRevisionWriter $revisions) {}

    /** @return Collection<int, MatchFormSnapshot> */
    public function forms(iterable $ids, array $relations = []): Collection
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
            throw new LogicException('La lectura de formularios requiere un snapshot raíz propio.');
        }
        $pdo = $connection->getPdo();
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');

        return $connection->transaction(function () use ($connection, $pdo, $ids, $relations): Collection {
            if ($connection->getPdo() !== $pdo) {
                throw new LogicException('La conexión cambió al iniciar el snapshot.');
            }

            return CupMatchSportingState::select(GameMatch::query())->whereKey(collect($ids)->all())->with(array_unique([
                'round.category.championship', ...$relations,
            ]))->get()->mapWithKeys(function (GameMatch $match): array {
                $token = $this->token($match, false);
                $match->setAttribute('write_precondition', $token);

                return [$match->id => new MatchFormSnapshot($match, $token)];
            });
        });
    }

    public function form(int $id, array $relations = []): MatchFormSnapshot
    {
        return $this->forms([$id], $relations)->get($id) ?? throw (new ModelNotFoundException)->setModel(GameMatch::class, [$id]);
    }

    public function assertCurrent(GameMatch $lockedMatch, ?string $supplied): void
    {
        if ($supplied === null || preg_match('/^gmrs1\.[0-9a-f]{64}$/D', $supplied) !== 1) {
            throw ValidationException::withMessages(['write_precondition' => 'La precondición de escritura es obligatoria y debe tener formato gmrs1 válido.']);
        }
        if (! hash_equals($this->token($lockedMatch, true), $supplied)) {
            throw new StaleMatchWritePreconditionException;
        }
    }

    /** Internal projection; caller owns either a coherent read snapshot or mutation locks. */
    public function token(GameMatch $match, bool $lock): string
    {
        $state = $this->revisions->state($match, $lock);
        $head = $this->revisions->head($match, $state, $lock);
        $read = function (Builder $query, array $columns, array $integers = []) use ($lock): array {
            return ($lock ? $query->lockForUpdate() : $query)->orderBy('id')->get($columns)->map(function ($object) use ($integers): array {
                $row = (array) $object;
                foreach ($integers as $key) {
                    $row[$key] = $row[$key] === null ? null : (int) $row[$key];
                }

                return $row;
            })->all();
        };
        $calendar = $read(DB::table('game_matches')->where('id', $match->id), ['id', 'venue_id', 'scheduled_date'], ['id', 'venue_id']);
        $round = $read(DB::table('rounds')->where('id', $state['round_id']), ['id', 'category_id', 'type', 'phase', 'stage'], ['id', 'category_id']);
        $entries = $read(DB::table('category_entries')->whereIn('id', [$state['home_entry_id'], $state['away_entry_id']]), ['id', 'category_id', 'status'], ['id', 'category_id']);
        $withdrawals = $read(DB::table('category_entry_withdrawals')->whereIn('category_entry_id', [$state['home_entry_id'], $state['away_entry_id']]), ['id', 'category_entry_id', 'confirmed_digest'], ['id', 'category_entry_id']);
        $evidence = $read(DB::table('category_entry_withdrawal_matches')->where('game_match_id', $match->id), ['id', 'withdrawal_id', 'game_match_id', 'action', 'previous_status', 'previous_home_score', 'previous_away_score', 'previous_winner_entry_id', 'previous_submitted_by', 'previous_validated_by'], ['id', 'withdrawal_id', 'game_match_id', 'previous_home_score', 'previous_away_score', 'previous_winner_entry_id', 'previous_submitted_by', 'previous_validated_by']);
        $requests = $read(DB::table('match_reschedule_requests')->where('game_match_id', $match->id), ['id', 'user_id', 'player_id', 'side', 'requested_scheduled_date', 'requested_venue_id', 'status'], ['id', 'user_id', 'player_id', 'requested_venue_id']);

        return 'gmrs1.'.ResultRevisionCanonicalJson::digest([
            'schema' => 'game-match-administrative-write-precondition-v1', 'state' => $state,
            'revision_head' => $head === null ? null : ['sequence' => $head['revision_sequence'], 'digest' => $head['revision_digest']],
            'calendar' => $calendar, 'round' => $round,
            'championship_type' => $match->round->category->championship->type->value,
            'entries' => $entries, 'withdrawals' => $withdrawals, 'withdrawal_evidence' => $evidence, 'requests' => $requests,
        ]);
    }
}
