<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Branch extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'latitude',
        'longitude',
        'radius_m',
        'qr_secret',
        'active',
        'is_test',
        'late_penalty_enabled',
        'store_check_enabled',
        'store_check_blocks_checkout',
        'network_required',
        'network_ips',
        'checkin_selfie_required',
        'brand_id',
    ];

    protected function casts(): array
    {
        return [
            'is_test' => 'boolean',
            'late_penalty_enabled' => 'boolean',
            'store_check_enabled' => 'boolean',
            'store_check_blocks_checkout' => 'boolean',
            'store_check_enabled_at' => 'datetime',
            'network_required' => 'boolean',
            'checkin_selfie_required' => 'boolean',
            'latitude' => 'float',
            'longitude' => 'float',
            'radius_m' => 'integer',
            'active' => 'boolean',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(Shift::class);
    }

    public function payrollRuns(): HasMany
    {
        return $this->hasMany(PayrollRun::class);
    }

    public function brand(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /**
     * Kunci rahasia tautan kiosk QR cabang ini. Tanpa kunci ini halaman kiosk dan
     * kode QR-nya tidak bisa dibuka orang yang tidak login (mencegah absen dari rumah
     * dengan mengambil kode QR lewat internet). Berubah bila qr_secret diganti.
     */
    public function kioskKey(): string
    {
        return substr(hash_hmac('sha256', 'kiosk|' . $this->id, (string) ($this->qr_secret ?: config('app.key'))), 0, 32);
    }

    /** URL halaman kiosk QR lengkap dengan kunci, untuk dibuka di tablet/komputer cabang. */
    public function kioskUrl(?string $device = null): string
    {
        return route('kiosk.qr', array_filter(['code' => $this->code, 'k' => $this->kioskKey(), 'device' => $device]));
    }

    protected static function booted(): void
    {
        static::saving(function (Branch $branch) {
            if ($branch->isDirty('store_check_enabled')) {
                $branch->store_check_enabled_at = $branch->store_check_enabled ? now() : null;
            }
        });
    }
}
