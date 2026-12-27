<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

class MarkAllNotificationsReadRequest extends FormRequest
{
    /** Exactly the created_at published by the listing: UTC with microseconds. */
    public const LIMIT_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['until' => ['required', 'string', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/D', 'date_format:'.self::LIMIT_FORMAT]];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'until.required' => 'Indica hasta qué notificación quieres marcar como leídas.',
            'until.*' => 'El límite debe ser la fecha de creación de una notificación, sin modificar.',
        ];
    }

    public function limit(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat(self::LIMIT_FORMAT, $this->validated('until'), 'UTC');
    }
}
