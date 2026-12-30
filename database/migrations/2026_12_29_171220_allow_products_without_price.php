<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('price', 15, 2)->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('products')->whereNull('price')->exists()) {
            throw new RuntimeException('Isi harga produk sebelum membatalkan dukungan harga opsional.');
        }

        Schema::table('products', function (Blueprint $table) {
            $table->decimal('price', 15, 2)->nullable(false)->change();
        });
    }
};
