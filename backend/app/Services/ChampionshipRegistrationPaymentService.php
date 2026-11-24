<?php

namespace App\Services;

use App\Models\ChampionshipRegistrationRequest;
use Illuminate\Support\Facades\DB;

final class ChampionshipRegistrationPaymentService
{
    public function update(int $requestId, int $championshipId, string $status): void
    {
        DB::transaction(function () use ($requestId, $championshipId, $status): void {
            $request = ChampionshipRegistrationRequest::query()->whereKey($requestId)
                ->where('championship_id', $championshipId)->lockForUpdate()->firstOrFail();
            $request->update(['payment_status' => $status]);
        }, 1);
    }
}
