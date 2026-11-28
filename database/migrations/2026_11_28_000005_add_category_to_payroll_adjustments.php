<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Kategori tunjangan/potongan per kejadian (transport, backup, insentif, ...)
     * dan cabang tujuan untuk backup lintas cabang. Jabatan Sales ditambahkan.
     */
    public function up(): void
    {
        Schema::table('payroll_adjustments', function (Blueprint $table) {
            $table->string('category', 20)->nullable()->after('amount');
            $table->foreignId('branch_id')->nullable()->after('category')->constrained()->nullOnDelete();
            $table->date('event_date')->nullable()->after('branch_id');
        });

        if (Schema::hasTable('positions') && ! DB::table('positions')->whereRaw('lower(name) = ?', ['sales'])->exists()) {
            DB::table('positions')->insert(['name' => 'Sales', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::table('payroll_adjustments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('branch_id');
            $table->dropColumn(['category', 'event_date']);
        });
    }
};
