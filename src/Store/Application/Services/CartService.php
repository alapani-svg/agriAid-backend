<?php

namespace App\Store\Application\Services;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Stock;
use App\Models\User;
use App\Store\Domain\ValueObjects\StoreMoney;
use Illuminate\Support\Facades\Storage;

/**
 * The buyer's basket. Lines hold only a stock id and a quantity; prices and
 * availability are recomputed on every read so the basket can never go stale.
 */
class CartService
{
    public function __construct(private readonly StoreStockCatalog $catalog) {}

    /**
     * @return array{items: array<int, array<string, mixed>>, total_amount: float, currency: string, item_count: int, has_problems: bool}
     */
    public function summary(User $buyer): array
    {
        $cart = Cart::query()->where('buyer_id', $buyer->id)->first();
        $items = $cart === null
            ? collect()
            : $cart->items()
                ->with(['stock.seller.user', 'stock.harvest.farmer.user', 'stock.warehouse'])
                ->orderBy('id')
                ->get();

        $lines = $items->map(fn (CartItem $item) => $this->line($item, $buyer))->values()->all();

        $total = 0.0;
        foreach ($lines as $line) {
            if ($line['is_available']) {
                $total += $line['line_total'];
            }
        }

        return [
            'items' => $lines,
            'total_amount' => round($total, 2),
            'currency' => StoreMoney::CURRENCY,
            'item_count' => count($lines),
            'has_problems' => in_array(false, array_column($lines, 'is_available'), true),
        ];
    }

    public function addItem(User $buyer, string $stockId, float $quantityKg): array
    {
        $quantityKg = round($quantityKg, 2);
        $stock = Stock::query()->with(['seller', 'harvest.farmer'])->find($stockId);
        if ($stock === null) {
            throw new \DomainException('This product does not exist');
        }

        $cart = Cart::query()->firstOrCreate(['buyer_id' => $buyer->id]);
        $existing = $cart->items()->where('stock_id', $stockId)->first();
        $newQuantity = round(($existing ? (float) $existing->quantity_kg : 0.0) + $quantityKg, 2);

        $this->catalog->assertPurchasable($stock, $newQuantity, $buyer->id);

        $cart->items()->updateOrCreate(['stock_id' => $stockId], ['quantity_kg' => $newQuantity]);

        return $this->summary($buyer);
    }

    public function updateItem(User $buyer, int $itemId, float $quantityKg): array
    {
        $quantityKg = round($quantityKg, 2);
        $item = $this->ownedItem($buyer, $itemId);
        $stock = Stock::query()->with(['seller', 'harvest.farmer'])->find($item->stock_id);
        if ($stock === null) {
            throw new \DomainException('This product does not exist');
        }

        $this->catalog->assertPurchasable($stock, $quantityKg, $buyer->id);

        $item->quantity_kg = $quantityKg;
        $item->save();

        return $this->summary($buyer);
    }

    public function removeItem(User $buyer, int $itemId): array
    {
        $this->ownedItem($buyer, $itemId)->delete();

        return $this->summary($buyer);
    }

    public function clear(User $buyer): void
    {
        Cart::query()->where('buyer_id', $buyer->id)->first()?->items()->delete();
    }

    private function ownedItem(User $buyer, int $itemId): CartItem
    {
        // Ownership is part of the query: another buyer's item id is simply "not found".
        $item = CartItem::query()
            ->whereKey($itemId)
            ->whereHas('cart', fn ($q) => $q->where('buyer_id', $buyer->id))
            ->first();

        if ($item === null) {
            throw new \DomainException('Basket item not found');
        }

        return $item;
    }

    /**
     * @return array<string, mixed>
     */
    private function line(CartItem $item, User $buyer): array
    {
        $stock = $item->stock;
        $quantity = (float) $item->quantity_kg;

        if ($stock === null) {
            return [
                'id' => $item->id,
                'stock_id' => $item->stock_id,
                'crop_type' => 'Unavailable product',
                'quantity_kg' => $quantity,
                'available_kg' => 0.0,
                'unit_price' => 0.0,
                'base_price' => null,
                'line_total' => 0.0,
                'currency' => StoreMoney::CURRENCY,
                'seller_name' => null,
                'warehouse_name' => null,
                'photo_url' => null,
                'is_available' => false,
                'problem' => 'This product has been removed',
            ];
        }

        $problem = null;
        try {
            $this->catalog->assertPurchasable($stock, $quantity, $buyer->id);
        } catch (\DomainException $e) {
            $problem = $e->getMessage();
        }

        $unitPrice = $this->catalog->effectivePricePerKg($stock) ?? 0.0;
        $seller = $stock->seller ?? $stock->harvest?->farmer;
        $photoPath = $stock->photo_path ?: $stock->harvest?->photo_path;

        return [
            'id' => $item->id,
            'stock_id' => $stock->id,
            'crop_type' => $stock->crop_type,
            'quantity_kg' => $quantity,
            'available_kg' => (float) $stock->quantity_kg,
            'unit_price' => $unitPrice,
            'base_price' => $stock->price_per_kg !== null ? (float) $stock->price_per_kg : null,
            'line_total' => round($quantity * $unitPrice, 2),
            'currency' => StoreMoney::CURRENCY,
            'seller_name' => $seller?->farm_name ?? $seller?->user?->name,
            'warehouse_name' => $stock->warehouse?->name,
            'photo_url' => $photoPath ? Storage::disk('public')->url($photoPath) : null,
            'is_available' => $problem === null,
            'problem' => $problem,
        ];
    }
}
