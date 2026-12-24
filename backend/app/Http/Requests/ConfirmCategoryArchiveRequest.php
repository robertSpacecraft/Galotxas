<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ConfirmCategoryArchiveRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:1000', 'regex:/[^\s]/u'],
            'digest' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'Indica el motivo de la operación.',
            'reason.regex' => 'Indica el motivo de la operación.',
            'reason.max' => 'El motivo puede tener hasta 1.000 caracteres.',
            'digest.required' => 'Vuelve a abrir la previsualización.',
            'digest.regex' => 'Vuelve a abrir la previsualización.',
        ];
    }
}
