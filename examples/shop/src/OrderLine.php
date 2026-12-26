<?php

declare(strict_types=1);

namespace Shop\Order;

use PHPVerify\Ensures;
use PHPVerify\Invariant;
use PHPVerify\Requires;

#[Invariant('$this->quantity >= 1 && $this->quantity <= 1000 && $this->unitPrice >= 0 && $this->unitPrice <= 1000000')]
final readonly class OrderLine
{
    #[Requires('$quantity >= 1 && $quantity <= 1000 && $unitPrice >= 0 && $unitPrice <= 1000000')]
    #[Ensures('$this->quantity === $quantity && $this->unitPrice === $unitPrice')]
    public function __construct(public int $quantity, public int $unitPrice) {}
}
