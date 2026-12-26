<?php

declare(strict_types=1);

namespace Shop;

use PHPVerify\Ensures;
use PHPVerify\Requires;
use Shop\Order\InvalidTransition;
use Shop\Order\Order;
use Shop\Order\OrderLine;
use Shop\Pricing\OrderPricing;

final class Checkout
{
    #[Requires('$quantity >= 1 && $quantity <= 1000 && $unitPrice >= 1 && $unitPrice <= 1000000')]
    #[Ensures('$result === 2')]
    public static function buy(int $quantity, int $unitPrice): int
    {
        $order = new Order();
        $order->pay(OrderPricing::total(new OrderLine($quantity, $unitPrice), 0));
        $order->ship();

        return $order->status();
    }

    #[Requires('$amount > 0')]
    #[Ensures('$result === false')]
    public static function payTwice(int $amount): bool
    {
        $order = new Order();
        $order->pay($amount);
        try {
            $order->pay($amount);
        } catch (InvalidTransition) {
            return false;
        }

        return true;
    }
}
