<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HrGroupLink extends Model
{
    protected $fillable = ['user_id', 'hrg_sub', 'password_synced_at', 'org_synced_at'];

    protected function casts(): array
    {
        return [
            'password_synced_at' => 'datetime',
            'org_synced_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
