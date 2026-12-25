<?php

namespace App\Http\Requests\Admin;

use App\Enums\UserRole;
use App\Services\MatchWritePrecondition;
use Illuminate\Foundation\Http\FormRequest;

class ResolveMatchConflictRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null
            && $user->role === UserRole::ADMIN->value
            && $user->active;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'write_precondition' => MatchWritePrecondition::RULES,
            'home_score' => ['required', 'integer', 'min:0'],
            'away_score' => ['required', 'integer', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'write_precondition.required' => 'Recarga el formulario: falta la precondición de escritura.',
            'write_precondition.string' => 'Recarga el formulario: la precondición de escritura no es válida.',
            'write_precondition.regex' => 'Recarga el formulario: la precondición de escritura no es válida.',
        ];
    }
}
