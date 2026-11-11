<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Evidence of a competitive withdrawal (G0.2a). Its entry carries the
 * `withdrawn` status; the pairing is maintained by the withdrawal service, not
 * by the database. Only the internal withdrawal service writes these rows;
 * there is no operational caller until the remaining withdrawal gates close.
 */
class CategoryEntryWithdrawal extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'category_entry_id',
        'actor_user_id',
        'affected_player_id',
        'reason',
        'confirmed_digest',
        'withdrawn_at',
    ];

    protected $casts = [
        'withdrawn_at' => 'datetime',
    ];

    public function entry(): BelongsTo
    {
        return $this->belongsTo(CategoryEntry::class, 'category_entry_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function affectedPlayer(): BelongsTo
    {
        return $this->belongsTo(Player::class, 'affected_player_id');
    }

    public function matches(): HasMany
    {
        return $this->hasMany(CategoryEntryWithdrawalMatch::class, 'withdrawal_id');
    }
}
