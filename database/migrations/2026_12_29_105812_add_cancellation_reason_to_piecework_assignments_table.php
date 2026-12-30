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
        Schema::table('piecework_assignments', function (Blueprint $table) {
            $table->unsignedInteger('cancelled_quantity_with_issue')->default(0)->after('cancelled_quantity');
            $table->string('cancellation_reason')->nullable()->after('cancellation_note');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('piecework_assignments', function (Blueprint $table) {
            $table->dropColumn(['cancelled_quantity_with_issue', 'cancellation_reason']);
        });
    }
};
