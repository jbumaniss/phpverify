<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Enum;

use PhpParser\Node\Param;
use PhpParser\Node\Stmt;

/**
 * Visibility of a property or method, and the one place deciding which code it admits.
 */
enum VisibilityEnum
{
    case Public;
    case Protected;
    case Private;

    /**
     * Returns the visibility a declaration has for calls and reads.
     *
     * @param Stmt\Property|Param|Stmt\ClassMethod $declaration Property, promoted parameter or method.
     * @return self Visibility; public when none is written.
     */
    public static function of(Stmt\Property|Param|Stmt\ClassMethod $declaration): self
    {
        return match (true) {
            $declaration->isPrivate() => self::Private,
            $declaration->isProtected() => self::Protected,
            default => self::Public,
        };
    }

    /**
     * Returns the visibility a property has for writes: the declared set visibility or, without one, the read
     * visibility, which `readonly` narrows to at most protected.
     *
     * PHP before 8.4 has no set visibility but restricts the initialization of readonly properties alike.
     *
     * @param Stmt\Property|Param $declaration Property or promoted parameter.
     * @param bool $readonly Whether the property or its class is readonly.
     * @return self Set visibility.
     */
    public static function ofWrites(Stmt\Property|Param $declaration, bool $readonly): self
    {
        $read = self::of($declaration);

        return match (true) {
            $declaration->isPrivateSet() => self::Private,
            $declaration->isProtectedSet() => self::Protected,
            $declaration->isPublicSet() => self::Public,
            default => $readonly && $read === self::Public ? self::Protected : $read,
        };
    }

    /**
     * Tells whether code may use a member of this visibility.
     *
     * Protected admits only the declaring class, since supported classes are final and inherit nothing.
     *
     * @param string $owner Lower-case fully qualified name of the class declaring the member.
     * @param string|null $scope Class whose code uses it; null outside classes.
     * @return bool True when PHP allows the use.
     */
    public function admits(string $owner, ?string $scope): bool
    {
        return $this === self::Public || $scope === $owner;
    }

    /**
     * Tells whether this visibility admits more code than another.
     *
     * @param self $other Compared visibility.
     * @return bool True when strictly wider.
     */
    public function isWiderThan(self $other): bool
    {
        return array_search($this, self::cases(), true) < array_search($other, self::cases(), true);
    }

    /**
     * Returns the PHP keyword used in messages.
     *
     * @return string Keyword.
     */
    public function keyword(): string
    {
        return strtolower($this->name);
    }
}
