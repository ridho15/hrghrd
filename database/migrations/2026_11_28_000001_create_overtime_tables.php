<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lembur per hari (jam mulai, jam selesai, alasan, persetujuan) dan aturan
     * tarif lembur per cabang dan/atau jabatan.
     */
    public function up(): void
    {
        Schema::create('overtime_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->date('date');
            $table->dateTime('start_at');
            $table->dateTime('end_at');
            $table->unsignedInteger('minutes');
            $table->string('reason', 500);
            $table->string('status', 20)->default('pending');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'date']);
            $table->index(['branch_id', 'date', 'status']);
        });

        Schema::create('overtime_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('position_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('rate_per_hour');
            $table->unsignedInteger('threshold_minutes')->nullable();
            $table->unsignedInteger('max_daily_minutes')->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'position_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('overtime_rules');
        Schema::dropIfExists('overtime_entries');
    }
};
