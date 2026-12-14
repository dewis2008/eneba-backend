<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $quantityCheck = 'CONSTRAINT order_items_quantity_positive CHECK (quantity > 0)';

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('status', 9)->default('pending');
            $table->char('currency', 3)->default('EUR');
            $table->unsignedBigInteger('total_minor');
            $table->dateTime('expires_at');
            $table->dateTime('fulfilled_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'expires_at']);
        });

        Schema::create('seller_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained();
            $table->foreignId('seller_id')->constrained();
            $table->string('seller_name', 150);
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['order_id', 'seller_id']);
            $table->unique(['id', 'seller_id']);
        });

        Schema::create('order_items', function (Blueprint $table) use ($sqlite, $quantityCheck) {
            $table->id();
            $table->foreignId('seller_order_id');
            $table->foreignId('offer_id');
            $table->foreignId('seller_id');
            $table->string('product_name');
            $table->string('platform', 50);
            $table->string('region', 50);
            $table->string('edition', 100);
            if ($sqlite) {
                $table->rawColumn('quantity', 'integer '.$quantityCheck);
            } else {
                $table->unsignedInteger('quantity');
            }
            $table->unsignedBigInteger('unit_price_minor');
            $table->unsignedBigInteger('discount_minor');
            $table->unsignedBigInteger('tax_minor');
            $table->unsignedBigInteger('buyer_fee_minor');
            $table->unsignedBigInteger('commission_minor');
            $table->unsignedBigInteger('seller_proceeds_minor');
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['id', 'offer_id']);
            $table->foreign(['seller_order_id', 'seller_id'], 'order_items_seller_order_seller_fk')
                ->references(['id', 'seller_id'])->on('seller_orders');
            $table->foreign(['offer_id', 'seller_id'], 'order_items_offer_seller_fk')
                ->references(['id', 'seller_id'])->on('offers');
        });

        if (! $sqlite) {
            DB::statement('ALTER TABLE order_items ADD '.$quantityCheck);
        }

        Schema::create('product_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('offer_id')->constrained();
            $table->foreignId('order_item_id')->nullable();
            $table->binary('encrypted_key');
            $table->binary('key_fingerprint', length: 32, fixed: true)->unique();
            $table->string('status', 9)->default('available');
            $table->dateTime('reserved_until')->nullable();
            $table->dateTime('sold_at')->nullable();
            $table->dateTime('revealed_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->index(['offer_id', 'status']);
            $table->index(['status', 'reserved_until']);
            $table->foreign(['order_item_id', 'offer_id'], 'product_keys_order_item_offer_fk')
                ->references(['id', 'offer_id'])->on('order_items');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_keys');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('seller_orders');
        Schema::dropIfExists('orders');
    }
};
