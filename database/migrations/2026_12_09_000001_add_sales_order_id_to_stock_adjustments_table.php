<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_adjustments', function (Blueprint $table) {
            $table->unsignedBigInteger('adjusted_by')->nullable()->change();
            $table->foreignId('sales_order_id')
                ->nullable()
                ->after('inventory_item_id')
                ->constrained('sales_orders')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_adjustments', function (Blueprint $table) {
            $table->dropForeign(['sales_order_id']);
            $table->dropColumn('sales_order_id');
            $table->unsignedBigInteger('adjusted_by')->nullable(false)->change();
        });
    }
};
