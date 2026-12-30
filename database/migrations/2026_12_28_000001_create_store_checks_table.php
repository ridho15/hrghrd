<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Laporan buka & tutup tempat usaha: foto gembok, foto proses, video, hasil pemeriksaan AI,
 * dan alur anomali (lapor ke grup Lorium + wajib foto bukti).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->date('business_date');
            $table->string('type', 10); // open | close
            $table->foreignId('shift_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('photo_lock_path')->nullable();
            $table->string('photo_process_path')->nullable();
            $table->string('video_path')->nullable();
            $table->unsignedBigInteger('video_bytes')->nullable();
            $table->boolean('video_compressed')->default(false);
            $table->timestamp('video_deleted_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            // pending | ok | anomaly | unclear | manual (AI tidak aktif) | error | missing (tidak lapor)
            $table->string('ai_status', 12)->default('pending');
            $table->decimal('ai_confidence', 4, 3)->nullable();
            $table->text('ai_reason')->nullable();
            $table->json('ai_raw')->nullable();
            // none | open (menunggu bukti) | proof_submitted | resolved | escalated
            $table->string('anomaly_status', 16)->default('none');
            $table->timestamp('proof_deadline_at')->nullable();
            $table->string('proof_path')->nullable();
            $table->string('proof_source', 12)->nullable(); // hris | lorium
            $table->string('proof_by')->nullable();
            $table->timestamp('proof_at')->nullable();
            $table->string('proof_ai_status', 12)->nullable();
            $table->text('proof_ai_reason')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_note')->nullable();
            $table->timestamp('lorium_notified_at')->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'business_date', 'type']);
            $table->index(['anomaly_status', 'proof_deadline_at']);
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('store_check_enabled')->default(false);
            $table->boolean('store_check_blocks_checkout')->default(true);
            // Sejak kapan aktif: laporan sebelum waktu ini tidak dianggap "tidak dikirim".
            $table->timestamp('store_check_enabled_at')->nullable();
        });

        $now = now();
        foreach ([
            'store_check_grace_minutes' => '60',
            'store_check_proof_minutes' => '30',
            'store_check_video_days' => '40',
            'store_check_kpi_penalty' => '5',
        ] as $key => $value) {
            DB::table('settings')->insertOrIgnore(['key' => $key, 'value' => $value, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('store_checks');
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn(['store_check_enabled', 'store_check_blocks_checkout', 'store_check_enabled_at']);
        });
        DB::table('settings')->whereIn('key', ['store_check_grace_minutes', 'store_check_proof_minutes', 'store_check_video_days', 'store_check_kpi_penalty'])->delete();
    }
};
