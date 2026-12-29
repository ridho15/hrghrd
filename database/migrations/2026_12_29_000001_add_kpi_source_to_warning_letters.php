<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SP otomatis dari KPI: skor di bawah batas (default 60) membuat usulan SP (draft)
 * yang ditinjau HR sebelum diterbitkan. SP lama tetap berstatus "issued".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warning_letters', function (Blueprint $table) {
            $table->string('status', 10)->default('issued')->after('type');
            $table->string('source', 20)->nullable()->after('status');
            $table->string('kpi_month', 7)->nullable()->after('source');
            $table->decimal('kpi_score', 5, 1)->nullable()->after('kpi_month');
            $table->json('kpi_detail')->nullable()->after('kpi_score');
            $table->index(['source', 'kpi_month']);
            $table->index('status');
        });

        $now = now();
        DB::table('settings')->insertOrIgnore(['key' => 'kpi_sp_threshold', 'value' => '60', 'created_at' => $now, 'updated_at' => $now]);
    }

    public function down(): void
    {
        DB::table('warning_letters')->where('status', 'draft')->delete();
        Schema::table('warning_letters', function (Blueprint $table) {
            $table->dropIndex(['source', 'kpi_month']);
            $table->dropIndex(['status']);
            $table->dropColumn(['status', 'source', 'kpi_month', 'kpi_score', 'kpi_detail']);
        });
        DB::table('settings')->where('key', 'kpi_sp_threshold')->delete();
    }
};
