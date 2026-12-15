<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Kebijakan HRD: sakit dengan surat dibayar maks 2 hari kerja per kejadian
     * (sebelumnya 1 di server), sakit tanpa surat dihitung Alfa, shift maks 12 jam.
     * Nilai yang sudah diubah admin untuk kunci baru tidak ditimpa.
     */
    public function up(): void
    {
        DB::table('settings')->updateOrInsert(['key' => 'sick_paid_days_per_case'], ['value' => '2', 'updated_at' => now()]);
        foreach (['sick_without_certificate_paid_days' => '0', 'shift_max_hours' => '12', 'missing_checkout_action' => 'flag'] as $key => $value) {
            if (! DB::table('settings')->where('key', $key)->exists()) {
                DB::table('settings')->insert(['key' => $key, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', ['sick_without_certificate_paid_days', 'shift_max_hours', 'missing_checkout_action'])->delete();
    }
};
