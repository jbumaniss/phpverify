<?php

declare(strict_types=1);

use PHPVerify\Ensures;
use PHPVerify\Invariant;
use PHPVerify\Modifies;
use PHPVerify\Requires;

#[Invariant('$this->balance >= 0')]
final class Account
{
    #[Requires('$balance >= 0')]
    #[Ensures('$this->balance === $balance')]
    public function __construct(private int $balance) {}

    #[Requires('$amount > 0 && $amount <= 1000000 && $this->balance <= 1000000')]
    #[Modifies('$this->balance')]
    #[Ensures('$this->balance === \PHPVerify\old($this->balance) + $amount && $result === $this->balance')]
    public function deposit(int $amount): int
    {
        $this->balance = $this->balance + $amount;

        return $this->balance;
    }
}

#[Requires('$amount > 0 && $amount <= 1000000')]
#[Ensures('$result === $amount')]
function open(int $amount): int
{
    $account = new Account(0);

    return $account->deposit($amount);
}
