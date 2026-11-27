<?php

namespace App\Store\Domain\ValueObjects;

/** Money conventions for the store (Central African CFA franc). */
final class StoreMoney
{
    /** ISO 4217 code used for checkouts and payments. */
    public const CURRENCY = 'XAF';

    /** Currency labels a stock listing may carry; all mean XAF. */
    public const ACCEPTED_LISTING_CURRENCIES = ['FCFA', 'XAF'];

    /** Label shown to people in messages. */
    public const DISPLAY_LABEL = 'FCFA';

    private function __construct() {}
}
