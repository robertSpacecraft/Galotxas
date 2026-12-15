<?php

namespace App\Services;

use App\Enums\ChampionshipRegistrationPaymentStatus;
use App\Enums\ChampionshipRegistrationRequestStatus;
use App\Exceptions\CategoryArchivedException;
use App\Models\Championship;
use App\Models\ChampionshipRegistrationRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ChampionshipRegistrationRequestService
{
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

    public function approve(ChampionshipRegistrationRequest $request): ChampionshipRegistrationRequest
    {
        $request->update([
            'status' => ChampionshipRegistrationRequestStatus::APPROVED->value,
        ]);

        return $request->fresh([
            'championship',
            'user',
            'player.user',
            'suggestedCategory',
        ]);
    }

    public function reject(ChampionshipRegistrationRequest $request): ChampionshipRegistrationRequest
    {
        $request->update([
            'status' => ChampionshipRegistrationRequestStatus::REJECTED->value,
        ]);

        return $request->fresh([
            'championship',
            'user',
            'player.user',
            'suggestedCategory',
        ]);
    }

    public function markAsPending(ChampionshipRegistrationRequest $request): ChampionshipRegistrationRequest
    {
        $request->update([
            'status' => ChampionshipRegistrationRequestStatus::PENDING->value,
        ]);

        return $request->fresh([
            'championship',
            'user',
            'player.user',
            'suggestedCategory',
        ]);
    }
}
