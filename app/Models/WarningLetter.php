<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Surat Peringatan. Aktif sampai tanggal berlaku (inklusif), lalu kedaluwarsa.
 */
class WarningLetter extends Model
{
    public const TYPES = ['SP1', 'SP2', 'SP3'];

    public const DEFAULT_VALID_MONTHS = 6;

    protected $fillable = [
        'employee_id', 'type', 'letter_number', 'letter_date', 'reason',
        'valid_until', 'file_path', 'file_name', 'created_by',
        'status', 'source', 'kpi_month', 'kpi_score', 'kpi_detail',
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ISSUED = 'issued';

    /** Usulan dari KPI yang dibatalkan HR; disimpan agar tidak diusulkan ulang tiap pagi. */
    public const STATUS_CANCELLED = 'cancelled';

    public const SOURCE_KPI = 'kpi';

    protected $casts = ['kpi_detail' => 'array', 'kpi_score' => 'float'];

    /** SP yang diunggah manual langsung berstatus terbit. */
    protected $attributes = ['status' => self::STATUS_ISSUED];

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isFromKpi(): bool
    {
        return $this->source === self::SOURCE_KPI;
    }

    public function scopeIssued(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ISSUED);
    }

    public function scopeDraft(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_DRAFT);
    }

    /**
     * Tanggal disimpan Y-m-d (tanpa jam) supaya perbandingan tanggal konsisten di
     * MySQL dan SQLite; dibaca sebagai Carbon.
     */
    protected function letterDate(): Attribute
    {
        return self::dateOnly();
    }

    protected function validUntil(): Attribute
    {
        return self::dateOnly();
    }

    private static function dateOnly(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value ? Carbon::parse(substr($value, 0, 10), 'Asia/Jakarta') : null,
            set: fn ($value) => $value ? Carbon::parse($value, 'Asia/Jakarta')->toDateString() : null,
        );
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employee_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ISSUED && $this->valid_until && $this->valid_until->toDateString() >= now('Asia/Jakarta')->toDateString();
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ISSUED)->where('valid_until', '>=', now('Asia/Jakarta')->toDateString());
    }

    public function scopeExpired(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ISSUED)->where('valid_until', '<', now('Asia/Jakarta')->toDateString());
    }
}
