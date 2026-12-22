<?php

declare(strict_types=1);

namespace PHPVerify;

use PHPVerify\Analysis\ControlFlow;
use PHPVerify\Analysis\Expression;
use PHPVerify\Analysis\ExpressionCompiler;
use PHPVerify\Analysis\Logic;
use PHPVerify\Analysis\Unsupported;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\SolverStatus;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\Parser;

final readonly class FunctionVerifier
{
    public function __construct(
        private Parser $parser,
        private Solver $solver,
        private ExpressionCompiler $compiler = new ExpressionCompiler(),
    ) {}

    public function hasContract(Stmt\Function_|Stmt\ClassMethod $function): bool
    {
        foreach ($function->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if ($this->contractType($attribute) !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    public function verify(Stmt\Function_|Stmt\ClassMethod $function): VerificationResult
    {
        $name = $function instanceof Stmt\Function_
            ? ($function->namespacedName ?? $function->name)->toString()
            : $function->name->toString();
        $line = $function->getStartLine();

        try {
            if (PHP_INT_SIZE !== 8 || $function->byRef || $function->stmts === null
                || ($function instanceof Stmt\ClassMethod && !$function->isStatic())) {
                throw new Unsupported('Only concrete, non-reference functions and static methods on 64-bit PHP are supported.');
            }

            $returnSort = $this->sort($function->returnType);
            $variables = [];
            $symbols = [];
            $domain = [];

            foreach ($function->params as $parameter) {
                $nameOfParameter = $parameter->var->name ?? null;
                if (!is_string($nameOfParameter) || !preg_match('/^[a-zA-Z_][a-zA-Z_0-9]*$/D', $nameOfParameter)
                    || $nameOfParameter === 'result' || isset($variables[$nameOfParameter])
                    || $parameter->byRef || $parameter->variadic
                    || $parameter->default !== null) {
                    throw new Unsupported('Unsupported parameter declaration.');
                }

                $sort = $this->sort($parameter->type);
                $symbol = 'v_' . $nameOfParameter;
                $symbols[$symbol] = $sort;
                $variables[$nameOfParameter] = new Expression($sort, $symbol);
                if ($sort === 'Int') {
                    $domain[] = Logic::integerRange($symbol);
                }
            }

            [$requires, $ensures] = $this->contracts($function);
            if ($ensures === []) {
                throw new Unsupported('At least one postcondition is required.');
            }

            foreach ($requires as $expression) {
                $domain[] = $this->contract($expression, $variables);
            }

            $precondition = Logic::and(...$domain);
            $feasibility = $this->solver->check($symbols, $precondition);
            if ($feasibility->status !== SolverStatus::Satisfiable) {
                throw new Unsupported($feasibility->status === SolverStatus::Unsatisfiable
                    ? 'Preconditions are unsatisfiable.'
                    : 'Precondition feasibility unknown. ' . $feasibility->diagnostic);
            }

            $flow = (new ControlFlow($this->compiler, $variables, $returnSort))->analyse($function->stmts);
            $safety = $this->solver->check($symbols, Logic::and($precondition, Logic::or(...$flow['unsafe'])));
            if ($safety->status !== SolverStatus::Unsatisfiable) {
                return new VerificationResult($name, $line, VerificationStatus::Unknown,
                    'Cannot establish integer safety or complete return coverage. ' . $safety->diagnostic,
                    $safety->model);
            }

            $violations = [];
            foreach ($flow['returns'] as $return) {
                $scope = [...$variables, 'result' => $return['value']];
                $postconditions = [];
                foreach ($ensures as $expression) {
                    $postconditions[] = $this->contract($expression, $scope);
                }
                $violations[] = Logic::and($return['path'], Logic::not(Logic::and(...$postconditions)));
            }

            $check = $this->solver->check($symbols, Logic::and($precondition, Logic::or(...$violations)));

            return match ($check->status) {
                SolverStatus::Unsatisfiable => new VerificationResult($name, $line, VerificationStatus::Verified, 'All postconditions hold within the supported model.'),
                SolverStatus::Satisfiable => new VerificationResult($name, $line, VerificationStatus::Disproved, 'Postcondition violated.', $check->model),
                SolverStatus::Unknown => new VerificationResult($name, $line, VerificationStatus::Unknown, 'Solver could not decide. ' . $check->diagnostic),
            };
        } catch (Unsupported | Error $exception) {
            return new VerificationResult($name, $line, VerificationStatus::Unknown, $exception->getMessage());
        }
    }

    private function sort(null|Node\Identifier|Node\Name|Node\ComplexType $type): string
    {
        return match ($type instanceof Node\Identifier ? strtolower($type->name) : null) {
            'int' => 'Int',
            'bool' => 'Bool',
            default => throw new Unsupported('Only int and bool types are supported.'),
        };
    }

    private function contractType(Node\Attribute $attribute): ?string
    {
        return match (strtolower($attribute->name->toString())) {
            strtolower(Requires::class) => 'requires',
            strtolower(Ensures::class) => 'ensures',
            default => null,
        };
    }

    /** @return array{list<string>, list<string>} */
    private function contracts(Stmt\Function_|Stmt\ClassMethod $function): array
    {
        $requires = [];
        $ensures = [];

        foreach ($function->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                $type = $this->contractType($attribute);
                if ($type === null) {
                    continue;
                }

                $argument = $attribute->args[0] ?? null;
                if (count($attribute->args) !== 1 || !$argument instanceof Node\Arg
                    || $argument->unpack || $argument->byRef
                    || ($argument->name !== null && $argument->name->toString() !== 'expression')
                    || !$argument->value instanceof Node\Scalar\String_) {
                    throw new Unsupported('Contract requires one literal string.');
                }

                if ($type === 'requires') {
                    $requires[] = $argument->value->value;
                } else {
                    $ensures[] = $argument->value->value;
                }
            }
        }

        return [$requires, $ensures];
    }

    /** @param array<string, Expression> $variables */
    private function contract(string $expression, array $variables): string
    {
        $nodes = $this->parser->parse('<?php return ' . $expression . ';');
        if (count($nodes ?? []) !== 1 || !$nodes[0] instanceof Stmt\Return_ || $nodes[0]->expr === null) {
            throw new Unsupported('Contract must contain exactly one expression.');
        }

        return $this->compiler->compile($nodes[0]->expr, $variables, true)->requireSort('Bool')->term;
    }
}
