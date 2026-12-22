<?php

declare(strict_types=1);

namespace PHPVerify\Analysis;

use PhpParser\Node\Stmt;

final class ControlFlow
{
    /** @var list<array{path: string, value: Expression}> */
    private array $returns = [];

    /** @var list<string> */
    private array $unsafe = [];

    private int $steps = 0;

    /**
     * @param array<string, Expression> $variables
     */
    public function __construct(
        private readonly ExpressionCompiler $compiler,
        private readonly array $variables,
        private readonly string $returnSort,
    ) {}

    /**
     * @param list<Stmt> $statements
     * @return array{returns: list<array{path: string, value: Expression}>, unsafe: list<string>}
     */
    public function analyse(array $statements): array
    {
        $this->returns = [];
        $this->unsafe = [];
        $this->steps = 0;

        $fallthrough = $this->walk($statements, ['true']);

        return [
            'returns' => $this->returns,
            'unsafe' => [...$this->unsafe, ...$fallthrough],
        ];
    }

    /**
     * @param list<Stmt> $statements
     * @param list<string> $paths
     * @return list<string>
     */
    private function walk(array $statements, array $paths): array
    {
        foreach ($statements as $statement) {
            $next = [];

            foreach ($paths as $path) {
                if (++$this->steps > 2048) {
                    throw new Unsupported('Control-flow exploration limit exceeded.');
                }

                if ($statement instanceof Stmt\Nop) {
                    $next[] = $path;
                } elseif ($statement instanceof Stmt\Return_ && $statement->expr !== null) {
                    $value = $this->compiler->compile($statement->expr, $this->variables)->requireSort($this->returnSort);
                    $this->returns[] = [
                        'path' => $this->guard($path, $value),
                        'value' => $value,
                    ];
                } elseif ($statement instanceof Stmt\If_) {
                    $remaining = $path;
                    foreach ([$statement, ...$statement->elseifs] as $branch) {
                        $condition = $this->compiler->compile($branch->cond, $this->variables)->requireSort('Bool');
                        $remaining = $this->guard($remaining, $condition);
                        $next = [...$next, ...$this->walk($branch->stmts, [Logic::and($remaining, $condition->term)])];
                        $remaining = Logic::and($remaining, Logic::not($condition->term));
                    }
                    $next = [...$next, ...$this->walk($statement->else?->stmts ?? [], [$remaining])];
                } else {
                    throw new Unsupported('Unsupported statement: ' . $statement->getType());
                }
            }

            $paths = $next;
        }

        return $paths;
    }

    private function guard(string $path, Expression $expression): string
    {
        if ($expression->safe !== 'true') {
            $this->unsafe[] = Logic::and($path, Logic::not($expression->safe));
        }

        return Logic::and($path, $expression->safe);
    }
}
