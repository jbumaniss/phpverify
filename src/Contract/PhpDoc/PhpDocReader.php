<?php

declare(strict_types=1);

namespace PHPVerify\Contract\PhpDoc;

/**
 * Reads the types of `@param`, `@return` and `@var` tags from a doc comment.
 *
 * A type ends at the first whitespace outside angle brackets, so `array<int, string>` is one type.
 */
class PhpDocReader
{
    /**
     * Returns the types of the `@param` tags by parameter name.
     *
     * @param string|null $doc Doc comment text.
     * @return array<string, string> Parameter name without the dollar sign mapped to its type.
     */
    public function parameters(?string $doc): array
    {
        return $this->named($doc, 'param');
    }

    /**
     * Returns the type of the `@return` tag.
     *
     * @param string|null $doc Doc comment text.
     * @return string|null Type, or null without a tag.
     */
    public function returnType(?string $doc): ?string
    {
        return $this->tags($doc, 'return')[0][0] ?? null;
    }

    /**
     * Returns the type of the first `@var` tag, as written above a property.
     *
     * @param string|null $doc Doc comment text.
     * @return string|null Type, or null without a tag.
     */
    public function varType(?string $doc): ?string
    {
        return $this->tags($doc, 'var')[0][0] ?? null;
    }

    /**
     * Returns the types of the `@var` tags by variable name.
     *
     * @param string|null $doc Doc comment text.
     * @return array<string, string> Variable name without the dollar sign mapped to its type.
     */
    public function variables(?string $doc): array
    {
        return $this->named($doc, 'var');
    }

    /**
     * Returns the types of tags naming a variable.
     *
     * @param string|null $doc Doc comment text.
     * @param string $tag Tag name without the at sign.
     * @return array<string, string> Name mapped to type; the first tag for a name wins.
     */
    private function named(?string $doc, string $tag): array
    {
        $types = [];
        foreach ($this->tags($doc, $tag) as [$type, $rest]) {
            if (preg_match('/^\$(\w+)/', $rest, $name) === 1) {
                $types[$name[1]] ??= $type;
            }
        }

        return $types;
    }

    /**
     * Splits each occurrence of a tag into its type and the text after it.
     *
     * @param string|null $doc Doc comment text.
     * @param string $tag Tag name without the at sign.
     * @return list<array{string, string}> Type and remaining text per tag.
     */
    private function tags(?string $doc, string $tag): array
    {
        preg_match_all('/@' . preg_quote($tag, '/') . '\s+([^\r\n*]*)/', $doc ?? '', $matches);

        return array_map(self::split(...), $matches[1]);
    }

    /**
     * Splits tag text at the first whitespace outside angle brackets.
     *
     * @param string $text Text after the tag name.
     * @return array{string, string} Type and the trimmed remaining text.
     */
    private static function split(string $text): array
    {
        $depth = 0;
        $length = strlen($text);
        for ($index = 0; $index < $length; ++$index) {
            $depth += match ($text[$index]) { '<' => 1, '>' => -1, default => 0 };
            if ($depth === 0 && ctype_space($text[$index])) {
                return [substr($text, 0, $index), trim(substr($text, $index))];
            }
        }

        return [$text, ''];
    }
}
