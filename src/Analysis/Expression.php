<?php

declare(strict_types=1);

namespace PHPVerify\Analysis;

final readonly class Expression
{
    public function __construct(
        public string $sort,
        public string $term,
        public string $safe = 'true',
    ) {}

    public function requireSort(string $sort): self
    {
        if ($this->sort !== $sort) {
            throw new Unsupported("Expected $sort, got {$this->sort}.");
        }

        return $this;
    }
}
