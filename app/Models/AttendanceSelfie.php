<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceSelfie extends Model
{
    public const FLAG_LABELS = [
        'near_duplicate' => 'Sangat mirip dengan selfie sebelumnya (kemungkinan foto lama/foto dari layar)',
        'uniform_image' => 'Gambar hampir polos (kamera tertutup atau gelap)',
        'too_dark' => 'Terlalu gelap',
        'too_bright' => 'Terlalu terang',
        'has_exif' => 'Berkas membawa metadata kamera (bukan jepretan langsung dari halaman absen)',
        'clock_skew' => 'Waktu jepret berbeda jauh dari waktu kirim',
        'low_resolution' => 'Resolusi rendah',
        'analysis_unavailable' => 'Analisis gambar tidak tersedia di server (ekstensi GD)',
    ];

    protected $fillable = ['user_id', 'attendance_id', 'branch_id', 'path', 'sha256', 'phash', 'flags', 'status', 'reviewed_by', 'reviewed_at'];

    protected function casts(): array
    {
        return ['flags' => 'array', 'reviewed_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function attendance(): BelongsTo
    {
        return $this->belongsTo(Attendance::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
