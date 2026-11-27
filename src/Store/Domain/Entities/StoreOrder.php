<?php

namespace App\Store\Domain\Entities;

use App\Shared\Domain\AggregateRoot;
use App\Store\Domain\Events\StoreOrderCreated;
use App\Store\Domain\ValueObjects\StoreOrderStatus;

final class StoreOrder extends AggregateRoot
{
    private function __construct(
        private readonly string $id,
        private ?string $checkoutId,
        private string $stockId,
        private string $buyerId,
        private ?string $sellerUserId,
        private float $quantityKg,
        private ?float $pricePerKg,
        private ?float $totalAmount,
        private StoreOrderStatus $status,
        private ?string $notes,
        private ?string $deliveryMethod,
        private ?string $deliveryAddress,
        private ?string $deliveryPhone,
        private ?string $deliveryCity,
        private ?string $deliveryNotes,
        private readonly \DateTimeImmutable $createdAt,
        private ?\DateTimeImmutable $updatedAt = null,
    ) {}

    /** A brand-new order awaiting payment. Records StoreOrderCreated. */
    public static function create(
        string $id,
        string $stockId,
        string $buyerId,
        float $quantityKg,
        ?float $pricePerKg = null,
        ?float $totalAmount = null,
        ?string $notes = null,
        ?string $deliveryMethod = null,
        ?string $deliveryAddress = null,
        ?string $deliveryPhone = null,
        ?string $deliveryCity = null,
        ?string $deliveryNotes = null,
        ?string $checkoutId = null,
        ?string $sellerUserId = null,
    ): self {
        $order = new self(
            id: $id,
            checkoutId: $checkoutId,
            stockId: $stockId,
            buyerId: $buyerId,
            sellerUserId: $sellerUserId,
            quantityKg: $quantityKg,
            pricePerKg: $pricePerKg,
            totalAmount: $totalAmount,
            status: StoreOrderStatus::PENDING_PAYMENT,
            notes: $notes,
            deliveryMethod: $deliveryMethod,
            deliveryAddress: $deliveryAddress,
            deliveryPhone: $deliveryPhone,
            deliveryCity: $deliveryCity,
            deliveryNotes: $deliveryNotes,
            createdAt: new \DateTimeImmutable(),
        );

        $order->recordEvent(new StoreOrderCreated($order));

        return $order;
    }

    /** Rebuild a persisted order exactly as stored — no events, no timestamp changes. */
    public static function reconstitute(
        string $id,
        ?string $checkoutId,
        string $stockId,
        string $buyerId,
        ?string $sellerUserId,
        float $quantityKg,
        ?float $pricePerKg,
        ?float $totalAmount,
        StoreOrderStatus $status,
        ?string $notes,
        ?string $deliveryMethod,
        ?string $deliveryAddress,
        ?string $deliveryPhone,
        ?string $deliveryCity,
        ?string $deliveryNotes,
        \DateTimeImmutable $createdAt,
        ?\DateTimeImmutable $updatedAt,
    ): self {
        return new self(
            id: $id,
            checkoutId: $checkoutId,
            stockId: $stockId,
            buyerId: $buyerId,
            sellerUserId: $sellerUserId,
            quantityKg: $quantityKg,
            pricePerKg: $pricePerKg,
            totalAmount: $totalAmount,
            status: $status,
            notes: $notes,
            deliveryMethod: $deliveryMethod,
            deliveryAddress: $deliveryAddress,
            deliveryPhone: $deliveryPhone,
            deliveryCity: $deliveryCity,
            deliveryNotes: $deliveryNotes,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
        );
    }

    /**
     * Move to a new status, enforcing the lifecycle.
     *
     * @throws \DomainException when the transition is not allowed
     */
    public function transitionTo(StoreOrderStatus $target): void
    {
        if (!$this->status->canTransitionTo($target)) {
            throw new \DomainException(sprintf(
                'Cannot move an order from "%s" to "%s"',
                $this->status->value,
                $target->value,
            ));
        }

        $this->status = $target;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function markPaid(): void
    {
        $this->transitionTo(StoreOrderStatus::PAID);
    }

    public function ship(): void
    {
        $this->transitionTo(StoreOrderStatus::SHIPPED);
    }

    public function deliver(): void
    {
        $this->transitionTo(StoreOrderStatus::DELIVERED);
    }

    public function complete(): void
    {
        $this->transitionTo(StoreOrderStatus::COMPLETED);
    }

    public function cancel(): void
    {
        $this->transitionTo(StoreOrderStatus::CANCELLED);
    }

    public function isSeller(string|int $userId): bool
    {
        return $this->sellerUserId !== null && (string) $this->sellerUserId === (string) $userId;
    }

    public function isBuyer(string|int $userId): bool
    {
        return (string) $this->buyerId === (string) $userId;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getCheckoutId(): ?string
    {
        return $this->checkoutId;
    }

    public function getStockId(): string
    {
        return $this->stockId;
    }

    public function getBuyerId(): string
    {
        return $this->buyerId;
    }

    public function getSellerUserId(): ?string
    {
        return $this->sellerUserId;
    }

    public function getQuantityKg(): float
    {
        return $this->quantityKg;
    }

    public function getPricePerKg(): ?float
    {
        return $this->pricePerKg;
    }

    public function getTotalAmount(): ?float
    {
        return $this->totalAmount;
    }

    public function getStatus(): StoreOrderStatus
    {
        return $this->status;
    }

    public function getNotes(): ?string
    {
        return $this->notes;
    }

    public function getDeliveryMethod(): ?string
    {
        return $this->deliveryMethod;
    }

    public function getDeliveryAddress(): ?string
    {
        return $this->deliveryAddress;
    }

    public function getDeliveryPhone(): ?string
    {
        return $this->deliveryPhone;
    }

    public function getDeliveryCity(): ?string
    {
        return $this->deliveryCity;
    }

    public function getDeliveryNotes(): ?string
    {
        return $this->deliveryNotes;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
