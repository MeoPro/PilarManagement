<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('piecework_items', function (Blueprint $table) {
            $table->string('quality_result')->default('Bagus');
        });

        Schema::table('finishing_assignments', function (Blueprint $table) {
            $table->unsignedInteger('quality_good_quantity')->default(0);
            $table->unsignedInteger('quality_less_quantity')->default(0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('piecework_items', function (Blueprint $table) {
            $table->dropColumn('quality_result');
        });

        Schema::table('finishing_assignments', function (Blueprint $table) {
            $table->dropColumn([
                'quality_good_quantity',
                'quality_less_quantity',
            ]);
        });
    }
};
