<?php

declare(strict_types=1);

namespace PHPVerify\Contract\PhpDoc;

use PHPVerify\Analysis\Type\VariableTypesInterface;

/**
 * Reads `@var` types from doc comments with the restricted PHPDoc language.
 *
 * Only the types are used; refinements such as `list` are neither assumed nor checked for local variables.
 */
class PhpDocVariableTypes implements VariableTypesInterface
{
    /**
     * @param PhpDocReader $reader Reader of `@var` tags.
     * @param PhpDocTypeParser $parser Parser of the tag types.
     */
    public function __construct(
        private readonly PhpDocReader $reader = new PhpDocReader(),
        private readonly PhpDocTypeParser $parser = new PhpDocTypeParser(),
    ) {}

    /** @inheritDoc */
    public function variableTypes(?string $doc): array
    {
        return array_map(fn (string $type) => $this->parser->parse($type)->type, $this->reader->variables($doc));
    }
}
