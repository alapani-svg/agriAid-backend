<?php

use App\Models\StoreCheckout;
use App\Models\StorePayment;
use App\Store\Application\Payments\PaymentSettlementService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('store:expire-payments', function (PaymentSettlementService $settlement) {
    $expired = 0;

    StorePayment::query()
        ->where('status', StorePayment::STATUS_PENDING)
        ->whereIn('checkout_id', StoreCheckout::query()
            ->where('status', StoreCheckout::STATUS_AWAITING_PAYMENT)
            ->where('expires_at', '<', now())
            ->select('id'))
        ->orderBy('created_at')
        ->each(function (StorePayment $payment) use ($settlement, &$expired) {
            if ($settlement->expireIfOverdue($payment)->status === StorePayment::STATUS_EXPIRED) {
                $expired++;
            }
        });

    $this->info("Expired {$expired} unpaid checkout(s) and returned their goods to stock.");
})->purpose('Cancel checkouts whose mobile-money payment was not approved in time');

// Requires the scheduler (`php artisan schedule:work` locally). Polling a payment also expires it lazily.
Schedule::command('store:expire-payments')->everyMinute()->withoutOverlapping();
