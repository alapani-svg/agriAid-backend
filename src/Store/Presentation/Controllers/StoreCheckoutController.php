<?php

namespace App\Store\Presentation\Controllers;

use App\Models\StoreCheckout;
use App\Models\StorePayment;
use App\Services\AuditLogger;
use App\Store\Application\Payments\PaymentSettlementService;
use App\Store\Application\Services\CheckoutService;
use App\Store\Presentation\DTOs\CheckoutData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Checkout and mobile-money payment.
 *
 *   POST /api/store/checkout                      basket → checkout + pending payment
 *   GET  /api/store/payments/{id}                 poll payment status (buyer/admin)
 *   POST /api/store/payments/{id}/simulate        demo only: approve/decline "on the phone"
 *   POST /api/store/payments/webhook/simulated    provider callback, HMAC-signed, no auth
 */
class StoreCheckoutController
{
    public function __construct(
        private readonly CheckoutService $checkouts,
        private readonly PaymentSettlementService $settlement,
    ) {}

    public function checkout(Request $request): JsonResponse
    {
        // Normalise phone numbers before validating ("6 77 12 34 56" → "677123456").
        $request->merge(array_filter([
            'payer_phone' => $this->normalisePhone($request->input('payer_phone')),
            'delivery_phone' => $this->normalisePhone($request->input('delivery_phone')),
        ], fn ($v) => $v !== null));

        $cameroonMobile = 'regex:/^(\+?237)?6\d{8}$/';
        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:100'],
            'payment_method' => ['required', Rule::in(StorePayment::METHODS)],
            'payer_phone' => ['required', 'string', $cameroonMobile],
            'delivery_method' => ['required', Rule::in(['pickup', 'delivery', 'transport'])],
            'delivery_address' => ['nullable', 'required_if:delivery_method,delivery', 'string', 'max:255'],
            'delivery_city' => ['nullable', 'string', 'max:100'],
            'delivery_phone' => ['nullable', 'required_if:delivery_method,delivery', 'string', $cameroonMobile],
            'delivery_notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'payer_phone.regex' => 'Enter a Cameroon mobile number, e.g. 6XX XXX XXX',
            'delivery_phone.regex' => 'Enter a Cameroon mobile number, e.g. 6XX XXX XXX',
        ]);

        try {
            $checkout = $this->checkouts->checkout($request->user(), CheckoutData::fromValidated($validated));
        } catch (\DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        AuditLogger::log(
            action: 'store.checkout.created',
            category: 'store',
            metadata: [
                'checkout_id' => $checkout->id,
                'total_amount' => (float) $checkout->total_amount,
                'orders' => $checkout->orders->count(),
            ],
        );

        return response()->json(['data' => $this->checkoutToArray($checkout)], 201);
    }

    public function showPayment(Request $request, string $id): JsonResponse
    {
        $payment = $this->visiblePayment($request, $id);
        if ($payment === null) {
            return response()->json(['error' => 'Payment not found'], 404);
        }

        $payment = $this->settlement->expireIfOverdue($payment);
        $checkout = StoreCheckout::query()->with(['payment', 'orders'])->findOrFail($payment->checkout_id);

        return response()->json(['data' => $this->checkoutToArray($checkout)]);
    }

    /** Demo stand-in for the payer approving or declining the prompt on their phone. */
    public function simulate(Request $request, string $id): JsonResponse
    {
        if (config('services.mobile_money.driver') !== 'simulated') {
            return response()->json(['error' => 'Not available'], 404);
        }

        $data = $request->validate(['outcome' => ['required', Rule::in(['approve', 'decline'])]]);

        $payment = $this->visiblePayment($request, $id, buyerOnly: true);
        if ($payment === null) {
            return response()->json(['error' => 'Payment not found'], 404);
        }

        $payment = $this->settlement->expireIfOverdue($payment);
        if ($payment->isPending()) {
            $data['outcome'] === 'approve'
                ? $this->settlement->settleSuccess($payment->id)
                : $this->settlement->settleFailure($payment->id, 'Declined by the payer');
        }

        $checkout = StoreCheckout::query()->with(['payment', 'orders'])->findOrFail($payment->checkout_id);

        return response()->json(['data' => $this->checkoutToArray($checkout)]);
    }

    /**
     * Provider callback. Body: {"reference": "...", "status": "successful"|"failed", "reason": "..."}.
     * Header X-Signature: hex HMAC-SHA256 of the raw body with MOBILE_MONEY_WEBHOOK_SECRET.
     * Replays are harmless: settlement only acts on pending payments.
     */
    public function webhook(Request $request): JsonResponse
    {
        $secret = (string) config('services.mobile_money.webhook_secret');
        if ($secret === '') {
            return response()->json(['error' => 'Webhook not configured'], 503);
        }

        $expected = hash_hmac('sha256', $request->getContent(), $secret);
        if (!hash_equals($expected, (string) $request->header('X-Signature'))) {
            return response()->json(['error' => 'Invalid signature'], 401);
        }

        $data = $request->validate([
            'reference' => ['required', 'string', 'max:100'],
            'status' => ['required', Rule::in(['successful', 'failed'])],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $payment = StorePayment::query()->where('provider_reference', $data['reference'])->first();
        if ($payment === null) {
            return response()->json(['error' => 'Unknown payment reference'], 404);
        }

        $payment = $data['status'] === 'successful'
            ? $this->settlement->settleSuccess($payment->id)
            : $this->settlement->settleFailure($payment->id, $data['reason'] ?? 'Declined by the provider');

        return response()->json(['received' => true, 'payment_status' => $payment->status]);
    }

    private function visiblePayment(Request $request, string $id, bool $buyerOnly = false): ?StorePayment
    {
        $user = $request->user();
        $query = StorePayment::query()->whereKey($id);

        if ($buyerOnly || $user->role !== 'admin') {
            $query->where('buyer_id', $user->id);
        }

        return $query->first();
    }

    private function normalisePhone(mixed $phone): ?string
    {
        if (!is_string($phone) || trim($phone) === '') {
            return null;
        }

        return preg_replace('/[\s\-().]/', '', $phone);
    }

    /**
     * @return array<string, mixed>
     */
    private function checkoutToArray(StoreCheckout $checkout): array
    {
        $payment = $checkout->payment;

        return [
            'id' => $checkout->id,
            'status' => $checkout->status,
            'total_amount' => (float) $checkout->total_amount,
            'currency' => $checkout->currency,
            'delivery_method' => $checkout->delivery_method,
            'delivery_city' => $checkout->delivery_city,
            'expires_at' => $checkout->expires_at?->toIso8601String(),
            'created_at' => $checkout->created_at?->toIso8601String(),
            'payment' => $payment === null ? null : [
                'id' => $payment->id,
                'status' => $payment->status,
                'method' => $payment->method,
                'payer_phone' => $payment->payer_phone,
                'amount' => (float) $payment->amount,
                'provider_reference' => $payment->provider_reference,
                'failure_reason' => $payment->failure_reason,
                'paid_at' => $payment->paid_at?->toIso8601String(),
                'is_simulated' => $payment->provider === 'simulated',
            ],
            'orders' => $checkout->orders->map(fn ($order) => [
                'id' => $order->id,
                'stock_id' => $order->stock_id,
                'quantity_kg' => (float) $order->quantity_kg,
                'price_per_kg' => $order->price_per_kg !== null ? (float) $order->price_per_kg : null,
                'total_amount' => $order->total_amount !== null ? (float) $order->total_amount : null,
                'status' => $order->status,
            ])->values()->all(),
        ];
    }
}
