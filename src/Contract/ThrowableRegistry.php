<?php

declare(strict_types=1);

namespace PHPVerify\Contract;

use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\ThrowableClassesInterface;

/**
 * Exception classes of one analysed source: PHP's own classes with the standard constructor, and declared classes
 * that only name a subclass of one of them.
 *
 * A declared class needs an empty body, so creating it runs no user code and no unseen subclass changes what the
 * analysis relies on: only the class of an exception is modelled.
 */
class ThrowableRegistry implements ThrowableClassesInterface
{
    private const string ROOT = 'throwable';

    /**
     * @param array<string, Stmt\Class_|null> $declarations Declared classes by lower-case name; null for a name declared twice.
     */
    public function __construct(private readonly array $declarations) {}

    /**
     * Maps PHP's exception classes to their parents; override to support more.
     *
     * Classes PHP 8.3 always provides whose constructor is `(string $message = '', int $code = 0, ?Throwable $previous = null)`.
     *
     * @return array<string, string> Lower-case class name mapped to that of its parent.
     */
    protected function parents(): array
    {
        return [
            'exception' => self::ROOT,
            'jsonexception' => 'exception',
            'logicexception' => 'exception',
            'badfunctioncallexception' => 'logicexception',
            'badmethodcallexception' => 'badfunctioncallexception',
            'domainexception' => 'logicexception',
            'invalidargumentexception' => 'logicexception',
            'lengthexception' => 'logicexception',
            'outofrangeexception' => 'logicexception',
            'runtimeexception' => 'exception',
            'outofboundsexception' => 'runtimeexception',
            'overflowexception' => 'runtimeexception',
            'rangeexception' => 'runtimeexception',
            'underflowexception' => 'runtimeexception',
            'unexpectedvalueexception' => 'runtimeexception',
            'error' => self::ROOT,
            'arithmeticerror' => 'error',
            'divisionbyzeroerror' => 'arithmeticerror',
            'assertionerror' => 'error',
            'typeerror' => 'error',
            'argumentcounterror' => 'typeerror',
            'unhandledmatcherror' => 'error',
            'valueerror' => 'error',
        ];
    }

    /**
     * Tells whether a name denotes an exception class, supported or not.
     *
     * @param Name $name Resolved class name.
     * @return bool True for PHP's supported exceptions and declared classes inheriting from one.
     */
    public function describes(Name $name): bool
    {
        return in_array(self::ROOT, $this->ancestors($name->toLowerString()), true);
    }

    /**
     * Returns the key of a class or interface that `catch` and Throws may name.
     *
     * @param Name $name Resolved class name.
     * @return string Lower-case fully qualified name.
     * @throws UnsupportedException When the class is not a supported exception, so what it matches is not established.
     */
    public function matchable(Name $name): string
    {
        $ancestors = $this->ancestors($name->toLowerString());
        $reason = match (true) {
            $name->isSpecialClassName() => 'relative class names are not supported',
            !in_array(self::ROOT, $ancestors, true) => 'only common PHP exceptions and exception classes declared once in the analysed source are supported',
            default => array_reduce($ancestors, fn (?string $found, string $class): ?string => $found ?? $this->unsupportedDeclaration($class), null),
        };

        return $reason === null ? $ancestors[0] : throw new UnsupportedException("Unsupported exception class {$name->toString()}: {$reason}.");
    }

    /**
     * Returns the key of a class that `new` may create.
     *
     * @param Name $name Resolved class name.
     * @return string Lower-case fully qualified name.
     * @throws UnsupportedException For unsupported or abstract classes and for `Throwable`.
     */
    public function creatable(Name $name): string
    {
        $key = $this->matchable($name);

        return $key === self::ROOT || ($this->declarations[$key] ?? null)?->isAbstract() === true
            ? throw new UnsupportedException("Unsupported creation of {$name->toString()}: it is abstract.")
            : $key;
    }

    /** @inheritDoc */
    public function isSubclass(string $class, string $ancestor): bool
    {
        return in_array($ancestor, $this->ancestors($class), true);
    }

    /** @inheritDoc */
    public function isFinal(string $class): bool
    {
        return ($this->declarations[$class] ?? null)?->isFinal() === true;
    }

    /**
     * Explains why a declared exception class is not supported; override to admit further features.
     *
     * @param string $class Lower-case fully qualified name of a class inheriting from `Throwable`.
     * @return string|null Reason, or null for supported and PHP's own classes.
     */
    protected function unsupportedDeclaration(string $class): ?string
    {
        $declaration = $this->declarations[$class] ?? null;

        return match (true) {
            $declaration === null => null,
            $declaration->implements !== [] => 'exceptions implementing interfaces are not supported',
            $declaration->isReadonly() => 'PHP rejects readonly exception classes',
            array_filter($declaration->stmts, static fn (Stmt $member): bool => !$member instanceof Stmt\Nop) !== [] => 'exceptions declaring members are not supported',
            default => null,
        };
    }

    /**
     * Lists a class and its ancestors, nearest first, as far as they are certainly known.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return list<string> Class names, ending in `throwable` exactly for exception classes.
     */
    private function ancestors(string $class): array
    {
        $chain = [];
        for ($next = $class; $next !== null && !in_array($next, $chain, true); $next = $this->parentOf($next)) {
            $chain[] = $next;
        }

        return $chain;
    }

    /**
     * Returns the parent of a class; a declaration reusing the name of one of PHP's classes is ambiguous.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return string|null Name of the parent, or null when there is none or it is not certain.
     */
    private function parentOf(string $class): ?string
    {
        $builtin = $this->parents()[$class] ?? null;

        return match (true) {
            !array_key_exists($class, $this->declarations) => $builtin,
            $builtin !== null => null,
            default => $this->declarations[$class]?->extends?->toLowerString(),
        };
    }
}
