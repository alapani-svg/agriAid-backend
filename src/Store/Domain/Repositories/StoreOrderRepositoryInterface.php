<?php

namespace App\Store\Domain\Repositories;

use App\Store\Domain\Entities\StoreOrder;

interface StoreOrderRepositoryInterface
{
    public function save(StoreOrder $order): void;

    public function findById(string $id): ?StoreOrder;

    public function findByBuyerId(string $buyerId): array;

    /** @return StoreOrder[] orders where this user is the selling farmer */
    public function findBySellerUserId(string $sellerUserId): array;

    /** @return StoreOrder[] orders paid together in one checkout */
    public function findByCheckoutId(string $checkoutId): array;

    public function findByStockId(string $stockId): array;

    public function findAll(): array;

    public function delete(StoreOrder $order): void;
}
