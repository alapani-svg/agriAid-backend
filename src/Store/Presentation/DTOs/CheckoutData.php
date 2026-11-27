<?php

namespace App\Store\Presentation\DTOs;

final readonly class CheckoutData
{
    public function __construct(
        public string $idempotencyKey,
        public string $paymentMethod,
        public string $payerPhone,
        public string $deliveryMethod,
        public ?string $deliveryAddress = null,
        public ?string $deliveryCity = null,
        public ?string $deliveryPhone = null,
        public ?string $deliveryNotes = null,
    ) {}

    /**
     * @param  array<string, mixed>  $validated  output of the controller's validate() call
     */
    public static function fromValidated(array $validated): self
    {
        return new self(
            idempotencyKey: (string) $validated['idempotency_key'],
            paymentMethod: (string) $validated['payment_method'],
            payerPhone: (string) $validated['payer_phone'],
            deliveryMethod: (string) $validated['delivery_method'],
            deliveryAddress: $validated['delivery_address'] ?? null,
            deliveryCity: $validated['delivery_city'] ?? null,
            deliveryPhone: $validated['delivery_phone'] ?? null,
            deliveryNotes: $validated['delivery_notes'] ?? null,
        );
    }
}
