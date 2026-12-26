<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class SubmitMatchResultRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'home_score' => ['required', 'integer', 'min:0'],
            'away_score' => ['required', 'integer', 'min:0'],
            // Mandatory only to establish a result directly; the service decides.
            'confirmed' => ['sometimes', 'boolean'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
