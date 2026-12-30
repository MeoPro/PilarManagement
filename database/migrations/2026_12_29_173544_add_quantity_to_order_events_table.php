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
        Schema::table('order_events', function (Blueprint $table) {
            $table->unsignedInteger('quantity')->nullable()->after('description');
        });

        DB::table('order_events')
            ->where('type', 'customer_shipped')
            ->whereNull('quantity')
            ->select(['id', 'description'])
            ->orderBy('id')
            ->chunkById(500, function ($events): void {
                foreach ($events as $event) {
                    if (preg_match('/:\s*(\d+)\s+unit dikirim ke tamu\./u', $event->description, $matches) !== 1) {
                        continue;
                    }

                    DB::table('order_events')
                        ->where('id', $event->id)
                        ->update(['quantity' => (int) $matches[1]]);
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('order_events', function (Blueprint $table) {
            $table->dropColumn('quantity');
        });
    }
};
