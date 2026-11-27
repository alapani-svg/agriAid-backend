<?php

namespace App\Store\Domain\Exceptions;

/** The caller can see the order but may not perform this action on it. */
final class StoreOrderActionForbidden extends \RuntimeException
{
}
