<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Store purchase flow: basket → checkout → (simulated) mobile-money payment.
 *
 * - store_orders.status becomes a plain string so the domain enum owns the
 *   allowed values (the old MySQL enum rejected `farmer_confirmed`).
 * - store_orders gains checkout_id (orders paid together) and seller_user_id
 *   (fast, reliable ownership checks for the selling farmer).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_orders', function (Blueprint $table) {
            $table->string('status', 30)->default('pending_payment')->change();
            $table->uuid('checkout_id')->nullable()->after('id');
            $table->unsignedBigInteger('seller_user_id')->nullable()->after('buyer_id');

            $table->index('checkout_id');
            $table->index('seller_user_id');
        });

        DB::table('store_orders')->where('status', 'pending')->update(['status' => 'pending_payment']);
        DB::table('store_orders')->whereIn('status', ['farmer_confirmed', 'confirmed'])->update(['status' => 'paid']);

        $this->backfillSellerUserIds();

        Schema::create('carts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('buyer_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('cart_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cart_id')->constrained('carts')->cascadeOnDelete();
            $table->foreignUuid('stock_id')->constrained('stocks')->cascadeOnDelete();
            $table->decimal('quantity_kg', 12, 2);
            $table->timestamps();

            $table->unique(['cart_id', 'stock_id']);
        });

        Schema::create('store_checkouts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('buyer_id')->constrained('users')->cascadeOnDelete();
            $table->string('idempotency_key', 100);
            $table->string('status', 30)->default('awaiting_payment');
            $table->decimal('total_amount', 14, 2);
            $table->string('currency', 10)->default('XAF');
            $table->string('delivery_method', 20);
            $table->string('delivery_address')->nullable();
            $table->string('delivery_city')->nullable();
            $table->string('delivery_phone')->nullable();
            $table->text('delivery_notes')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->unique(['buyer_id', 'idempotency_key']);
            $table->index(['status', 'expires_at']);
        });

        Schema::create('store_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('checkout_id')->unique();
            $table->foreignId('buyer_id')->constrained('users')->cascadeOnDelete();
            $table->decimal('amount', 14, 2);
            $table->string('currency', 10)->default('XAF');
            $table->string('method', 30);
            $table->string('payer_phone', 30);
            $table->string('provider', 30);
            // Assigned by the gateway after the payment row exists.
            $table->string('provider_reference', 100)->nullable()->unique();
            $table->string('status', 20)->default('pending');
            $table->string('failure_reason')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->foreign('checkout_id')->references('id')->on('store_checkouts')->cascadeOnDelete();
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_payments');
        Schema::dropIfExists('store_checkouts');
        Schema::dropIfExists('cart_items');
        Schema::dropIfExists('carts');

        DB::table('store_orders')->where('status', 'pending_payment')->update(['status' => 'pending']);
        DB::table('store_orders')->where('status', 'paid')->update(['status' => 'confirmed']);

        Schema::table('store_orders', function (Blueprint $table) {
            $table->dropIndex(['checkout_id']);
            $table->dropIndex(['seller_user_id']);
            $table->dropColumn(['checkout_id', 'seller_user_id']);
            $table->enum('status', ['pending', 'confirmed', 'shipped', 'delivered', 'completed', 'cancelled'])
                ->default('pending')
                ->change();
        });
    }

    private function backfillSellerUserIds(): void
    {
        DB::table('store_orders')->whereNull('seller_user_id')->orderBy('id')->chunk(200, function ($orders) {
            foreach ($orders as $order) {
                $stock = DB::table('stocks')->where('id', $order->stock_id)->first(['seller_id', 'harvest_id']);
                if ($stock === null) {
                    continue;
                }

                $farmerId = $stock->seller_id;
                if ($farmerId === null && $stock->harvest_id !== null) {
                    $farmerId = DB::table('harvests')->where('id', $stock->harvest_id)->value('farmer_id');
                }
                if ($farmerId === null) {
                    continue;
                }

                $userId = DB::table('farmers')->where('id', $farmerId)->value('user_id');
                if ($userId !== null) {
                    DB::table('store_orders')->where('id', $order->id)->update(['seller_user_id' => $userId]);
                }
            }
        });
    }
};
