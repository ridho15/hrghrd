<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Brand/anak usaha HR Group (misal Ddose, Limitless, Little Rollers).
 */
class Brand extends Model
{
    protected $fillable = ['code', 'name', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function admins(): HasMany
    {
        return $this->hasMany(User::class)->where('role', 'brand_admin');
    }
}
