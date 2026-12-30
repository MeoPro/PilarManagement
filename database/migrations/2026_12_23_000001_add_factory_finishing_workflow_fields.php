<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->unsignedInteger('borongan_finished_quantity')->default(0)->after('qty_completed');
        });

        Schema::table('piecework_items', function (Blueprint $table): void {
            $table->string('work_stage')->default('production')->after('order_item_id');
        });
    }

    public function down(): void
    {
        Schema::table('piecework_items', function (Blueprint $table): void {
            $table->dropColumn('work_stage');
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('borongan_finished_quantity');
        });
    }
};
