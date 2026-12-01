<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Surat Peringatan (SP1/SP2/SP3). Berkas PDF disimpan di disk privat.
     */
    public function up(): void
    {
        Schema::create('warning_letters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 3); // SP1, SP2, SP3
            $table->string('letter_number', 100)->unique();
            $table->date('letter_date');
            $table->string('reason', 2000);
            $table->date('valid_until');
            $table->string('file_path')->nullable();
            $table->string('file_name')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['employee_id', 'letter_date']);
            $table->index(['type', 'valid_until']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warning_letters');
    }
};
