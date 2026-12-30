<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasFactory, HasApiTokens, Notifiable;

    protected $fillable = [
        'name',
        'username',
        'email',
        'password',
        'role',
        'capabilities',
        'employment_status',
        'entity_name',
        'manager_id',
        'unit',
        'nik_encrypted',
        'nik_masked',
        'phone',
        'address',
        'schedule_type',
        'branch_id',
        'allow_all_branches',
        'pc_tracking_override',
        'position_id',
        'hired_at',
        'ended_at',
        'is_test',
        'training_allowance',
        'brand_id',
        'base_salary',
        'bank_name',
        'bank_account_number',
        'bank_account_name',
        'annual_leave_quota',
        'active',
        'must_change_password',
        'device_hash',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'nik_encrypted',
        // Tidak ikut saat model diserialisasi utuh (mis. relasi supervisor di JSON riwayat).
        'base_salary',
        'bank_account_number',
        'bank_account_name',
        'bank_name',
        'device_hash',
        'capabilities',
        'address',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'hired_at' => 'date',
            'is_test' => 'boolean',
            'ended_at' => 'date',
            'base_salary' => 'integer',
            'annual_leave_quota' => 'integer',
            'active' => 'boolean',
            'allow_all_branches' => 'boolean',
            'pc_tracking_override' => 'boolean',
            'must_change_password' => 'boolean',
            'capabilities' => 'array',
        ];
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function subordinates(): HasMany
    {
        return $this->hasMany(User::class, 'manager_id');
    }

    public function onboardingCases(): HasMany
    {
        return $this->hasMany(OnboardingCase::class);
    }

    public function activeOnboardingCase()
    {
        return $this->hasOne(OnboardingCase::class)->latestOfMany();
    }

    public function documentInstances(): HasMany
    {
        return $this->hasMany(DocumentInstance::class);
    }

    public function identitySubmissions(): HasMany
    {
        return $this->hasMany(IdentitySubmission::class)->orderByDesc('id');
    }

    public function hrGroupLink()
    {
        return $this->hasOne(HrGroupLink::class);
    }

    public function livenessChecks(): HasMany
    {
        return $this->hasMany(LivenessCheck::class)->orderByDesc('id');
    }

    public function orgAssignments(): HasMany
    {
        return $this->hasMany(OrgAssignment::class)->orderByDesc('effective_from');
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function warningLetters(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        // Usulan SP (draft) dari KPI belum terlihat di profil sampai diterbitkan HR.
        return $this->hasMany(WarningLetter::class, 'employee_id')->where('status', WarningLetter::STATUS_ISSUED)->orderByDesc('letter_date')->orderByDesc('id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(Shift::class);
    }

    public function shiftExchangeRequests(): HasMany
    {
        return $this->hasMany(ShiftExchange::class, 'requester_id');
    }

    public function shiftExchangeInvitations(): HasMany
    {
        return $this->hasMany(ShiftExchange::class, 'replacement_id');
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    public function attendanceAttempts(): HasMany
    {
        return $this->hasMany(AttendanceAttempt::class);
    }

    public function attendanceExceptions(): HasMany
    {
        return $this->hasMany(AttendanceException::class);
    }

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }

    public function payrollAdjustments(): HasMany
    {
        return $this->hasMany(PayrollAdjustment::class);
    }

    public function payrollLines(): HasMany
    {
        return $this->hasMany(PayrollLine::class);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class, 'actor_id');
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isHR(): bool
    {
        return in_array($this->role, ['admin', 'hr'], true);
    }

    public function isApprover(): bool
    {
        return in_array($this->role, ['admin', 'hr', 'approver'], true);
    }

    public function isAuditor(): bool
    {
        return in_array($this->role, ['admin', 'auditor'], true);
    }

    public function isManager(): bool
    {
        return in_array($this->role, ['admin', 'hr', 'manager'], true);
    }

    public function isEmployee(): bool
    {
        return $this->role === 'employee';
    }

    public function hasCapability(string ...$capabilities): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        $current = $this->capabilities ?? [];
        if (!is_array($current)) {
            return false;
        }

        foreach ($capabilities as $cap) {
            if (in_array($cap, $current, true)) {
                return true;
            }
        }

        return false;
    }

    public function isCandidate(): bool
    {
        return $this->role === 'candidate' || $this->employment_status === 'candidate';
    }

    public function getMaskedNik(): string
    {
        if ($this->nik_masked) {
            return $this->nik_masked;
        }

        return 'Belum diisi';
    }

    /**
     * Aktif bekerja pada tanggal tertentu: akun aktif (atau sudah punya tanggal
     * berhenti setelah tanggal itu), sudah mulai bekerja, dan belum berhenti.
     */
    public function isEmployedOn(string $date): bool
    {
        $day = substr($date, 0, 10);
        if ($this->hired_at && $this->hired_at->toDateString() > $day) {
            return false;
        }
        if ($this->ended_at) {
            return $this->ended_at->toDateString() >= $day;
        }

        return (bool) $this->active;
    }

    protected static function booted(): void
    {
        // Tanggal berhenti/resign diisi atau dimajukan: hapus jadwal sesudahnya.
        static::updated(function (User $user): void {
            if ($user->wasChanged('ended_at') && $user->ended_at) {
                app(\App\Services\ShiftService::class)->removeAfterEmployment($user);
            }
        });
    }

    public function isOfficeSchedule(): bool
    {
        return ($this->schedule_type ?? 'shift') === 'office_hours';
    }

    public function isFlexibleSchedule(): bool
    {
        return ($this->schedule_type ?? 'shift') === 'flexible';
    }

    public function canRoamBranches(): bool
    {
        return (bool) ($this->allow_all_branches ?? false);
    }

    /**
     * Menentukan apakah karyawan memakai/tercatat di pelacakan PC (Time Tracking).
     * Override per karyawan diprioritaskan; jika null, mengikuti aturan jabatan.
     */
    public function tracksPc(): bool
    {
        if ($this->pc_tracking_override !== null) {
            return (bool) $this->pc_tracking_override;
        }

        if ($this->position_id) {
            $position = $this->relationLoaded('position')
                ? $this->position
                : $this->position()->first(['id', 'uses_pc']);

            if ($position !== null) {
                return (bool) ($position->uses_pc ?? true);
            }
        }

        return true;
    }

    public function isShiftSchedule(): bool
    {
        return !in_array($this->schedule_type ?? 'shift', ['office_hours', 'flexible'], true);
    }

    public function scopeActive($query)
    {
        return $query->where('active', true);
    }

    public function getBranchNameAttribute(): ?string
    {
        return $this->branch?->name;
    }

    public function getPositionNameAttribute(): ?string
    {
        return $this->position?->name;
    }

    public function usedLeaveDays(int $year): int
    {
        return (int) LeaveDay::whereHas('leaveRequest', function ($q) {
            $q->where('user_id', $this->id)
                ->whereIn('type', ['leave', 'leave_exchange'])
                ->whereIn('status', ['approved', 'partial']);
        })
        ->whereYear('date', $year)
        ->where('status', 'approved')
        ->count();
    }

    public function remainingLeaveDays(?int $year = null): int
    {
        $yr = $year ?? (int) now('Asia/Jakarta')->year;
        $quota = $this->annual_leave_quota ?? 12;

        return max(0, $quota - $this->usedLeaveDays($yr));
    }

    /**
     * Cabut semua akses lain: token API (aplikasi HP), sesi web yang tersimpan,
     * dan cookie "ingat saya". Dipakai saat password diganti atau direset.
     */
    public function revokeAllAccess(?string $keepSessionId = null, ?int $keepTokenId = null): void
    {
        if (method_exists($this, 'tokens')) {
            $this->tokens()->when($keepTokenId, fn ($q) => $q->where('id', '!=', $keepTokenId))->delete();
        }
        if (config('session.driver') === 'database') {
            \Illuminate\Support\Facades\DB::table(config('session.table', 'sessions'))
                ->where('user_id', $this->id)
                ->when($keepSessionId, fn ($q) => $q->where('id', '!=', $keepSessionId))
                ->delete();
        }
        $this->forceFill(['remember_token' => \Illuminate\Support\Str::random(60)])->saveQuietly();
    }
}
