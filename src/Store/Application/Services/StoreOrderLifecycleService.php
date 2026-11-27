<?php

namespace App\Store\Application\Services;

use App\Models\Stock;
use App\Models\StoreCheckout;
use App\Models\StoreOrder as EloquentStoreOrder;
use App\Models\StorePayment;
use App\Models\User;
use App\Services\AuditLogger;
use App\Store\Application\Payments\PaymentSettlementService;
use App\Store\Domain\Entities\StoreOrder;
use App\Store\Domain\Exceptions\StoreOrderActionForbidden;
use App\Store\Domain\Exceptions\StoreOrderNotFound;
use App\Store\Domain\Repositories\StoreOrderRepositoryInterface;
use App\Store\Domain\ValueObjects\StoreOrderStatus;
use Illuminate\Support\Facades\DB;

/**
 * Who may move an order where:
 *   shipped              → the selling farmer (or admin)
 *   delivered, completed → the buyer (or admin)
 *   cancelled            → buyer/admin while unpaid; seller/admin once paid (refund required)
 *   paid                 → only the payment settlement, never by hand
 */
class StoreOrderLifecycleService
{
    public function __construct(
        private readonly StoreOrderRepositoryInterface $orders,
        private readonly StockInventory $inventory,
        private readonly PaymentSettlementService $settlement,
    ) {}

    public function canView(User $user, StoreOrder $order): bool
    {
        return $user->role === 'admin' || $order->isBuyer($user->id) || $order->isSeller($user->id);
    }

    /**
     * @throws StoreOrderNotFound when missing or not visible to this user
     */
    public function findVisible(User $user, string $orderId): StoreOrder
    {
        $order = $this->orders->findById($orderId);
        if ($order === null || !$this->canView($user, $order)) {
            throw new StoreOrderNotFound('Order not found');
        }

        return $order;
    }

    /**
     * @throws StoreOrderNotFound
     * @throws StoreOrderActionForbidden
     * @throws \DomainException for a transition the lifecycle does not allow
     */
    public function changeStatus(User $actor, string $orderId, StoreOrderStatus $target): StoreOrder
    {
        $order = $this->findVisible($actor, $orderId);
        $this->authorize($actor, $order, $target);

        // Cancelling before payment cancels the whole checkout through its payment, so every
        // order paid together is cancelled and restocked consistently.
        if ($target === StoreOrderStatus::CANCELLED
            && $order->getStatus() === StoreOrderStatus::PENDING_PAYMENT
            && $order->getCheckoutId() !== null) {
            $payment = StorePayment::query()->where('checkout_id', $order->getCheckoutId())->first();
            if ($payment !== null && $payment->isPending()) {
                $this->settlement->settleFailure(
                    $payment->id,
                    $actor->role === 'admin' ? 'Cancelled by an administrator' : 'Cancelled by the buyer',
                    StorePayment::STATUS_FAILED,
                    StoreCheckout::STATUS_CANCELLED,
                );

                return $this->orders->findById($orderId);
            }
        }

        return DB::transaction(function () use ($actor, $orderId, $target) {
            // Lock the row so two concurrent updates cannot both pass the transition check.
            EloquentStoreOrder::query()->lockForUpdate()->find($orderId);
            $order = $this->orders->findById($orderId);
            $wasPaid = $order->getStatus() === StoreOrderStatus::PAID;

            $order->transitionTo($target);
            $this->orders->save($order);

            if ($target === StoreOrderStatus::CANCELLED) {
                $this->returnGoods($order);

                if ($wasPaid) {
                    AuditLogger::log(
                        action: 'store.order.cancelled_after_payment_refund_required',
                        category: 'store',
                        metadata: [
                            'order_id' => $order->getId(),
                            'checkout_id' => $order->getCheckoutId(),
                            'amount' => $order->getTotalAmount(),
                            'cancelled_by' => $actor->id,
                        ],
                    );
                }
            }

            return $order;
        });
    }

    private function authorize(User $actor, StoreOrder $order, StoreOrderStatus $target): void
    {
        $isAdmin = $actor->role === 'admin';
        $isBuyer = $order->isBuyer($actor->id);
        $isSeller = $order->isSeller($actor->id);

        $allowed = match ($target) {
            StoreOrderStatus::PAID, StoreOrderStatus::PENDING_PAYMENT => false,
            StoreOrderStatus::SHIPPED => $isSeller || $isAdmin,
            StoreOrderStatus::DELIVERED, StoreOrderStatus::COMPLETED => $isBuyer || $isAdmin,
            StoreOrderStatus::CANCELLED => $order->getStatus() === StoreOrderStatus::PENDING_PAYMENT
                ? $isBuyer || $isAdmin
                : $isSeller || $isAdmin,
        };

        if ($allowed) {
            return;
        }

        throw new StoreOrderActionForbidden(match ($target) {
            StoreOrderStatus::PAID, StoreOrderStatus::PENDING_PAYMENT => 'Payment status is set automatically by the payment provider',
            StoreOrderStatus::SHIPPED => 'Only the selling farmer can mark this order as shipped',
            StoreOrderStatus::DELIVERED, StoreOrderStatus::COMPLETED => 'Only the buyer can confirm receipt of the goods',
            StoreOrderStatus::CANCELLED => 'You are not allowed to cancel this order',
        });
    }

    private function returnGoods(StoreOrder $order): void
    {
        if ($order->getCheckoutId() !== null) {
            // Checkout orders took kilograms out of the stock when they were placed.
            $this->inventory->release($order->getStockId(), $order->getQuantityKg());

            return;
        }

        // Legacy orders (before the basket) only flagged the whole lot as reserved.
        $stock = Stock::query()->lockForUpdate()->find($order->getStockId());
        if ($stock !== null && $stock->status === 'reserved') {
            $stock->status = 'in_stock';
            $stock->save();
        }
    }
}
