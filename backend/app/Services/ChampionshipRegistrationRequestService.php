<?php

namespace App\Services;

use App\Enums\ChampionshipRegistrationPaymentStatus;
use App\Enums\ChampionshipRegistrationRequestStatus;
use App\Exceptions\CategoryArchivedException;
use App\Models\Championship;
use App\Models\ChampionshipRegistrationRequest;
use App\Models\User;
use App\Services\Notifications\RegistrationNotifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ChampionshipRegistrationRequestService
{
    public function __construct(private readonly RegistrationNotifier $notifier) {}

    public function submit(
        Championship $championship,
        User $user,
        ?int $suggestedCategoryId = null,
        ?string $comment = null
    ): ChampionshipRegistrationRequest {
        $player = $user->player;

        if (!$player) {
            throw new InvalidArgumentException('El usuario autenticado no tiene un perfil de jugador asociado.');
        }

        if (!$championship->registrationIsOpen()) {
            throw new InvalidArgumentException('Las inscripciones de este campeonato no están abiertas.');
        }

        if ($suggestedCategoryId === null) {
            return $this->createRequest($championship, $user, $player->id, null, $comment);
        }

        return DB::transaction(function () use ($championship, $user, $player, $suggestedCategoryId, $comment): ChampionshipRegistrationRequest {
            // The request INSERT also references Championship. Own the parent
            // before Category, as archive and deletion already do.
            $current = Championship::query()->lockForUpdate()->findOrFail($championship->id);
            if (! $current->registrationIsOpen()) {
                throw new InvalidArgumentException('Las inscripciones de este campeonato no están abiertas.');
            }
            $category = $current->categories()->whereKey($suggestedCategoryId)->lockForUpdate()->first();
            if (! $category) {
                throw new InvalidArgumentException('La categoría sugerida no pertenece a este campeonato.');
            }
            CategoryArchivedException::assertActive($category);

            return $this->createRequest($current, $user, $player->id, $suggestedCategoryId, $comment);
        });
    }

    private function createRequest(
        Championship $championship,
        User $user,
        int $playerId,
        ?int $suggestedCategoryId,
        ?string $comment,
    ): ChampionshipRegistrationRequest {
        $existing = ChampionshipRegistrationRequest::query()
            ->where('championship_id', $championship->id)
            ->where('player_id', $playerId)
            ->exists();

        if ($existing) {
            throw new InvalidArgumentException('Ya existe una solicitud de inscripción para este campeonato.');
        }

        return ChampionshipRegistrationRequest::query()->create([
            'championship_id' => $championship->id,
            'user_id' => $user->id,
            'player_id' => $playerId,
            'suggested_category_id' => $suggestedCategoryId,
            'status' => ChampionshipRegistrationRequestStatus::PENDING->value,
            'payment_status' => ChampionshipRegistrationPaymentStatus::PENDING->value,
            'comment' => $comment,
        ])->load([
            'championship',
            'user',
            'player.user',
            'suggestedCategory',
        ]);
    }

    public function approve(ChampionshipRegistrationRequest $request, ?User $actor = null): ChampionshipRegistrationRequest
    {
        return $this->decide($request, ChampionshipRegistrationRequestStatus::APPROVED, $actor);
    }

    public function reject(ChampionshipRegistrationRequest $request, ?User $actor = null): ChampionshipRegistrationRequest
    {
        return $this->decide($request, ChampionshipRegistrationRequestStatus::REJECTED, $actor);
    }

    public function markAsPending(ChampionshipRegistrationRequest $request): ChampionshipRegistrationRequest
    {
        $this->transition($request, ChampionshipRegistrationRequestStatus::PENDING);

        return $this->current($request);
    }

    /** Each request commits on its own, as before; the notifications share one delivery. */
    public function approveAllPending(Championship $championship, ?User $actor = null): void
    {
        $approved = [];
        try {
            $pending = ChampionshipRegistrationRequest::query()->where('championship_id', $championship->id)
                ->where('status', ChampionshipRegistrationRequestStatus::PENDING->value)->orderBy('id')->get();
            foreach ($pending as $request) {
                if ($this->transition($request, ChampionshipRegistrationRequestStatus::APPROVED)) {
                    $approved[] = $request;
                }
            }
        } finally {
            // An interrupted batch still reports what it did confirm.
            $this->notifier->decided($approved, ChampionshipRegistrationRequestStatus::APPROVED, $actor);
        }
    }

    private function decide(ChampionshipRegistrationRequest $request, ChampionshipRegistrationRequestStatus $status, ?User $actor): ChampionshipRegistrationRequest
    {
        if ($this->transition($request, $status)) {
            $this->notifier->decided([$request], $status, $actor);
        }

        return $this->current($request);
    }

    /** Whether this call changed the stored status; the row lock lets only one concurrent call say so. */
    private function transition(ChampionshipRegistrationRequest $request, ChampionshipRegistrationRequestStatus $status): bool
    {
        return DB::transaction(function () use ($request, $status): bool {
            $locked = ChampionshipRegistrationRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($locked->status === $status) {
                return false;
            }
            $locked->update(['status' => $status->value]);

            return true;
        });
    }

    private function current(ChampionshipRegistrationRequest $request): ChampionshipRegistrationRequest
    {
        return $request->fresh([
            'championship',
            'user',
            'player.user',
            'suggestedCategory',
        ]);
    }
}
