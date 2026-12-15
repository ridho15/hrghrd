<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Shift extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'branch_id',
        'allow_cross_branch',
        'position_id',
        'start_at',
        'end_at',
        'status',
        'version',
        'approved_by',
        'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'start_at' => 'datetime',
            'end_at' => 'datetime',
            'allow_cross_branch' => 'boolean',
            'version' => 'integer',
            'approved_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function attendance(): HasOne
    {
        return $this->hasOne(Attendance::class);
    }

    public function exceptions(): HasMany
    {
        return $this->hasMany(AttendanceException::class);
    }

    public function exception(): HasOne
    {
        return $this->hasOne(AttendanceException::class)->latestOfMany();
    }

    public function exchanges(): HasMany
    {
        return $this->hasMany(ShiftExchange::class, 'requester_shift_id');
    }

    public function activeExchange(): HasOne
    {
        return $this->hasOne(ShiftExchange::class, 'requester_shift_id')
            ->whereIn('status', ['pending_peer', 'pending_manager'])
            ->latestOfMany();
    }

    public function scopeApproved($query)
    {
        return $query->where('status', 'approved');
    }

    public function scopeDraft($query)
    {
        return $query->where('status', 'draft');
    }

    public function scopeOpen($query)
    {
        return $query->whereNull('user_id');
    }

    public function getIsOpenSlotAttribute(): bool
    {
        return $this->user_id === null;
    }

    public function getBranchNameAttribute(): string
    {
        return $this->branch?->name ?? '';
    }

    public function getPositionNameAttribute(): string
    {
        return $this->position?->name ?? ($this->user?->position?->name ?? 'Staf');
    }

    public function getAttendanceStatusAttribute(): ?string
    {
        return $this->attendance?->status;
    }

    public function getCheckinAtAttribute(): mixed
    {
        return $this->attendance?->checkin_at;
    }

    public function getCheckoutAtAttribute(): mixed
    {
        return $this->attendance?->checkout_at;
    }

    public function getEmployeeNameAttribute(): string
    {
        return $this->user?->name ?? 'Slot Kosong';
    }
}

