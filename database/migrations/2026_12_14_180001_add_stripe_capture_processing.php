<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Keep this migration's filename so existing installations retain their payment link.
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('confirmed_payment_id')->nullable();
            $table->index(['confirmed_payment_id', 'id'], 'orders_confirmed_payment_order_idx');
            $table->foreign(['confirmed_payment_id', 'id'], 'orders_confirmed_payment_fk')
                ->references(['id', 'order_id'])->on('payments');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign('orders_confirmed_payment_fk');
            $table->dropIndex('orders_confirmed_payment_order_idx');
            $table->dropColumn('confirmed_payment_id');
        });
    }
};
