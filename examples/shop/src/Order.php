<?php

declare(strict_types=1);

namespace Shop\Order;

use PHPVerify\Ensures;
use PHPVerify\Invariant;
use PHPVerify\Modifies;
use PHPVerify\Requires;
use PHPVerify\Throws;

/**
 * An order whose status is 0 (new), 1 (paid) or 2 (shipped).
 */
#[Invariant('$this->status >= 0 && $this->status <= 2 && $this->paid >= 0 && ($this->status === 0) === ($this->paid === 0)')]
final class Order
{
    private int $status;
    private int $paid;

    #[Ensures('$this->status === 0')]
    public function __construct()
    {
        $this->status = 0;
        $this->paid = 0;
    }

    #[Requires('$amount > 0')]
    #[Modifies('$this')]
    #[Ensures('\PHPVerify\old($this->status) === 0 && $this->status === 1 && $this->paid === $amount')]
    #[Throws(InvalidTransition::class, ensures: '$this->status !== 0 && $this->status === \PHPVerify\old($this->status)')]
    public function pay(int $amount): void
    {
        if ($this->status !== 0) {
            throw new InvalidTransition('Already paid.');
        }

        $this->status = 1;
        $this->paid = $amount;
    }

    #[Modifies('$this->status')]
    #[Ensures('\PHPVerify\old($this->status) === 1 && $this->status === 2')]
    #[Throws(InvalidTransition::class, ensures: '$this->status !== 1 && $this->status === \PHPVerify\old($this->status)')]
    public function ship(): void
    {
        if ($this->status !== 1) {
            throw new InvalidTransition('Only a paid order can be shipped.');
        }

        $this->status = 2;
    }

    #[Ensures('$result === $this->status')]
    public function status(): int
    {
        return $this->status;
    }
}
