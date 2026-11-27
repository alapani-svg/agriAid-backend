<?php

namespace App\Store\Presentation\Controllers;

use App\Store\Application\Services\CartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Buyer basket: GET/POST /api/store/cart, PATCH/DELETE /api/store/cart/items/{id}. */
class StoreCartController
{
    public function __construct(private readonly CartService $cart) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->cart->summary($request->user())]);
    }

    public function addItem(Request $request): JsonResponse
    {
        $data = $request->validate([
            'stock_id' => ['required', 'string', 'max:64'],
            'quantity_kg' => ['required', 'numeric', 'gt:0', 'max:1000000'],
        ]);

        return $this->guard(fn () => $this->cart->addItem(
            $request->user(),
            $data['stock_id'],
            (float) $data['quantity_kg'],
        ), 201);
    }

    public function updateItem(Request $request, int $itemId): JsonResponse
    {
        $data = $request->validate([
            'quantity_kg' => ['required', 'numeric', 'gt:0', 'max:1000000'],
        ]);

        return $this->guard(fn () => $this->cart->updateItem($request->user(), $itemId, (float) $data['quantity_kg']));
    }

    public function removeItem(Request $request, int $itemId): JsonResponse
    {
        return $this->guard(fn () => $this->cart->removeItem($request->user(), $itemId));
    }

    public function clear(Request $request): JsonResponse
    {
        $this->cart->clear($request->user());

        return response()->json(['data' => $this->cart->summary($request->user())]);
    }

    /**
     * @param  callable(): array<string, mixed>  $action
     */
    private function guard(callable $action, int $status = 200): JsonResponse
    {
        try {
            return response()->json(['data' => $action()], $status);
        } catch (\DomainException $e) {
            $code = $e->getMessage() === 'Basket item not found' ? 404 : 422;

            return response()->json(['error' => $e->getMessage()], $code);
        }
    }
}
