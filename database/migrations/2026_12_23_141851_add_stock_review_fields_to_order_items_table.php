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
        Schema::table('order_items', function (Blueprint $table) {
            $table->string('stock_review_status', 32)->nullable()->after('stock_stage');
            $table->unsignedInteger('stock_confirmed_quantity')->default(0)->after('stock_review_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['stock_review_status', 'stock_confirmed_quantity']);
        });
    }
};
