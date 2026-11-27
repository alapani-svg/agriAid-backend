<?php

namespace App\Store\Application\Payments;

use App\Models\StorePayment;

/**
 * Port for mobile-money providers (MTN MoMo, Orange Money, or an aggregator).
 * The real outcome always arrives later via a signed webhook.
 */
interface MobileMoneyGateway
{
    public function providerName(): string;

    /**
     * Push a payment request to the payer's phone.
     *
     * @return string the provider's reference for this payment
     *
     * @throws \RuntimeException when the provider rejects the request
     */
    public function requestPayment(StorePayment $payment): string;
}
