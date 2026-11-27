<?php

namespace App\Store\Infrastructure\Persistence;

use App\Models\StoreOrder as EloquentStoreOrder;
use App\Store\Domain\Entities\StoreOrder;
use App\Store\Domain\Repositories\StoreOrderRepositoryInterface;
use App\Store\Domain\ValueObjects\StoreOrderStatus;

class EloquentStoreOrderRepository implements StoreOrderRepositoryInterface
{
    public function save(StoreOrder $order): void
    {
        $eloquent = EloquentStoreOrder::query()->find($order->getId());

        if ($eloquent === null) {
            $eloquent = new EloquentStoreOrder();
            $eloquent->id = $order->getId();
            $eloquent->created_at = $order->getCreatedAt()->format('Y-m-d H:i:s');
        }

        $eloquent->checkout_id = $order->getCheckoutId();
        $eloquent->stock_id = $order->getStockId();
        $eloquent->buyer_id = $order->getBuyerId();
        $eloquent->seller_user_id = $order->getSellerUserId();
        $eloquent->quantity_kg = $order->getQuantityKg();
        $eloquent->price_per_kg = $order->getPricePerKg();
        $eloquent->total_amount = $order->getTotalAmount();
        $eloquent->status = $order->getStatus()->toString();
        $eloquent->notes = $order->getNotes();
        $eloquent->delivery_method = $order->getDeliveryMethod();
        $eloquent->delivery_address = $order->getDeliveryAddress();
        $eloquent->delivery_city = $order->getDeliveryCity();
        $eloquent->delivery_phone = $order->getDeliveryPhone();
        $eloquent->delivery_notes = $order->getDeliveryNotes();
        $eloquent->updated_at = ($order->getUpdatedAt() ?? $order->getCreatedAt())->format('Y-m-d H:i:s');
        $eloquent->timestamps = false;

        $eloquent->save();
    }

    public function findById(string $id): ?StoreOrder
    {
        $eloquent = EloquentStoreOrder::find($id);

        return $eloquent === null ? null : $this->toDomain($eloquent);
    }

    public function findByBuyerId(string $buyerId): array
    {
        return EloquentStoreOrder::where('buyer_id', $buyerId)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($eloquent) => $this->toDomain($eloquent))
            ->all();
    }

    /** @return StoreOrder[] */
    public function findBySellerUserId(string $sellerUserId): array
    {
        return EloquentStoreOrder::where('seller_user_id', $sellerUserId)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($eloquent) => $this->toDomain($eloquent))
            ->all();
    }

    /** @return StoreOrder[] */
    public function findByCheckoutId(string $checkoutId): array
    {
        return EloquentStoreOrder::where('checkout_id', $checkoutId)
            ->get()
            ->map(fn ($eloquent) => $this->toDomain($eloquent))
            ->all();
    }

    public function findByStockId(string $stockId): array
    {
        return EloquentStoreOrder::where('stock_id', $stockId)
            ->get()
            ->map(fn ($eloquent) => $this->toDomain($eloquent))
            ->all();
    }

    public function findAll(): array
    {
        return EloquentStoreOrder::orderByDesc('created_at')
            ->get()
            ->map(fn ($eloquent) => $this->toDomain($eloquent))
            ->all();
    }

    public function delete(StoreOrder $order): void
    {
        EloquentStoreOrder::where('id', $order->getId())->delete();
    }

    private function toDomain(EloquentStoreOrder $eloquent): StoreOrder
    {
        return StoreOrder::reconstitute(
            id: $eloquent->id,
            checkoutId: $eloquent->checkout_id,
            stockId: $eloquent->stock_id,
            buyerId: (string) $eloquent->buyer_id,
            sellerUserId: $eloquent->seller_user_id !== null ? (string) $eloquent->seller_user_id : null,
            quantityKg: (float) $eloquent->quantity_kg,
            pricePerKg: $eloquent->price_per_kg !== null ? (float) $eloquent->price_per_kg : null,
            totalAmount: $eloquent->total_amount !== null ? (float) $eloquent->total_amount : null,
            status: StoreOrderStatus::tryFrom((string) $eloquent->status) ?? StoreOrderStatus::PENDING_PAYMENT,
            notes: $eloquent->notes,
            deliveryMethod: $eloquent->delivery_method,
            deliveryAddress: $eloquent->delivery_address,
            deliveryPhone: $eloquent->delivery_phone,
            deliveryCity: $eloquent->delivery_city,
            deliveryNotes: $eloquent->delivery_notes,
            createdAt: \DateTimeImmutable::createFromInterface($eloquent->created_at ?? now()),
            updatedAt: $eloquent->updated_at !== null ? \DateTimeImmutable::createFromInterface($eloquent->updated_at) : null,
        );
    }
}
