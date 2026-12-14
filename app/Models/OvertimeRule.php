<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OvertimeRule extends Model
{
    protected $fillable = ['branch_id', 'position_id', 'rate_per_hour', 'threshold_minutes', 'max_daily_minutes'];

    protected static function booted(): void
    {
        static::saved(fn () => \App\Support\OvertimePolicy::forget());
        static::deleted(fn () => \App\Support\OvertimePolicy::forget());
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }
}
