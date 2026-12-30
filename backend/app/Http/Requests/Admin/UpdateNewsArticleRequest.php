<?php

namespace App\Http\Requests\Admin;

use App\Enums\NewsArticleStatus;
use App\Services\NewsBlockDocument;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class UpdateNewsArticleRequest extends NewsArticleDataRequest
{
    private ?NewsBlockDocument $document = null;

    public function rules(): array
    {
        $rules = parent::rules();

        if ($this->article()?->usesBlocks()) {
            // The projection stored in `body` is generated, never received.
            unset($rules['body']);
            $rules['document'] = ['required', 'string'];
            $rules['edit_version'] = ['required', 'integer', 'min:1'];
        }

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);

        $validator->after(function (Validator $validator): void {
            if (! $this->article()?->usesBlocks() || $validator->errors()->hasAny(['document', 'edit_version'])) {
                return;
            }

            try {
                $this->document = NewsBlockDocument::fromJson($this->input('document'));
                $errors = $this->input('status') === NewsArticleStatus::PUBLISHED->value
                    ? $this->document->publicationErrors()
                    : [];
            } catch (ValidationException $exception) {
                $errors = $exception->errors();
            }

            foreach ($errors as $field => $messages) {
                foreach ((array) $messages as $message) {
                    $validator->errors()->add($field, $message);
                }
            }
        });
    }

    public function document(): ?NewsBlockDocument
    {
        return $this->document;
    }
}
