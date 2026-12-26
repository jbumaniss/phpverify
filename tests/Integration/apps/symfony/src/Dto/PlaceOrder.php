<?php

declare(strict_types=1);

namespace App\Dto;

use PHPVerify\Ensures;
use Symfony\Component\Validator\Constraints as Assert;

final class PlaceOrder
{
    #[Ensures('$this->quantity >= 1')]
    public function __construct(#[Assert\GreaterThanOrEqual(1)] public readonly int $quantity = 1) {}
}
