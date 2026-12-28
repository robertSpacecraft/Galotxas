<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

class MarkClubUpdatesSeenRequest extends FormRequest
{
    /** Exactly the occurred_at published by the listing, whose sources store seconds. */
    private const FORMAT = 'Y-m-d\TH:i:s.u\Z';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['until' => ['required', 'string', 'regex:/^[1-9]\d{3}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.000000Z$/D', 'date_format:'.self::FORMAT]];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'until.required' => 'Indica la novedad más reciente que se ha mostrado.',
            'until.*' => 'La referencia debe ser la fecha de una novedad, sin modificar.',
        ];
    }

    public function until(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat(self::FORMAT, $this->validated('until'), 'UTC');
    }
}
