<?php

namespace Tests\Feature\Store;

use App\Models\Farmer;
use App\Models\Stock;
use App\Models\StoreCheckout;
use App\Models\StoreOrder;
use App\Models\StorePayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StorePurchaseFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private User $buyer;

    private Stock $maize;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.mobile_money.driver' => 'simulated',
            'services.mobile_money.payment_window_minutes' => 15,
            'services.mobile_money.webhook_secret' => 'test-webhook-secret',
        ]);

        $this->seller = $this->userWithRole('farmer');
        $this->buyer = $this->userWithRole('buyer');
        $this->maize = $this->stockFor($this->seller, quantityKg: 100, pricePerKg: 500);
    }

    // ---------------------------------------------------------------- basket

    public function test_basket_prices_come_from_the_server_not_the_client(): void
    {
        $this->actingAsUser($this->buyer)
            ->postJson('/api/store/cart/items', [
                'stock_id' => $this->maize->id,
                'quantity_kg' => 10,
                'price_per_kg' => 1, // ignored
            ])
            ->assertCreated()
            ->assertJsonPath('data.items.0.unit_price', 500)
            ->assertJsonPath('data.items.0.line_total', 5000)
            ->assertJsonPath('data.total_amount', 5000);
    }

    public function test_active_flash_discount_is_applied_to_the_basket_price(): void
    {
        $this->maize->forceFill([
            'is_urgent_sale' => true,
            'flash_discount_percent' => 20,
            'flash_discount_expires_at' => now()->addHour(),
        ])->save();

        $this->actingAsUser($this->buyer)
            ->postJson('/api/store/cart/items', ['stock_id' => $this->maize->id, 'quantity_kg' => 10])
            ->assertCreated()
            ->assertJsonPath('data.items.0.unit_price', 400)
            ->assertJsonPath('data.total_amount', 4000);
    }

    public function test_cannot_put_more_in_the_basket_than_is_available(): void
    {
        $this->actingAsUser($this->buyer)
            ->postJson('/api/store/cart/items', ['stock_id' => $this->maize->id, 'quantity_kg' => 101])
            ->assertStatus(422)
            ->assertJsonPath('error', 'Only 100 kg of Maize is available');
    }

    public function test_farmer_cannot_buy_their_own_produce(): void
    {
        $this->seller->forceFill(['role' => 'buyer'])->save();

        $this->actingAsUser($this->seller)
            ->postJson('/api/store/cart/items', ['stock_id' => $this->maize->id, 'quantity_kg' => 5])
            ->assertStatus(422)
            ->assertJsonPath('error', 'You cannot buy your own produce');
    }

    public function test_buyer_cannot_touch_another_buyers_basket_item(): void
    {
        $this->actingAsUser($this->buyer)
            ->postJson('/api/store/cart/items', ['stock_id' => $this->maize->id, 'quantity_kg' => 5]);
        $itemId = $this->actingAsUser($this->buyer)->getJson('/api/store/cart')->json('data.items.0.id');

        $this->actingAsUser($this->userWithRole('buyer'))
            ->deleteJson("/api/store/cart/items/{$itemId}")
            ->assertNotFound();

        $this->actingAsUser($this->buyer)->getJson('/api/store/cart')->assertJsonPath('data.item_count', 1);
    }

    // -------------------------------------------------------------- checkout

    public function test_checkout_reserves_stock_creates_unpaid_orders_and_empties_the_basket(): void
    {
        $checkout = $this->checkoutFor($this->buyer, quantityKg: 30);

        $this->assertSame(StoreCheckout::STATUS_AWAITING_PAYMENT, $checkout['status']);
        $this->assertSame(15000.0, (float) $checkout['total_amount']);
        $this->assertSame(StorePayment::STATUS_PENDING, $checkout['payment']['status']);
        $this->assertStringStartsWith('SIM-', $checkout['payment']['provider_reference']);
        $this->assertCount(1, $checkout['orders']);
        $this->assertSame('pending_payment', $checkout['orders'][0]['status']);

        $this->assertSame(70.0, (float) $this->maize->fresh()->quantity_kg);
        $this->assertSame((string) $this->seller->id, (string) StoreOrder::first()->seller_user_id);
        $this->actingAsUser($this->buyer)->getJson('/api/store/cart')->assertJsonPath('data.item_count', 0);
    }

    public function test_checkout_with_the_same_idempotency_key_is_processed_once(): void
    {
        $this->addToCart($this->buyer, 30);
        $payload = $this->checkoutPayload('retry-key-123');

        $first = $this->actingAsUser($this->buyer)->postJson('/api/store/checkout', $payload)->assertCreated();
        $second = $this->actingAsUser($this->buyer)->postJson('/api/store/checkout', $payload)->assertCreated();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, StoreCheckout::count());
        $this->assertSame(70.0, (float) $this->maize->fresh()->quantity_kg);
    }

    public function test_checkout_refuses_to_oversell_when_another_buyer_got_there_first(): void
    {
        $rival = $this->userWithRole('buyer');
        $this->addToCart($this->buyer, 60);
        $this->addToCart($rival, 60);

        $this->actingAsUser($this->buyer)
            ->postJson('/api/store/checkout', $this->checkoutPayload())
            ->assertCreated();

        $this->actingAsUser($rival)
            ->postJson('/api/store/checkout', $this->checkoutPayload())
            ->assertStatus(422)
            ->assertJsonPath('error', 'Only 40 kg of Maize is available');

        $this->assertSame(40.0, (float) $this->maize->fresh()->quantity_kg);
    }

    public function test_checkout_rejects_an_empty_basket_and_a_non_cameroon_phone(): void
    {
        $this->actingAsUser($this->buyer)
            ->postJson('/api/store/checkout', $this->checkoutPayload())
            ->assertStatus(422)
            ->assertJsonPath('error', 'Your basket is empty');

        $this->addToCart($this->buyer, 5);
        $this->actingAsUser($this->buyer)
            ->postJson('/api/store/checkout', ['payer_phone' => '+33612345678'] + $this->checkoutPayload())
            ->assertStatus(422)
            ->assertJsonValidationErrors('payer_phone');
    }

    // --------------------------------------------------------------- payment

    public function test_approved_payment_marks_orders_paid(): void
    {
        $checkout = $this->checkoutFor($this->buyer, quantityKg: 30);

        $this->actingAsUser($this->buyer)
            ->postJson("/api/store/payments/{$checkout['payment']['id']}/simulate", ['outcome' => 'approve'])
            ->assertOk()
            ->assertJsonPath('data.status', StoreCheckout::STATUS_PAID)
            ->assertJsonPath('data.payment.status', StorePayment::STATUS_SUCCESSFUL)
            ->assertJsonPath('data.orders.0.status', 'paid');

        $this->assertSame(70.0, (float) $this->maize->fresh()->quantity_kg);
    }

    public function test_declined_payment_cancels_orders_and_returns_the_goods(): void
    {
        $checkout = $this->checkoutFor($this->buyer, quantityKg: 100);
        $this->assertSame('sold', $this->maize->fresh()->status);

        $this->actingAsUser($this->buyer)
            ->postJson("/api/store/payments/{$checkout['payment']['id']}/simulate", ['outcome' => 'decline'])
            ->assertOk()
            ->assertJsonPath('data.status', StoreCheckout::STATUS_FAILED)
            ->assertJsonPath('data.orders.0.status', 'cancelled');

        $stock = $this->maize->fresh();
        $this->assertSame(100.0, (float) $stock->quantity_kg);
        $this->assertSame('in_stock', $stock->status);
    }

    public function test_unapproved_payment_expires_and_returns_the_goods(): void
    {
        $checkout = $this->checkoutFor($this->buyer, quantityKg: 30);

        $this->travel(16)->minutes();

        $this->actingAsUser($this->buyer)
            ->getJson("/api/store/payments/{$checkout['payment']['id']}")
            ->assertOk()
            ->assertJsonPath('data.status', StoreCheckout::STATUS_EXPIRED)
            ->assertJsonPath('data.payment.status', StorePayment::STATUS_EXPIRED);

        $this->assertSame(100.0, (float) $this->maize->fresh()->quantity_kg);
    }

    public function test_expiry_command_releases_overdue_checkouts(): void
    {
        $this->checkoutFor($this->buyer, quantityKg: 30);
        $this->travel(16)->minutes();

        $this->artisan('store:expire-payments')->assertSuccessful();

        $this->assertSame(StorePayment::STATUS_EXPIRED, StorePayment::first()->status);
        $this->assertSame(100.0, (float) $this->maize->fresh()->quantity_kg);
    }

    public function test_another_buyer_cannot_see_or_settle_my_payment(): void
    {
        $checkout = $this->checkoutFor($this->buyer, quantityKg: 10);
        $stranger = $this->userWithRole('buyer');

        $this->actingAsUser($stranger)->getJson("/api/store/payments/{$checkout['payment']['id']}")->assertNotFound();
        $this->actingAsUser($stranger)
            ->postJson("/api/store/payments/{$checkout['payment']['id']}/simulate", ['outcome' => 'approve'])
            ->assertNotFound();

        $this->assertSame(StorePayment::STATUS_PENDING, StorePayment::first()->status);
    }

    public function test_webhook_rejects_unsigned_calls_and_settles_signed_ones_exactly_once(): void
    {
        $checkout = $this->checkoutFor($this->buyer, quantityKg: 10);
        $body = json_encode(['reference' => $checkout['payment']['provider_reference'], 'status' => 'successful']);

        $this->call('POST', '/api/store/payments/webhook/simulated', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SIGNATURE' => 'forged',
        ], $body)->assertUnauthorized();
        $this->assertSame(StorePayment::STATUS_PENDING, StorePayment::first()->status);

        $signed = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SIGNATURE' => hash_hmac('sha256', $body, 'test-webhook-secret'),
        ];
        $this->call('POST', '/api/store/payments/webhook/simulated', [], [], [], $signed, $body)
            ->assertOk()
            ->assertJsonPath('payment_status', StorePayment::STATUS_SUCCESSFUL);
        $paidAt = StorePayment::first()->paid_at;

        // A replayed callback changes nothing.
        $this->travel(5)->minutes();
        $this->call('POST', '/api/store/payments/webhook/simulated', [], [], [], $signed, $body)->assertOk();
        $this->assertEquals($paidAt, StorePayment::first()->paid_at);
        $this->assertSame('paid', StoreOrder::first()->status);
    }

    // ------------------------------------------------------ order lifecycle

    public function test_order_lifecycle_is_enforced_by_role_and_by_step(): void
    {
        $checkout = $this->checkoutFor($this->buyer, quantityKg: 10);
        $orderId = $checkout['orders'][0]['id'];

        // Nobody can mark an order paid by hand.
        $this->actingAsUser($this->seller)
            ->patchJson("/api/store/orders/{$orderId}/status", ['status' => 'paid'])
            ->assertStatus(422);

        // The seller cannot ship before payment.
        $this->actingAsUser($this->seller)
            ->patchJson("/api/store/orders/{$orderId}/status", ['status' => 'shipped'])
            ->assertStatus(422);

        $this->actingAsUser($this->buyer)
            ->postJson("/api/store/payments/{$checkout['payment']['id']}/simulate", ['outcome' => 'approve']);

        // The buyer cannot skip ahead to completed.
        $this->actingAsUser($this->buyer)
            ->patchJson("/api/store/orders/{$orderId}/status", ['status' => 'completed'])
            ->assertStatus(422);

        // The buyer cannot ship; the seller can.
        $this->actingAsUser($this->buyer)
            ->patchJson("/api/store/orders/{$orderId}/status", ['status' => 'shipped'])
            ->assertForbidden();
        $this->actingAsUser($this->seller)
            ->patchJson("/api/store/orders/{$orderId}/status", ['status' => 'shipped'])
            ->assertOk()
            ->assertJsonPath('status', 'shipped');

        $this->actingAsUser($this->buyer)
            ->patchJson("/api/store/orders/{$orderId}/status", ['status' => 'delivered'])
            ->assertOk();
        $this->actingAsUser($this->buyer)
            ->patchJson("/api/store/orders/{$orderId}/status", ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('status', 'completed');
    }

    public function test_other_farmers_and_buyers_cannot_see_or_change_the_order(): void
    {
        $checkout = $this->checkoutFor($this->buyer, quantityKg: 10);
        $orderId = $checkout['orders'][0]['id'];
        $otherFarmer = $this->userWithRole('farmer');

        $this->actingAsUser($otherFarmer)->getJson("/api/store/orders/{$orderId}")->assertNotFound();
        $this->actingAsUser($otherFarmer)
            ->patchJson("/api/store/orders/{$orderId}/status", ['status' => 'cancelled'])
            ->assertNotFound();
        $this->actingAsUser($this->userWithRole('buyer'))->getJson("/api/store/orders/{$orderId}")->assertNotFound();

        $this->actingAsUser($this->seller)->getJson('/api/store/orders')->assertJsonCount(1, 'data');
        $this->actingAsUser($otherFarmer)->getJson('/api/store/orders')->assertJsonCount(0, 'data');
    }

    public function test_buyer_cancelling_an_unpaid_order_cancels_the_checkout_and_restocks(): void
    {
        $checkout = $this->checkoutFor($this->buyer, quantityKg: 25);

        $this->actingAsUser($this->buyer)
            ->patchJson("/api/store/orders/{$checkout['orders'][0]['id']}/status", ['status' => 'cancelled'])
            ->assertOk()
            ->assertJsonPath('status', 'cancelled');

        $this->assertSame(StoreCheckout::STATUS_CANCELLED, StoreCheckout::first()->status);
        $this->assertSame(StorePayment::STATUS_FAILED, StorePayment::first()->status);
        $this->assertSame(100.0, (float) $this->maize->fresh()->quantity_kg);
    }

    public function test_order_dates_survive_status_changes(): void
    {
        $checkout = $this->checkoutFor($this->buyer, quantityKg: 10);
        $createdAt = StoreOrder::first()->created_at;

        $this->travel(2)->hours();
        $this->actingAsUser($this->buyer)
            ->postJson("/api/store/payments/{$checkout['payment']['id']}/simulate", ['outcome' => 'approve']);

        $this->assertEquals($createdAt, StoreOrder::first()->created_at);
    }

    // --------------------------------------------------------------- helpers

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role])->save();

        return $user;
    }

    private function stockFor(User $farmerUser, float $quantityKg, float $pricePerKg): Stock
    {
        $farmer = Farmer::query()->forceCreate([
            'id' => (string) Str::uuid(),
            'user_id' => $farmerUser->id,
            'farm_name' => 'Ferme ' . $farmerUser->id,
            'farm_size' => 2,
            'crops' => ['maize'],
            'region' => 'Centre',
            'village' => 'Obala',
        ]);

        return Stock::query()->forceCreate([
            'id' => (string) Str::uuid(),
            'crop_type' => 'Maize',
            'quantity_kg' => $quantityKg,
            'capacity_used' => 0,
            'capacity_total' => 10000,
            'entry_date' => now()->toDateString(),
            'status' => 'in_stock',
            'validation_status' => 'approved',
            'price_per_kg' => $pricePerKg,
            'currency' => 'FCFA',
            'seller_id' => $farmer->id,
        ]);
    }

    private function actingAsUser(User $user): static
    {
        Sanctum::actingAs($user);

        return $this;
    }

    private function addToCart(User $buyer, float $quantityKg): void
    {
        $this->actingAsUser($buyer)
            ->postJson('/api/store/cart/items', ['stock_id' => $this->maize->id, 'quantity_kg' => $quantityKg])
            ->assertCreated();
    }

    /** @return array<string, mixed> */
    private function checkoutPayload(?string $key = null): array
    {
        return [
            'idempotency_key' => $key ?? (string) Str::uuid(),
            'payment_method' => 'mtn_momo',
            'payer_phone' => '6 77 12 34 56',
            'delivery_method' => 'pickup',
        ];
    }

    /** @return array<string, mixed> */
    private function checkoutFor(User $buyer, float $quantityKg): array
    {
        $this->addToCart($buyer, $quantityKg);

        return $this->actingAsUser($buyer)
            ->postJson('/api/store/checkout', $this->checkoutPayload())
            ->assertCreated()
            ->json('data');
    }
}
