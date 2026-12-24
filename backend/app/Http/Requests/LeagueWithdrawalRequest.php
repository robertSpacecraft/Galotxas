<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class LeagueWithdrawalRequest extends FormRequest
{
    public function rules(): array
    {
        $rules = [
            'entry_id' => ['required', 'integer', 'min:1'],
            'affected_player_id' => ['nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:2000', 'regex:/[^\s]/u'],
            'legacy_annulled_ids' => ['nullable', 'array'],
            'legacy_annulled_ids.*' => ['integer', 'min:1', 'distinct'],
        ];
        if ($this->routeIs('admin.categories.league-withdrawals.confirm')) {
            $rules += [
                'digest' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
                // The collective declaration covers the complete proposed set.
                'confirm_all_not_played' => ['accepted'],
                'not_played_ids' => ['present', 'nullable', 'array'],
                'not_played_ids.*' => ['integer', 'min:1', 'distinct'],
                'attest_past_or_undated' => ['nullable', 'boolean'],
            ];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'Indica el motivo de la retirada.',
            'reason.regex' => 'Indica el motivo de la retirada.',
            'reason.max' => 'El motivo puede tener hasta 2.000 caracteres.',
            'digest.required' => 'Vuelve a abrir la previsualización.',
            'digest.regex' => 'Vuelve a abrir la previsualización.',
            'confirm_all_not_played.accepted' => 'Debes declarar que ninguno de los partidos propuestos se disputó.',
            'not_played_ids.present' => 'Vuelve a abrir la previsualización.',
        ];
    }

    /** @return list<int> */
    public function ids(string $key): array
    {
        return array_values(array_map('intval', $this->validated($key) ?? []));
    }
}
