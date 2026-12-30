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
        Schema::create('wood_stocks', function (Blueprint $table) {
            $table->id();
            $table->string('wood_type');
            $table->decimal('diameter', 10, 2);
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price', 15, 2)->nullable();
            $table->string('location')->default('PF');
            $table->timestamps();

            $table->index(['location', 'wood_type', 'diameter']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('wood_stocks');
    }
};
