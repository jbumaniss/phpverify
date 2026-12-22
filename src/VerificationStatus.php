<?php

declare(strict_types=1);

namespace PHPVerify;

enum VerificationStatus: string
{
    case Verified = 'verified';
    case Disproved = 'disproved';
    case Unknown = 'unknown';
}
