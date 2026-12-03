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
        Schema::table('product_stocks', function (Blueprint $table): void {
            $table->dropUnique('product_stocks_product_id_business_unit_unique');
            $table->string('stock_stage')->default('finished')->after('business_unit');
            $table->unique(['product_id', 'business_unit', 'stock_stage']);
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->string('stock_stage')->default('finished')->after('source');
        });

        Schema::table('order_item_cancellations', function (Blueprint $table): void {
            $table->string('stock_stage')->nullable()->after('stock_business_unit');
        });

        DB::table('order_item_cancellations')
            ->whereIn('decision', ['stock', 'ready_stock'])
            ->update(['stock_stage' => 'finished']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('order_item_cancellations', function (Blueprint $table): void {
            $table->dropColumn('stock_stage');
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('stock_stage');
        });

        Schema::table('product_stocks', function (Blueprint $table): void {
            $table->dropUnique('product_stocks_product_id_business_unit_stock_stage_unique');
            $table->dropColumn('stock_stage');
            $table->unique(['product_id', 'business_unit']);
        });
    }
};
