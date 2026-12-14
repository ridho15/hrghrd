<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * - branches.is_test / users.is_test: data uji tidak ikut payroll dan rekap.
     * - branches.late_penalty_enabled: denda telat bisa dimatikan per cabang.
     * - users.training_allowance: uang training flat untuk karyawan berstatus training.
     * - payroll_exclusions: gaji periode ini sudah dibayar di luar sistem.
     */
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('is_test')->default(false);
            $table->boolean('late_penalty_enabled')->default(true);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_test')->default(false);
            $table->unsignedInteger('training_allowance')->nullable();
        });

        Schema::create('payroll_exclusions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('month', 7);
            $table->string('reason', 500);
            $table->unsignedBigInteger('amount_paid')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_exclusions');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['is_test', 'training_allowance']);
        });
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn(['is_test', 'late_penalty_enabled']);
        });
    }
};
