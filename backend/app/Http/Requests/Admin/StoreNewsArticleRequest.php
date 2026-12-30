<?php

namespace App\Http\Requests\Admin;

use Illuminate\Support\Arr;

/** Reduced form: it only opens a draft; everything else is edited afterwards. */
class StoreNewsArticleRequest extends NewsArticleDataRequest
{
    public function rules(): array
    {
        return Arr::only(parent::rules(), ['title', 'excerpt']);
    }
}
