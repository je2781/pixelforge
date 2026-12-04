<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CreditTransaction extends Model
{
    public const PURCHASE = 'purchase';

    /** Worst-case cost reserved when a generation is submitted. */
    public const HOLD = 'hold';

    /** The hold given back once the generation is final. */
    public const RELEASE = 'release';

    /** What the generation actually cost the user. */
    public const CHARGE = 'charge';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount_nano' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function generation(): BelongsTo
    {
        return $this->belongsTo(Generation::class);
    }
}
