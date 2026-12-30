<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Interior image of a block article. It is pending until the saved blocks cite it. */
class NewsArticleImage extends Model
{
    protected $fillable = [
        'image_key',
        'width',
        'height',
        'alt',
        'credit',
        'source',
        'rights_confirmed_at',
        'rights_confirmed_by',
    ];

    protected $hidden = [
        'image_key',
        'source',
        'rights_confirmed_at',
        'rights_confirmed_by',
    ];

    protected $casts = [
        'width' => 'integer',
        'height' => 'integer',
        'rights_confirmed_at' => 'immutable_datetime',
    ];

    public function newsArticle(): BelongsTo
    {
        return $this->belongsTo(NewsArticle::class);
    }
}
