<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StoreCheck extends Model
{
    public const TYPES = ['open' => 'Buka tempat usaha', 'close' => 'Tutup tempat usaha'];

    protected $fillable = [
        'branch_id', 'business_date', 'type', 'shift_id', 'user_id',
        'photo_lock_path', 'photo_process_path', 'video_path', 'video_bytes', 'video_compressed', 'video_deleted_at',
        'submitted_at', 'ai_status', 'ai_confidence', 'ai_reason', 'ai_raw',
        'anomaly_status', 'proof_deadline_at', 'proof_path', 'proof_source', 'proof_by', 'proof_at',
        'proof_ai_status', 'proof_ai_reason', 'resolved_by', 'resolved_at', 'resolution_note', 'lorium_notified_at',
    ];

    protected function casts(): array
    {
        return [
            'business_date' => 'date',
            'video_compressed' => 'boolean',
            'video_deleted_at' => 'datetime',
            'submitted_at' => 'datetime',
            'ai_confidence' => 'float',
            'ai_raw' => 'array',
            'proof_deadline_at' => 'datetime',
            'proof_at' => 'datetime',
            'resolved_at' => 'datetime',
            'lorium_notified_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    public function aiLabel(): string
    {
        return match ($this->ai_status) {
            'ok' => $this->type === 'close' ? 'Terkunci dengan baik' : 'Terbuka dengan baik',
            'anomaly' => $this->type === 'close' ? 'Belum terkunci dengan baik' : 'Belum terbuka dengan baik',
            'unclear' => 'AI ragu (foto/video kurang jelas)',
            'manual' => 'Perlu dicek manual (AI belum aktif)',
            'error' => 'AI gagal memeriksa, cek manual',
            'missing' => 'Tidak ada laporan',
            default => 'Sedang diperiksa AI',
        };
    }

    public function anomalyLabel(): string
    {
        return match ($this->anomaly_status) {
            'open' => 'Menunggu foto bukti',
            'proof_submitted' => 'Bukti dikirim, perlu dicek',
            'resolved' => 'Selesai',
            'escalated' => 'Tidak dibuktikan',
            default => '-',
        };
    }

    public function isAnomaly(): bool
    {
        return $this->anomaly_status !== 'none';
    }
}
