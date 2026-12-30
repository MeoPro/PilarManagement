<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_item_cancellations', function (Blueprint $table): void {
            $table->unsignedInteger('approved_quantity')->default(0)->after('quantity');
            $table->decimal('refund_amount', 15, 2)->default(0)->after('decision_note');
            $table->foreignId('refunded_by_id')->nullable()->after('refund_amount')->constrained('users')->nullOnDelete();
            $table->timestamp('refunded_at')->nullable()->after('refunded_by_id');
        });
    }

    public function down(): void
    {
        Schema::table('order_item_cancellations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('refunded_by_id');
            $table->dropColumn(['approved_quantity', 'refund_amount', 'refunded_at']);
        });
    }
};
