<?php

namespace App\Store\Application\Payments;

use App\Models\Stock;
use App\Models\StoreCheckout;
use App\Models\StorePayment;
use App\Models\User;
use App\Notifications\Application\Services\NotificationApplicationService;
use App\Notifications\Domain\ValueObjects\NotificationType;
use App\Services\AuditLogger;
use App\Store\Application\Services\StockInventory;
use App\Store\Domain\Repositories\StoreOrderRepositoryInterface;
use App\Store\Domain\ValueObjects\StoreMoney;
use App\Store\Domain\ValueObjects\StoreOrderStatus;
use Illuminate\Support\Facades\DB;

/**
 * Applies a payment outcome to the checkout and its orders.
 *
 * Every entry point locks the payment row and acts only while it is still
 * pending, so a retried webhook or a double click settles exactly once.
 */
class PaymentSettlementService
{
    public function __construct(
        private readonly StoreOrderRepositoryInterface $orders,
        private readonly StockInventory $inventory,
        private readonly NotificationApplicationService $notifications,
    ) {}

    public function settleSuccess(string $paymentId): StorePayment
    {
        $justPaid = false;

        $payment = DB::transaction(function () use ($paymentId, &$justPaid) {
            /** @var StorePayment $payment */
            $payment = StorePayment::query()->lockForUpdate()->findOrFail($paymentId);

            if (!$payment->isPending()) {
                if (in_array($payment->status, [StorePayment::STATUS_FAILED, StorePayment::STATUS_EXPIRED], true)) {
                    // Money arrived after the goods were released: an operator must refund it.
                    AuditLogger::log(
                        action: 'store.payment.late_success_refund_required',
                        category: 'store',
                        metadata: [
                            'payment_id' => $payment->id,
                            'checkout_id' => $payment->checkout_id,
                            'amount' => (float) $payment->amount,
                        ],
                    );
                }

                return $payment;
            }

            $payment->status = StorePayment::STATUS_SUCCESSFUL;
            $payment->paid_at = now();
            $payment->save();

            StoreCheckout::query()->whereKey($payment->checkout_id)->update(['status' => StoreCheckout::STATUS_PAID]);

            foreach ($this->orders->findByCheckoutId($payment->checkout_id) as $order) {
                if ($order->getStatus() === StoreOrderStatus::PENDING_PAYMENT) {
                    $order->markPaid();
                    $this->orders->save($order);
                }
            }

            $justPaid = true;

            return $payment;
        });

        if ($justPaid) {
            AuditLogger::log(
                action: 'store.payment.successful',
                category: 'store',
                metadata: [
                    'payment_id' => $payment->id,
                    'checkout_id' => $payment->checkout_id,
                    'amount' => (float) $payment->amount,
                ],
            );
            $this->notifySellers($payment->checkout_id);
        }

        return $payment;
    }

    /**
     * @param  string  $paymentStatus  StorePayment::STATUS_FAILED or STATUS_EXPIRED
     * @param  string  $checkoutStatus  StoreCheckout::STATUS_FAILED, STATUS_EXPIRED or STATUS_CANCELLED
     */
    public function settleFailure(
        string $paymentId,
        string $reason,
        string $paymentStatus = StorePayment::STATUS_FAILED,
        string $checkoutStatus = StoreCheckout::STATUS_FAILED,
    ): StorePayment {
        return DB::transaction(function () use ($paymentId, $reason, $paymentStatus, $checkoutStatus) {
            /** @var StorePayment $payment */
            $payment = StorePayment::query()->lockForUpdate()->findOrFail($paymentId);

            if (!$payment->isPending()) {
                return $payment;
            }

            $payment->status = $paymentStatus;
            $payment->failure_reason = mb_substr($reason, 0, 255);
            $payment->save();

            StoreCheckout::query()->whereKey($payment->checkout_id)->update(['status' => $checkoutStatus]);

            foreach ($this->orders->findByCheckoutId($payment->checkout_id) as $order) {
                if ($order->getStatus() === StoreOrderStatus::PENDING_PAYMENT) {
                    $order->cancel();
                    $this->orders->save($order);
                    $this->inventory->release($order->getStockId(), $order->getQuantityKg());
                }
            }

            return $payment;
        });
    }

    /** Expire a pending payment whose window has closed. Safe to call on every read. */
    public function expireIfOverdue(StorePayment $payment): StorePayment
    {
        if (!$payment->isPending()) {
            return $payment;
        }

        $expiresAt = StoreCheckout::query()->whereKey($payment->checkout_id)->value('expires_at');
        if ($expiresAt === null || now()->lessThan($expiresAt)) {
            return $payment;
        }

        return $this->settleFailure(
            $payment->id,
            'The payment was not approved in time',
            StorePayment::STATUS_EXPIRED,
            StoreCheckout::STATUS_EXPIRED,
        );
    }

    private function notifySellers(string $checkoutId): void
    {
        $checkout = StoreCheckout::query()->with('buyer')->find($checkoutId);
        if ($checkout === null) {
            return;
        }

        foreach ($this->orders->findByCheckoutId($checkoutId) as $order) {
            $seller = $order->getSellerUserId() !== null ? User::find($order->getSellerUserId()) : null;
            if ($seller === null) {
                continue;
            }

            $crop = Stock::query()->whereKey($order->getStockId())->value('crop_type') ?? 'produce';
            $message = sprintf(
                "Paid order: %s kg of %s (%s %s).\n\nBuyer: %s\nPhone: %s\nDelivery: %s%s\n\nPlease prepare and ship the goods.",
                rtrim(rtrim(number_format($order->getQuantityKg(), 2, '.', ''), '0'), '.'),
                $crop,
                number_format((float) $order->getTotalAmount(), 0),
                StoreMoney::DISPLAY_LABEL,
                $checkout->buyer?->name ?? 'Unknown buyer',
                $checkout->delivery_phone ?: ($checkout->buyer?->phone ?? 'N/A'),
                $checkout->delivery_method,
                $checkout->delivery_city ? " ({$checkout->delivery_city})" : '',
            );

            try {
                $this->notifications->notify(
                    user: $seller,
                    type: NotificationType::fromString('system.alert'),
                    title: 'New paid order: ready to ship',
                    message: $message,
                    deepLink: '/dashboard/farmer',
                    idempotencyKey: "store.order.paid:{$order->getId()}",
                );
            } catch (\Throwable $e) {
                report($e); // a failed notification must not undo a settled payment
            }
        }
    }
}
