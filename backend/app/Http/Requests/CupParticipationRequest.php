<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class CupParticipationRequest extends FormRequest
{
    public function rules(): array
    {
        $rules = [
            'operation' => ['required', 'in:renunciation,withdrawal'],
            'entry_id' => ['required', 'integer', 'min:1'],
            'affected_player_id' => ['nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:2000', 'regex:/[^\s]/u'],
        ];
        if ($this->routeIs('admin.categories.cup-participation.confirm')) {
            $rules['digest'] = ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'Indica el motivo de la operación.',
            'reason.regex' => 'Indica el motivo de la operación.',
            'reason.max' => 'El motivo puede tener hasta 2.000 caracteres.',
            'digest.required' => 'Vuelve a abrir la previsualización.',
            'digest.regex' => 'Vuelve a abrir la previsualización.',
        ];
    }
}
