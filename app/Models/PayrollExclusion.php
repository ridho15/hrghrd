<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Gaji karyawan untuk satu periode sudah dibayar di luar sistem: tidak dihitung lagi.
 */
class PayrollExclusion extends Model
{
    protected $fillable = ['user_id', 'month', 'reason', 'amount_paid', 'created_by'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
