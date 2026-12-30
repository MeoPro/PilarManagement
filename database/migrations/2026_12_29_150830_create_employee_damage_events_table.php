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
        Schema::create('employee_damage_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('piecework_assignment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('finishing_assignment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('order_event_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('recorded_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('product_name');
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->text('note')->nullable();
            $table->timestamp('occurred_at')->index();
            $table->timestamps();

            $table->index(['employee_id', 'occurred_at']);
        });

        DB::table('order_events')
            ->leftJoin('order_items', 'order_items.id', '=', 'order_events.order_item_id')
            ->where('order_events.type', 'piecework_item_damaged')
            ->whereNotNull('order_events.employee_id')
            ->select([
                'order_events.id as order_event_id',
                'order_events.employee_id',
                'order_events.order_id',
                'order_events.order_item_id',
                'order_events.description',
                'order_events.occurred_at',
                'order_items.product as product_name',
            ])
            ->orderBy('order_events.id')
            ->chunk(500, function ($events): void {
                foreach ($events as $event) {
                    DB::table('employee_damage_events')->insert([
                        'employee_id' => $event->employee_id,
                        'order_id' => $event->order_id,
                        'order_item_id' => $event->order_item_id,
                        'order_event_id' => $event->order_event_id,
                        'product_name' => $event->product_name ?? 'Produk tidak tersedia',
                        'quantity' => 1,
                        'note' => $event->description,
                        'occurred_at' => $event->occurred_at,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }, 'order_events.id');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_damage_events');
    }
};
