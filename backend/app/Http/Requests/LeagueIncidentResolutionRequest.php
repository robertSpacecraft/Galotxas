<?php

namespace App\Http\Requests;

use App\Services\LeagueIncident\LeagueIncidentEvidence;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class LeagueIncidentResolutionRequest extends FormRequest
{
    public function rules(): array
    {
        $rules = [
            'match_id' => ['required', 'integer', 'min:1'],
            'type' => ['required', Rule::in(LeagueIncidentEvidence::TYPES)],
        ];
        if ($this->routeIs('admin.categories.league-incidents.confirm')) {
            $rules += [
                'reason' => ['required', 'string', 'max:2000', 'regex:/[^\s]/u'],
                'digest' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
                'evidence_ids' => ['required', 'array', 'min:1'],
                'evidence_ids.*' => ['integer', 'min:1', 'distinct'],
            ];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'Indica el motivo de la resolución.',
            'reason.regex' => 'Indica el motivo de la resolución.',
            'reason.max' => 'El motivo puede tener hasta 2.000 caracteres.',
            'digest.required' => 'Vuelve a abrir la previsualización.',
            'digest.regex' => 'Vuelve a abrir la previsualización.',
            'evidence_ids.required' => 'Vuelve a abrir la previsualización.',
        ];
    }
}
