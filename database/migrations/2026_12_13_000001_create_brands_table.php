<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Brand/anak usaha (Ddose, Limitless, Little Rollers). Setiap cabang milik satu
     * brand; peran brand_admin hanya mengakses cabang brand-nya (users.brand_id).
     */
    public function up(): void
    {
        Schema::create('brands', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 100);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->foreignId('brand_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('brand_id')->nullable()->constrained()->nullOnDelete();
        });

        foreach ([['DDOSE', 'Ddose'], ['LIMITLESS', 'Limitless'], ['LITTLEROLLERS', 'Little Rollers']] as [$code, $name]) {
            DB::table('brands')->insertOrIgnore(['code' => $code, 'name' => $name, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropConstrainedForeignId('brand_id'));
        Schema::table('branches', fn (Blueprint $table) => $table->dropConstrainedForeignId('brand_id'));
        Schema::dropIfExists('brands');
    }
};
