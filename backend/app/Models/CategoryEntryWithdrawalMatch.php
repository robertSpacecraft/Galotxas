<?php

namespace App\Models;

use App\Enums\GameMatchStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Match changed by a withdrawal, with the live values it had before the change.
 */
class CategoryEntryWithdrawalMatch extends Model
{
    public const NOT_PLAYED = 'not_played';

    public const LEGACY_ANNULLED = 'legacy_annulled';

    public $timestamps = false;

    protected $fillable = [
        'withdrawal_id',
        'game_match_id',
        'action',
        'previous_status',
        'previous_home_score',
        'previous_away_score',
        'previous_winner_entry_id',
        'previous_submitted_by',
        'previous_validated_by',
    ];

    protected $casts = [
        'previous_status' => GameMatchStatus::class,
        'previous_home_score' => 'integer',
        'previous_away_score' => 'integer',
    ];

    public function withdrawal(): BelongsTo
    {
        return $this->belongsTo(CategoryEntryWithdrawal::class, 'withdrawal_id');
    }

    public function gameMatch(): BelongsTo
    {
        return $this->belongsTo(GameMatch::class);
    }
}
