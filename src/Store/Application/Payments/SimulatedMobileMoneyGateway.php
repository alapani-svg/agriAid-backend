<?php

namespace App\Store\Application\Payments;

use App\Models\StorePayment;
use Illuminate\Support\Str;

/**
 * Demo gateway: no money moves. The payer "approves on their phone" by calling
 * POST /api/store/payments/{id}/simulate, or a signed webhook can be sent to
 * POST /api/store/payments/webhook/simulated.
 */
class SimulatedMobileMoneyGateway implements MobileMoneyGateway
{
    public function providerName(): string
    {
        return 'simulated';
    }

    public function requestPayment(StorePayment $payment): string
    {
        return 'SIM-' . Str::upper(Str::random(20));
    }
}
