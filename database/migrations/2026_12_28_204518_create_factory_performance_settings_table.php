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
        Schema::create('factory_performance_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('monthly_capacity_per_employee')->default(7000000);
            $table->timestamps();
        });

        DB::table('factory_performance_settings')->insert([
            'id' => 1,
            'monthly_capacity_per_employee' => 7000000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('factory_performance_settings');
    }
};
