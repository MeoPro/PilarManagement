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
        Schema::create('stock_entries', function (Blueprint $table) {
            $table->id();
            $table->string('reference_number')->unique();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('source_type');
            $table->foreignId('subcontractor_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source_name');
            $table->string('business_unit');
            $table->string('stock_stage');
            $table->unsignedInteger('quantity');
            $table->decimal('hpp_unit_cost', 15, 2);
            $table->decimal('sale_price_to_bali', 15, 2);
            $table->date('occurred_at');
            $table->text('note')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['business_unit', 'occurred_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_entries');
    }
};
