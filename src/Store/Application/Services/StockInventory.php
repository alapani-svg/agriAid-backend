<?php

namespace App\Store\Application\Services;

use App\Models\Stock;

/**
 * Moves kilograms between "for sale" and "committed to an order".
 * Callers must hold a row lock (lockForUpdate) on the stock inside a transaction.
 */
class StockInventory
{
    public function reserve(Stock $lockedStock, float $quantityKg): void
    {
        $remaining = round((float) $lockedStock->quantity_kg - $quantityKg, 2);

        $lockedStock->quantity_kg = max($remaining, 0);
        if ($remaining <= 0) {
            $lockedStock->status = 'sold';
        }
        $lockedStock->save();
    }

    /** Return kilograms from a cancelled/unpaid order to the sale pool. */
    public function release(string $stockId, float $quantityKg): void
    {
        $stock = Stock::query()->lockForUpdate()->find($stockId);
        if ($stock === null) {
            return;
        }

        $stock->quantity_kg = round((float) $stock->quantity_kg + $quantityKg, 2);
        if (in_array($stock->status, ['sold', 'reserved'], true) && (float) $stock->quantity_kg > 0) {
            $stock->status = 'in_stock';
        }
        $stock->save();
    }
}
