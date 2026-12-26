<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\FrameData;
use PHPVerify\Analysis\Data\FrameEntryData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Data\ReturnPointData;
use PHPVerify\Analysis\Data\ThrowPointData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Heap\FrameResolver;
use PHPVerify\Analysis\Heap\HeapScope;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Analysis\Type\VoidType;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Contract\Data\ContractsData;
use PHPVerify\Contract\Data\SignatureData;
use PHPVerify\Contract\SignatureReader;

/**
 * Checks a method against the contract of an interface method it implements, so that code relying on the interface
 * contract can rely on the implementation: the implementation may not require more, change more or ensure less.
 *
 * The interface method's parameters denote the implementation's parameters at the same positions.
 */
class ContractCompatibility
{
    /**
     * @param SignatureReader $signatures Reader of the interface method's signature.
     * @param ContractReader $contracts Reader of both contracts.
     * @param IntegerSemanticsInterface $integers Program integer semantics.
     * @param HeapScope $heaps Heap services of contract compilation.
     * @param \Closure(list<string>, array<string, ExpressionData>): ExpressionData $clauses Compiles a conjunction of contract expressions.
     * @param FrameResolver $frames Resolves modification targets.
     */
    public function __construct(
        private readonly SignatureReader $signatures,
        private readonly ContractReader $contracts,
        private readonly IntegerSemanticsInterface $integers,
        private readonly HeapScope $heaps,
        private readonly \Closure $clauses,
        private readonly FrameResolver $frames,
    ) {}

    /**
     * Builds the condition under which the implementation is incompatible on entry: the interface precondition holds
     * but the implementation's does not, or the implementation may change something the interface does not allow.
     *
     * @param Stmt\ClassMethod $abstract Interface method.
     * @param SignatureData $implementation Implementation signature, including `this`.
     * @param ContractsData $contracts Implementation contracts.
     * @param HeapData $entry Entry heap.
     * @return string Boolean SMT term that is unsatisfiable exactly when entry compatibility holds.
     * @throws UnsupportedException When the signatures cannot be related.
     */
    public function entryConflict(Stmt\ClassMethod $abstract, SignatureData $implementation, ContractsData $contracts, HeapData $entry): string
    {
        [$scope] = $this->bind($abstract, $implementation);
        $abstractContracts = $this->contracts->read($abstract);
        $required = $this->heaps->within($entry, fn (): ExpressionData => ($this->clauses)($contracts->requires, $implementation->parameters));
        $own = $this->frames->resolve($contracts->modifies, $implementation->parameters, $entry->next);
        $allowed = $this->frames->resolve($abstractContracts->modifies, $scope, $entry->next);
        $accepted = SmtBuilder::and($implementation->refinement($implementation->parameters), $required->safe, $required->term, $this->included($own, $allowed));

        return SmtBuilder::and($this->precondition($abstract, $implementation, $entry), SmtBuilder::not($accepted));
    }

    /**
     * Builds the condition under which a return of the implementation violates the interface postcondition, for calls
     * that satisfied the interface precondition.
     *
     * @param Stmt\ClassMethod $abstract Interface method.
     * @param SignatureData $implementation Implementation signature, including `this`.
     * @param ReturnPointData $return Return of the implementation.
     * @param HeapData $entry Entry heap.
     * @return string Boolean SMT term; a violation where satisfiable.
     * @throws UnsupportedException When the signatures cannot be related.
     */
    public function returnViolation(Stmt\ClassMethod $abstract, SignatureData $implementation, ReturnPointData $return, HeapData $entry): string
    {
        [$scope, $signature] = $this->bind($abstract, $implementation);
        $result = $this->converted($return->value, $signature->returnSort, $abstract);
        $ensures = $this->heaps->within($return->heap, fn (): ExpressionData => ($this->clauses)($this->contracts->read($abstract)->ensures, $signature->withResult($scope, $this->signatures->naming()->resultVariable(), $result)), $return->path);
        $ensured = SmtBuilder::and($signature->returnRefinement($result->term), $ensures->safe, $ensures->term);

        return SmtBuilder::and($return->path, $this->precondition($abstract, $implementation, $entry), SmtBuilder::not($ensured));
    }

    /**
     * Builds the condition under which an exception leaving the implementation violates the interface contract, for
     * calls that satisfied the interface precondition: the interface does not permit it, or its condition may not hold.
     *
     * @param Stmt\ClassMethod $abstract Interface method.
     * @param SignatureData $implementation Implementation signature, including `this`.
     * @param ThrowPointData $throw Exception leaving the implementation.
     * @param ExceptionalContract $permitted Throws declarations of the interface method.
     * @param HeapData $entry Entry heap.
     * @return string Boolean SMT term; a violation where satisfiable.
     * @throws UnsupportedException When the signatures cannot be related.
     */
    public function throwViolation(Stmt\ClassMethod $abstract, SignatureData $implementation, ThrowPointData $throw, ExceptionalContract $permitted, HeapData $entry): string
    {
        $called = SmtBuilder::and($throw->path, $this->precondition($abstract, $implementation, $entry));
        if (!$permitted->permits($throw->exception)) {
            return $called;
        }

        $ensured = $permitted->ensured($throw, $this->bind($abstract, $implementation)[0]);

        return SmtBuilder::and($called, SmtBuilder::not(SmtBuilder::and($ensured->safe, $ensured->term)));
    }

    /**
     * Builds the interface precondition in terms of the implementation's parameters.
     *
     * @param Stmt\ClassMethod $abstract Interface method.
     * @param SignatureData $implementation Implementation signature.
     * @param HeapData $entry Entry heap.
     * @return string Boolean SMT term, false where it is undefined.
     */
    private function precondition(Stmt\ClassMethod $abstract, SignatureData $implementation, HeapData $entry): string
    {
        [$scope, $signature] = $this->bind($abstract, $implementation);
        $requires = $this->heaps->within($entry, fn (): ExpressionData => ($this->clauses)($this->contracts->read($abstract)->requires, $scope));

        return SmtBuilder::and($signature->refinement($scope), $requires->safe, $requires->term);
    }

    /**
     * Builds the condition that everything one frame may change, another allows.
     *
     * @param FrameData $own Implementation frame.
     * @param FrameData $allowed Interface frame.
     * @return string Boolean SMT term.
     */
    private function included(FrameData $own, FrameData $allowed): string
    {
        return SmtBuilder::and(...array_map(
            static fn (FrameEntryData $entry): string => SmtBuilder::or(SmtBuilder::not($entry->present), $allowed->allows($entry->reference, $entry->property)),
            $own->entries,
        ));
    }

    /**
     * Binds the interface method's parameters, by position, to the implementation's values, which must have the
     * interface parameter types.
     *
     * @param Stmt\ClassMethod $abstract Interface method.
     * @param SignatureData $implementation Implementation signature, including `this`.
     * @return array{array<string, ExpressionData>, SignatureData} Interface scope including `this`, and the interface signature.
     * @throws UnsupportedException When the parameter counts differ, an optional parameter is required or a value does not have the interface type.
     */
    private function bind(Stmt\ClassMethod $abstract, SignatureData $implementation): array
    {
        $signature = $this->signatures->readDeclaration($abstract, $this->integers);
        $names = array_values(array_diff(array_keys($implementation->parameters), ['this']));
        $values = array_map(static fn (string $name): ExpressionData => $implementation->parameters[$name], $names);
        if (count($values) !== count($signature->parameters)) {
            throw new UnsupportedException("Unsupported implementation of {$abstract->name->toString()}(): it must declare the interface method's parameters.");
        }

        $scope = [];
        foreach (array_keys($signature->parameters) as $index => $name) {
            if (isset($signature->defaults[$name]) && !isset($implementation->defaults[$names[$index]])) {
                throw new UnsupportedException("Unsupported implementation of {$abstract->name->toString()}(): \${$name} is optional in the interface.");
            }
            $scope[$name] = $this->sameType($values[$index], $signature->parameters[$name]->sort, $abstract);
        }

        return [isset($implementation->parameters['this']) ? [...$scope, 'this' => $implementation->parameters['this']] : $scope, $signature];
    }

    /**
     * Requires an implementation parameter to have exactly the interface parameter's type.
     *
     * @param ExpressionData $value Implementation parameter value.
     * @param TypeInterface $type Interface parameter type.
     * @param Stmt\ClassMethod $abstract Interface method for messages.
     * @return ExpressionData The value, unchanged.
     * @throws UnsupportedException When the types differ.
     */
    private function sameType(ExpressionData $value, TypeInterface $type, Stmt\ClassMethod $abstract): ExpressionData
    {
        return $value->sort->equals($type) ? $value : throw $this->typeMismatch($abstract);
    }

    /**
     * Builds the failure of an implementation whose types do not match the interface method's.
     *
     * @param Stmt\ClassMethod $abstract Interface method.
     * @return UnsupportedException Failure naming the method.
     */
    private function typeMismatch(Stmt\ClassMethod $abstract): UnsupportedException
    {
        return new UnsupportedException("Unsupported implementation of {$abstract->name->toString()}(): its parameter and return types must match the interface method's.");
    }

    /**
     * Converts an implementation return value to the interface's return type, which may be wider.
     *
     * @param ExpressionData $value Implementation value.
     * @param TypeInterface $type Interface type.
     * @param Stmt\ClassMethod $abstract Interface method for messages.
     * @return ExpressionData Value of the interface type.
     * @throws UnsupportedException When the interface type does not accept the value.
     */
    private function converted(ExpressionData $value, TypeInterface $type, Stmt\ClassMethod $abstract): ExpressionData
    {
        if ($type instanceof VoidType && $value->sort instanceof VoidType) {
            return $value;
        }

        try {
            return $value->convertTo($type);
        } catch (UnsupportedException) {
            throw $this->typeMismatch($abstract);
        }
    }
}
