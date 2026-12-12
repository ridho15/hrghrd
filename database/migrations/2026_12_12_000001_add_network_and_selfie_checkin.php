<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Check-in wajib dari WiFi kantor (IP publik kantor) dan selfie langsung
     * dari kamera, diatur per cabang. Selfie disimpan beserta hasil analisisnya.
     */
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('network_required')->default(false);
            $table->text('network_ips')->nullable();
            $table->boolean('checkin_selfie_required')->default(false);
        });

        Schema::create('attendance_selfies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('attendance_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('path');
            $table->char('sha256', 64)->index();
            $table->char('phash', 16)->nullable();
            $table->json('flags')->nullable();
            $table->string('status', 20)->default('ok'); // ok, suspect, reviewed_ok, reviewed_rejected
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_selfies');
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn(['network_required', 'network_ips', 'checkin_selfie_required']);
        });
    }
};
