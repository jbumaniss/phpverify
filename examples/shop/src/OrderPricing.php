<?php

declare(strict_types=1);

namespace Shop\Pricing;

use PHPVerify\Ensures;
use PHPVerify\Requires;
use Shop\Order\OrderLine as Line;

final class OrderPricing
{
    #[Requires('$percent >= 0 && $percent <= 100')]
    #[Ensures('$result >= 0 && $result <= $line->quantity * $line->unitPrice')]
    #[Ensures('$percent !== 0 || $result === $line->quantity * $line->unitPrice')]
    public static function total(Line $line, int $percent): int
    {
        return Discount::apply($line->quantity * $line->unitPrice, $percent);
    }
}
