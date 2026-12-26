<?php

declare(strict_types=1);

namespace PHPVerify\Generation\PhpUnit;

/**
 * Marks files as generated, and recognises files that were not or that were edited since.
 *
 * The checksum detects accidental edits; it is no protection against deliberate forgery.
 */
final readonly class GeneratedFileMarker
{
    private const string LINE = '/^ \* @phpverify-generated sha256:([0-9a-f]{64}) from (.+)$/m';

    /**
     * Writes a PHP file with the marker as its header.
     *
     * @param string $code PHP code following the opening tag.
     * @param string $source Path of the source file the tests were generated from, relative to the project.
     * @param string $notice Header text, one line per line.
     * @return string File content.
     */
    public function mark(string $code, string $source, string $notice): string
    {
        $lines = array_map(static fn (string $line): string => rtrim(" * {$line}"), explode("\n", $notice));
        $unsigned = "<?php\n\n/*\n" . implode("\n", $lines) . "\n *\n * @phpverify-generated sha256:" . str_repeat('0', 64) . " from {$source}\n */\n\n{$code}";

        return $this->withChecksum($unsigned, $this->checksum($unsigned));
    }

    /**
     * Returns the source file a file was generated from.
     *
     * @param string $content File content.
     * @return string|null Path relative to the project, or null when the file is not generated.
     */
    public function source(string $content): ?string
    {
        return preg_match(self::LINE, self::normalized($content), $match) === 1 ? $match[2] : null;
    }

    /**
     * Tells whether a file is exactly as it was generated.
     *
     * @param string $content File content.
     * @return bool False for files that are not generated or were edited.
     */
    public function isIntact(string $content): bool
    {
        return preg_match(self::LINE, self::normalized($content), $match) === 1 && $match[1] === $this->checksum($content);
    }

    /**
     * Compares two files apart from their line endings, which version control may convert.
     *
     * @param string $left File content.
     * @param string $right File content.
     * @return bool True when they are the same.
     */
    public function isSame(string $left, string $right): bool
    {
        return self::normalized($left) === self::normalized($right);
    }

    /**
     * Computes the checksum of a file regardless of the one written in it.
     *
     * @param string $content File content.
     * @return string Hexadecimal checksum.
     */
    private function checksum(string $content): string
    {
        return hash('sha256', $this->withChecksum(self::normalized($content), str_repeat('0', 64)));
    }

    /**
     * Replaces the checksum of a marked file.
     *
     * @param string $content File content.
     * @param string $checksum Hexadecimal checksum.
     * @return string File content.
     */
    private function withChecksum(string $content, string $checksum): string
    {
        return (string) preg_replace_callback(self::LINE, static fn (array $match): string => " * @phpverify-generated sha256:{$checksum} from {$match[2]}", $content, 1);
    }

    /**
     * Converts line endings.
     *
     * @param string $content File content.
     * @return string Content with `\n` line endings.
     */
    private static function normalized(string $content): string
    {
        return str_replace("\r\n", "\n", $content);
    }
}
