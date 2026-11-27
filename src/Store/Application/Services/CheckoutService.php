<?php

namespace App\Store\Application\Services;

use App\Models\Cart;
use App\Models\Stock;
use App\Models\StoreCheckout;
use App\Models\StorePayment;
use App\Models\User;
use App\Store\Application\Payments\MobileMoneyGateway;
use App\Store\Application\Payments\PaymentSettlementService;
use App\Store\Domain\Entities\StoreOrder;
use App\Store\Domain\Repositories\StoreOrderRepositoryInterface;
use App\Store\Domain\ValueObjects\StoreMoney;
use App\Store\Presentation\DTOs\CheckoutData;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns the buyer's basket into one checkout: one order per basket line (so each
 * farmer sees and ships only their own goods) and one mobile-money payment for the total.
 */
class CheckoutService
{
    public function __construct(
        private readonly StoreStockCatalog $catalog,
        private readonly StockInventory $inventory,
        private readonly StoreOrderRepositoryInterface $orders,
        private readonly MobileMoneyGateway $gateway,
        private readonly PaymentSettlementService $settlement,
    ) {}

    /**
     * @throws \DomainException when the basket is empty or a line cannot be bought
     */
    public function checkout(User $buyer, CheckoutData $data): StoreCheckout
    {
        // A retried request (double click, flaky network) returns the original checkout.
        $existing = $this->findExisting($buyer, $data->idempotencyKey);
        if ($existing !== null) {
            return $existing;
        }

        try {
            $checkout = DB::transaction(fn () => $this->createCheckout($buyer, $data));
        } catch (UniqueConstraintViolationException $e) {
            $existing = $this->findExisting($buyer, $data->idempotencyKey);
            if ($existing !== null) {
                return $existing;
            }
            throw $e;
        }

        $payment = StorePayment::query()->where('checkout_id', $checkout->id)->firstOrFail();

        try {
            $payment->provider_reference = $this->gateway->requestPayment($payment);
            $payment->save();
        } catch (\Throwable $e) {
            report($e);
            $this->settlement->settleFailure($payment->id, 'The payment provider rejected the request');
        }

        return $checkout->fresh(['payment', 'orders']);
    }

    private function createCheckout(User $buyer, CheckoutData $data): StoreCheckout
    {
        $cart = Cart::query()->where('buyer_id', $buyer->id)->first();
        $items = $cart?->items()->orderBy('stock_id')->get() ?? collect();

        if ($items->isEmpty()) {
            throw new \DomainException('Your basket is empty');
        }

        // Lock every stock row in a stable order (by id) so concurrent checkouts cannot
        // oversell and cannot deadlock each other.
        $stocks = Stock::query()
            ->with(['seller', 'harvest.farmer'])
            ->whereIn('id', $items->pluck('stock_id')->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $lines = [];
        $total = 0.0;
        foreach ($items as $item) {
            $stock = $stocks->get($item->stock_id);
            if ($stock === null) {
                throw new \DomainException('A product in your basket no longer exists');
            }

            $quantity = (float) $item->quantity_kg;
            $this->catalog->assertPurchasable($stock, $quantity, $buyer->id);

            $unitPrice = (float) $this->catalog->effectivePricePerKg($stock);
            $lineTotal = round($quantity * $unitPrice, 2);
            $total += $lineTotal;

            $lines[] = compact('stock', 'quantity', 'unitPrice', 'lineTotal');
        }

        $checkout = StoreCheckout::query()->create([
            'buyer_id' => $buyer->id,
            'idempotency_key' => $data->idempotencyKey,
            'status' => StoreCheckout::STATUS_AWAITING_PAYMENT,
            'total_amount' => round($total, 2),
            'currency' => StoreMoney::CURRENCY,
            'delivery_method' => $data->deliveryMethod,
            'delivery_address' => $data->deliveryAddress,
            'delivery_city' => $data->deliveryCity,
            'delivery_phone' => $data->deliveryPhone,
            'delivery_notes' => $data->deliveryNotes,
            'expires_at' => now()->addMinutes($this->paymentWindowMinutes()),
        ]);

        foreach ($lines as $line) {
            $this->inventory->reserve($line['stock'], $line['quantity']);

            $sellerUserId = $this->catalog->sellerUserId($line['stock']);
            $this->orders->save(StoreOrder::create(
                id: (string) Str::uuid(),
                stockId: $line['stock']->id,
                buyerId: (string) $buyer->id,
                quantityKg: $line['quantity'],
                pricePerKg: $line['unitPrice'],
                totalAmount: $line['lineTotal'],
                notes: $data->deliveryNotes,
                deliveryMethod: $data->deliveryMethod,
                deliveryAddress: $data->deliveryAddress,
                deliveryPhone: $data->deliveryPhone,
                deliveryCity: $data->deliveryCity,
                deliveryNotes: $data->deliveryNotes,
                checkoutId: $checkout->id,
                sellerUserId: $sellerUserId !== null ? (string) $sellerUserId : null,
            ));
        }

        StorePayment::query()->create([
            'checkout_id' => $checkout->id,
            'buyer_id' => $buyer->id,
            'amount' => $checkout->total_amount,
            'currency' => StoreMoney::CURRENCY,
            'method' => $data->paymentMethod,
            'payer_phone' => $data->payerPhone,
            'provider' => $this->gateway->providerName(),
            'status' => StorePayment::STATUS_PENDING,
        ]);

        $cart->items()->delete();

        return $checkout;
    }

    private function findExisting(User $buyer, string $idempotencyKey): ?StoreCheckout
    {
        return StoreCheckout::query()
            ->with(['payment', 'orders'])
            ->where('buyer_id', $buyer->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
    }

    private function paymentWindowMinutes(): int
    {
        return max(1, (int) config('services.mobile_money.payment_window_minutes', 15));
    }
}
