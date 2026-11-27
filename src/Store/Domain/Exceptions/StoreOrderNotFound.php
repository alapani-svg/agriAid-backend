<?php

namespace App\Store\Domain\Exceptions;

/** The order does not exist, or the caller is not allowed to know it exists. */
final class StoreOrderNotFound extends \RuntimeException
{
}
