<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kasbon karyawan yang dicatat HR/Super Admin. Kasbon dipotong penuh dari gaji
 * periode payroll tempat tanggal kasbon jatuh (kolom month, cut-off 21-20).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_advances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('month', 7);
            $table->date('given_at');
            $table->unsignedBigInteger('amount');
            $table->string('reason', 255);
            $table->string('status', 16)->default('active');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'month', 'status']);
            $table->index(['month', 'status']);
        });

        DB::table('settings')->insertOrIgnore(['key' => 'kasbon_max_pct', 'value' => '50']);
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_advances');
        DB::table('settings')->where('key', 'kasbon_max_pct')->delete();
    }
};
