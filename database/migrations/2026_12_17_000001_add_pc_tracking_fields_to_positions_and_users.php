<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Menambahkan penanda pemakaian PC per jabatan (`positions.uses_pc`) serta
     * pengecualian per karyawan (`users.pc_tracking_override`) agar karyawan non-PC
     * (seperti OB) tidak menimpa sesi komputer bersama saat absen QR.
     */
    public function up(): void
    {
        Schema::table('positions', function (Blueprint $table) {
            $table->boolean('uses_pc')->default(true)->after('name');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('pc_tracking_override')->nullable()->after('allow_all_branches');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('pc_tracking_override');
        });

        Schema::table('positions', function (Blueprint $table) {
            $table->dropColumn('uses_pc');
        });
    }
};
