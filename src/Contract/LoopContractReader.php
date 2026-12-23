<?php

declare(strict_types=1);

namespace PHPVerify\Contract;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Contract\Data\LoopContractsData;

/**
 * Reads loop invariants and termination measures from the doc comment directly preceding a loop.
 *
 * Each tag, such as "@invariant 0 <= $i && $i <= $n" or "@variant $n - $i", takes the text up to the next tag,
 * across lines, as one PHP expression; text before the first tag is ignored.
 */
class LoopContractReader
{
    /**
     * Collects the loop's invariants and its measure.
     *
     * @param Stmt $loop Loop statement.
     * @return LoopContractsData Annotations; empty when the loop has no doc comment.
     * @throws UnsupportedException When a tag has no expression or more than one measure is declared.
     */
    public function read(Stmt $loop): LoopContractsData
    {
        $invariants = $variants = [];
        foreach ($this->tags($loop->getDocComment()?->getText() ?? '') as [$tag, $expression]) {
            if ($tag !== $this->invariantTag() && $tag !== $this->variantTag()) {
                continue;
            }

            if ($expression === '') {
                throw new UnsupportedException("Loop annotation {$tag} requires an expression.");
            }

            $tag === $this->invariantTag() ? $invariants[] = $expression : $variants[] = $expression;
        }

        return count($variants) > 1
            ? throw new UnsupportedException('A loop declares at most one ' . $this->variantTag() . '.')
            : new LoopContractsData($invariants, $variants[0] ?? null);
    }

    /**
     * Returns the tag introducing an invariant; override to accept another tag.
     *
     * @return string Tag including the at sign.
     */
    protected function invariantTag(): string
    {
        return '@invariant';
    }

    /**
     * Returns the tag introducing the termination measure; override to accept another tag.
     *
     * @return string Tag including the at sign.
     */
    protected function variantTag(): string
    {
        return '@variant';
    }

    /**
     * Splits a doc comment into tags and their text; a tag starts at an at sign followed by a letter that begins a word.
     *
     * @param string $comment Doc comment including its delimiters.
     * @return list<array{string, string}> Tag and text with whitespace collapsed, in order.
     */
    private function tags(string $comment): array
    {
        $body = preg_replace('~^\s*/\*\*|\*/\s*$~', '', $comment) ?? '';
        $lines = array_map(static fn (string $line): string => preg_replace('/^\s*\*(?!\/)/', '', $line) ?? '', preg_split('/\R/', $body) ?: []);
        $text = trim(preg_replace('/\s+/', ' ', implode(' ', $lines)) ?? '');
        $tags = [];
        foreach (preg_split('/(?<!\S)(?=@[A-Za-z])/', $text) ?: [] as $part) {
            if (preg_match('/^(@[A-Za-z][\w-]*)(?:\s+(.*))?$/s', trim($part), $match) === 1) {
                $tags[] = [$match[1], trim($match[2] ?? '')];
            }
        }

        return $tags;
    }
}
