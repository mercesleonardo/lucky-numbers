<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NumberPopularity extends Model
{
    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'lottery_game_id',
        'number',
        'weight',
    ];

    /**
     * The attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'number'     => 'integer',
            'weight'     => 'float',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function lotteryGame(): BelongsTo
    {
        return $this->belongsTo(LotteryGame::class);
    }
}
