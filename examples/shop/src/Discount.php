<?php

declare(strict_types=1);

namespace Shop\Pricing;

use PHPVerify\Ensures;
use PHPVerify\Requires;

final class Discount
{
    #[Requires('$amount >= 0 && $amount <= 1000000000 && $percent >= 0 && $percent <= 100')]
    #[Ensures('$result >= 0 && $result <= $amount')]
    #[Ensures('$percent !== 0 || $result === $amount')]
    public static function apply(int $amount, int $percent): int
    {
        return $amount - \intdiv($amount * $percent, 100);
    }
}
