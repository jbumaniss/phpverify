<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Call\CallResolverInterface;
use PHPVerify\Analysis\Data\CallInstanceData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Contract\Data\SignatureData;
use PHPVerify\Contract\SignatureReader;
use PHPVerify\VerificationStatus;

/**
 * Abstracts each call of one function body by the contract of a callee verified in the same source.
 *
 * The callee's preconditions, instantiated with the arguments, must be established by the caller. The
 * result is a fresh solver constant within the callee's return type, assumed to satisfy its postconditions.
 * A callee that is not verified, or whose verification is still in progress (recursion), is unsupported.
 */
final class ContractCallResolver implements CallResolverInterface
{
    /** @var array<string, string> */
    private array $symbols = [];

    /**
     * @param VerificationScope $scope Declarations and results of the source.
     * @param Stmt\Function_|Stmt\ClassMethod $caller Function whose body is analysed.
     * @param SignatureReader $signatures Reader of callee signatures and owner of symbol names.
     * @param ContractReader $contracts Reader of callee contracts.
     * @param IntegerSemanticsInterface $integers Program integer semantics defining the result domain.
     * @param \Closure(list<string>, array<string, ExpressionData>): ExpressionData $clauses Compiles the conjunction of contract expressions in a scope.
     */
    public function __construct(
        private readonly VerificationScope $scope,
        private readonly Stmt\Function_|Stmt\ClassMethod $caller,
        private readonly SignatureReader $signatures,
        private readonly ContractReader $contracts,
        private readonly IntegerSemanticsInterface $integers,
        private readonly \Closure $clauses,
    ) {}

    /** @inheritDoc */
    public function instantiate(Expr $call, array $arguments): CallInstanceData
    {
        $callee = $this->callee($call);
        $signature = $this->signatures->read($callee, $this->integers);
        $contracts = $this->contracts->read($callee);
        $name = $this->scope->result($callee)?->name ?? $callee->name->toString();
        $this->assertNoObjects($signature, $name);
        if (count($arguments) !== count($signature->parameters)) {
            $expected = count($signature->parameters);
            throw new UnsupportedException("Call to {$name}() must pass exactly {$expected} " . ($expected === 1 ? 'argument.' : 'arguments.'));
        }

        $scope = [];
        foreach (array_keys($signature->parameters) as $index => $parameter) {
            $scope[$parameter] = $this->argument($arguments[$index], $signature->parameters[$parameter]->sort, $name, $parameter);
        }

        $symbol = $this->signatures->naming()->callResultSymbol(count($this->symbols) + 1);
        $this->symbols[$symbol] = $signature->returnSort->smtSort();
        $result = new ExpressionData($signature->returnSort, $symbol);
        $requires = ($this->clauses)($contracts->requires, $scope);
        $ensures = ($this->clauses)($contracts->ensures, [...$scope, $this->signatures->naming()->resultVariable() => $result]);

        return new CallInstanceData(
            SmtBuilder::and($signature->refinement($scope), $requires->safe, $requires->term),
            $result,
            SmtBuilder::and($signature->returnSort->domain($symbol, $this->integers), $signature->returnRefinement($symbol), $ensures->safe, $ensures->term),
        );
    }

    /**
     * Converts an argument to its parameter's declared type, as PHP passes it.
     *
     * @param ExpressionData $argument Argument value.
     * @param TypeInterface $type Declared parameter type.
     * @param string $callee Callee name for messages.
     * @param string $parameter Parameter name for messages.
     * @return ExpressionData Argument of the parameter type.
     * @throws UnsupportedException When the parameter type does not accept the argument.
     */
    private function argument(ExpressionData $argument, TypeInterface $type, string $callee, string $parameter): ExpressionData
    {
        try {
            return $argument->convertTo($type);
        } catch (UnsupportedException) {
            throw new UnsupportedException("Call to {$callee}() passes a value of another type to \${$parameter}.");
        }
    }

    /**
     * Rejects callees that receive or return object references, whose effects on object state calls do not model yet.
     *
     * @param SignatureData $signature Callee signature.
     * @param string $name Callee name for the message.
     * @throws UnsupportedException When a parameter or the result is an object reference.
     */
    protected function assertNoObjects(SignatureData $signature, string $name): void
    {
        $types = [$signature->returnSort, ...array_map(static fn (ExpressionData $parameter): TypeInterface => $parameter->sort, array_values($signature->parameters))];
        foreach ($types as $type) {
            if (ObjectType::of($type) !== null) {
                throw new UnsupportedException("Unsupported call to {$name}(): calls passing or returning objects are not supported.");
            }
        }
    }

    /**
     * Returns the solver constants introduced for call results so far.
     *
     * @return array<string, string> Constant name mapped to its SMT sort.
     */
    public function symbols(): array
    {
        return $this->symbols;
    }

    /**
     * Returns the verified declaration a call invokes.
     *
     * @param Expr $call Function or static method call.
     * @return Stmt\Function_|Stmt\ClassMethod Callee whose contract has been verified.
     * @throws UnsupportedException When the callee is unknown, has no contract, is not verified or is still being verified.
     */
    private function callee(Expr $call): Stmt\Function_|Stmt\ClassMethod
    {
        $callee = $this->scope->declarations()->resolve($call, $this->caller)
            ?? throw new UnsupportedException('Unsupported call to ' . self::writtenName($call) . '(): the callee is not a function or static method certainly declared in the verified source.');
        $name = $callee->name->toString();
        $result = $this->scope->result($callee);

        return match (true) {
            !$this->contracts->hasContract($callee) => throw new UnsupportedException("Call to {$name}() cannot be verified: {$name} has no contract."),
            $result === null => throw new UnsupportedException("Call to {$name}() cannot be verified: {$name} is recursive or not yet verified."),
            $result->status !== VerificationStatus::Verified => throw new UnsupportedException("Call to {$name}() relies on a contract that is not verified: {$name} is {$result->status->value}."),
            default => $callee,
        };
    }

    /**
     * Describes the callee of a call as written in the source.
     *
     * @param Expr $call Function or static method call.
     * @return string Name, Class::method, or the node type for dynamic callees.
     */
    private static function writtenName(Expr $call): string
    {
        return match (true) {
            $call instanceof Expr\FuncCall && $call->name instanceof Node\Name => $call->name->toString(),
            $call instanceof Expr\StaticCall && $call->class instanceof Node\Name && $call->name instanceof Node\Identifier => $call->class->toString() . '::' . $call->name->toString(),
            default => $call->getType(),
        };
    }
}
