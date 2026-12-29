<?php

namespace App\Models;

use App\Enums\NewsBlockType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NewsBlock extends Model
{
    protected $fillable = [
        'type',
        'sort_order',
        'data',
    ];

    protected $casts = [
        'type' => NewsBlockType::class,
        'sort_order' => 'integer',
        'data' => 'array',
    ];

    public function newsArticle(): BelongsTo
    {
        return $this->belongsTo(NewsArticle::class);
    }
}
