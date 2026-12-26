<?php

declare(strict_types=1);

return [
    Symfony\Bundle\FrameworkBundle\FrameworkBundle::class => ['all' => true],
    PHPVerify\Bridge\Symfony\PHPVerifyBundle::class => ['dev' => true, 'test' => true],
];
