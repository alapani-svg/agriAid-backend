<?php

namespace App\Store\Application\Services;

use App\Models\Stock;
use App\Store\Domain\ValueObjects\StoreMoney;

/**
 * Single source of truth for what a stock lot costs, who sells it and whether it
 * can be bought. Prices are always computed here — never taken from the client.
 */
class StoreStockCatalog
{

    public function effectivePricePerKg(Stock $stock): ?float
    {
        if ($stock->price_per_kg === null) {
            return null;
        }

        $base = (float) $stock->price_per_kg;
        $discount = $this->activeFlashDiscount($stock);

        return round($base * (1 - $discount / 100), 2);
    }

    public function activeFlashDiscount(Stock $stock): float
    {
        $percent = (float) ($stock->flash_discount_percent ?? 0);
        $expiresAt = $stock->flash_discount_expires_at;

        $active = (bool) $stock->is_urgent_sale
            && $percent > 0
            && ($expiresAt === null || now()->isBefore($expiresAt));

        return $active ? min($percent, 100.0) : 0.0;
    }

    public function sellerUserId(Stock $stock): ?int
    {
        $farmer = $stock->seller ?? $stock->harvest?->farmer;

        return $farmer?->user_id !== null ? (int) $farmer->user_id : null;
    }

    /**
     * @throws \DomainException with a buyer-readable reason
     */
    public function assertPurchasable(Stock $stock, float $quantityKg, int|string $buyerId): void
    {
        if ($stock->status !== 'in_stock' || $stock->validation_status !== 'approved' || $stock->price_per_kg === null) {
            throw new \DomainException("{$stock->crop_type} is no longer available for sale");
        }

        $currency = strtoupper((string) ($stock->currency ?? 'FCFA'));
        if (!in_array($currency, StoreMoney::ACCEPTED_LISTING_CURRENCIES, true)) {
            throw new \DomainException("{$stock->crop_type} is priced in an unsupported currency ({$currency})");
        }

        if ($quantityKg <= 0) {
            throw new \DomainException('Quantity must be greater than 0');
        }

        if ($quantityKg > (float) $stock->quantity_kg) {
            throw new \DomainException(sprintf(
                'Only %s kg of %s is available',
                rtrim(rtrim(number_format((float) $stock->quantity_kg, 2, '.', ''), '0'), '.'),
                $stock->crop_type,
            ));
        }

        if ((string) $this->sellerUserId($stock) === (string) $buyerId) {
            throw new \DomainException('You cannot buy your own produce');
        }
    }
}
