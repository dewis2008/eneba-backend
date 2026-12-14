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
        $quantityCheck = 'CONSTRAINT cart_items_quantity_positive CHECK (quantity > 0)';

        DB::table('users')->whereNull('created_at')->update([
            'created_at' => DB::raw('COALESCE(updated_at, CURRENT_TIMESTAMP)'),
        ]);
        DB::table('users')->whereNull('updated_at')->update([
            'updated_at' => DB::raw('created_at'),
        ]);

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false);
            $table->dateTime('email_verified_at')->nullable()->change();
            $table->dateTime('created_at')->change();
            $table->dateTime('updated_at')->change();
        });

        Schema::create('sellers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_user_id')->constrained('users');
            $table->string('display_name', 150);
            $table->string('slug', 180)->unique();
            $table->string('status', 9)->default('pending');
            $table->string('payout_provider', 32)->nullable();
            $table->string('provider_account_id', 191)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['payout_provider', 'provider_account_id']);
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->string('platform', 50);
            $table->string('region', 50);
            $table->string('edition', 100);
            $table->text('image_url')->nullable();
            $table->boolean('is_active')->default(true);
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
        });

        Schema::create('offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_id')->constrained();
            $table->foreignId('product_id')->constrained();
            $table->unsignedBigInteger('price_minor');
            $table->char('currency', 3)->default('EUR');
            $table->string('status', 8)->default('draft');
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['id', 'seller_id']);
            $table->index(['product_id', 'status', 'currency', 'price_minor']);
        });

        Schema::create('carts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
        });

        Schema::create('cart_items', function (Blueprint $table) use ($sqlite, $quantityCheck) {
            $table->id();
            $table->foreignId('cart_id')->constrained();
            $table->foreignId('offer_id')->constrained();
            if ($sqlite) {
                $table->rawColumn('quantity', 'integer '.$quantityCheck);
            } else {
                $table->unsignedInteger('quantity');
            }
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['cart_id', 'offer_id']);
        });

        if (! $sqlite) {
            DB::statement('ALTER TABLE cart_items ADD '.$quantityCheck);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_items');
        Schema::dropIfExists('carts');
        Schema::dropIfExists('offers');
        Schema::dropIfExists('products');
        Schema::dropIfExists('sellers');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_admin');
            $table->timestamp('email_verified_at')->nullable()->change();
            $table->timestamp('created_at')->nullable()->change();
            $table->timestamp('updated_at')->nullable()->change();
        });
    }
};
