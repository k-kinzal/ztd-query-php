<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Pdo\Session;

use Closure;
use PDOStatement;
use ZtdQuery\Platform\ParameterBindingCompiler;

/**
 * Replays native bindings and fetch options whenever rewriting replaces a statement.
 * Callbacks retain references and arbitrary native driver arguments at the PDO boundary.
 *
 * A platform may write the positional placeholders of the rewritten SQL as named ones, so that one value can
 * stand in several places. PDO finds a value bound by position under such a name only when the server
 * prepares the statement; with emulated prepares it finds none. A value bound by position is therefore
 * replayed under each name the platform wrote for its position.
 *
 * @visibility ZtdQuery\Adapter\Pdo
 */
final class Bindings
{
    /** @var array<int|string, Closure(PDOStatement, int|string): bool> */
    private array $parameters = [];

    /** @var (Closure(PDOStatement): bool)|null */
    private ?Closure $fetch = null;

    /**
     * Remember the latest binding made for this placeholder.
     *
     * @param Closure(PDOStatement, int|string): bool $binding Native bindValue or bindParam operation, given the
     *     placeholder to bind
     */
    public function parameter(int|string $name, Closure $binding): void
    {
        $this->parameters[$name] = $binding;
    }

    /**
     * Remember the caller's native fetch options.
     *
     * @param Closure(PDOStatement): bool $fetch Native setFetchMode operation.
     */
    public function fetch(Closure $fetch): void
    {
        $this->fetch = $fetch;
    }

    /**
     * Apply the remembered options to a newly prepared native statement.
     *
     * @param array<int, list<string>> $placeholders Position => the named placeholders written for it
     */
    public function apply(PDOStatement $statement, array $placeholders = []): void
    {
        foreach ($this->parameters as $parameter => $binding) {
            foreach (is_int($parameter) && isset($placeholders[$parameter]) ? $placeholders[$parameter] : [$parameter] as $placeholder) {
                $binding($statement, $placeholder);
            }
        }
        if ($this->fetch !== null) {
            ($this->fetch)($statement);
        }
    }

    /**
     * Returns the named placeholders a platform writes in a rewritten statement for each position bound by
     * position, read from the parameters its compiler gives each name.
     *
     * @return array<int, list<string>> Position => named placeholders; empty when the platform keeps positions
     */
    public function placeholders(?ParameterBindingCompiler $compiler, string $sql): array
    {
        $positions = [];
        foreach (array_keys($this->parameters) as $parameter) {
            if (is_int($parameter) && $parameter >= 1) {
                $positions[$parameter - 1] = $parameter;
            }
        }
        if ($compiler === null || $positions === []) {
            return [];
        }
        $placeholders = [];
        foreach ($compiler->compile($sql, $positions)['params'] ?? [] as $name => $position) {
            if (is_string($name) && is_int($position)) {
                $placeholders[$position][] = str_starts_with($name, ':') ? $name : ':' . $name;
            }
        }

        return $placeholders;
    }
}
