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
}
