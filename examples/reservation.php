<?php

declare(strict_types=1);

use PHPVerify\Ensures;
use PHPVerify\Requires;

#[Requires('$stock >= 0 && $quantity > 0')]
#[Ensures('$result >= 0 && $result <= $stock')]
#[Ensures('($quantity <= $stock && $result === $stock - $quantity) || ($quantity > $stock && $result === $stock)')]
function reserve(int $stock, int $quantity): int
{
    if ($quantity <= $stock) {
        return $stock - $quantity;
    }

    return $stock;
}
