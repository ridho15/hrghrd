<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OvertimeEntry extends Model
{
    protected $fillable = [
        'user_id', 'branch_id', 'date', 'start_at', 'end_at', 'minutes', 'reason',
        'status', 'created_by', 'decided_by', 'decided_at', 'decision_note',
    ];

    protected function casts(): array
    {
        return [
            'start_at' => 'datetime',
            'end_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    /**
     * Disimpan sebagai Y-m-d (tanpa jam) supaya filter rentang tanggal juga
     * mencakup hari terakhir periode di SQLite; dibaca sebagai Carbon.
     */
    protected function date(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value ? Carbon::parse(substr($value, 0, 10), 'Asia/Jakarta') : null,
            set: fn ($value) => Carbon::parse($value, 'Asia/Jakarta')->toDateString(),
        );
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
