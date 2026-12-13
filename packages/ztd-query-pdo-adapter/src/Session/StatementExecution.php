<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Pdo\Session;

use Closure;
use PDOException;
use PDOStatement as NativePdoStatement;
use ZtdQuery\Adapter\Pdo\Driver\PdoStatement;
use ZtdQuery\Adapter\Pdo\ZtdPdoException;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Connection\StatementInterface;
use ZtdQuery\ExecuteResult;
use ZtdQuery\Platform\ResultColumnTypeResolver;
use ZtdQuery\QueryExecutor;
use ZtdQuery\Rewrite\RewritePlan;

/**
 * Coordinates rewritten preparation, native execution and shadow post-processing.
 * Its StatementInterface exposes native result rows to the core result-select runner.
 *
 * @visibility ZtdQuery\Adapter\Pdo
 */
final class StatementExecution implements StatementInterface
{
    private ?ExecuteResult $result = null;

    /**
     * Retain the native statement and the plan that governs its execution.
     */
    public function __construct(
        private NativePdoStatement $statement,
        private readonly QueryExecutor $executor,
        private ?RewritePlan $plan,
        private readonly ?PreparedQuery $prepared = null,
        private readonly Bindings $bindings = new Bindings(),
    ) {
    }

    /**
     * Retain a parameter binding and apply it to the current native statement.
     *
     * @param Closure(NativePdoStatement, int|string): bool $binding Given the placeholder to bind
     */
    public function bindParameter(int|string $parameter, Closure $binding): bool
    {
        $this->bindings->parameter($parameter, $binding);
        return $binding($this->statement, $parameter);
    }

    /**
     * {@inheritDoc}
     *
     * In a transaction PostgreSQL has aborted, the statement is refused, and a statement that fails aborts the
     * transaction where the database does.
     *
     * @throws ZtdPdoException When shadow post-processing fails, or the transaction is aborted.
     * @throws PDOException When the connection fails the statement.
     * @throws DatabaseException When the session rejects the query.
     */
    public function execute(?array $params = null): bool
    {
        try {
            $this->executor->assertNotAborted();
        } catch (DatabaseException $exception) {
            throw new ZtdPdoException($exception->getMessage(), 0, $exception);
        }

        try {
            $this->result = null;
            if ($this->prepared !== null) {
                $this->plan = $this->prepared->rewrite();
                $compiler = $this->executor->platform()->parameterBindingCompiler();
                $compiled = $compiler?->compile($this->plan->sql(), $params)
                    ?? ['sql' => $this->plan->sql(), 'params' => $params];
                $this->statement = $this->prepared->prepare($compiled['sql']);
                $params = $compiled['params'];
                $this->bindings->apply($this->statement, $this->bindings->placeholders($compiler, $this->plan->sql()));
            }
            if ($this->plan !== null && !$this->executor->shouldExecute($this->plan)) {
                return false;
            }
            $success = $this->prepared === null
                ? $this->statement->execute($params)
                : (new ParameterBinder())->execute($this->statement, $params);
            if (!$success) {
                $this->executor->abortTransaction();

                return false;
            }

            return $this->plan === null || !$this->executor->needsPostProcessing($this->plan) || $this->postProcess($this->plan);
        } catch (PDOException|DatabaseException $failure) {
            $this->executor->abortTransaction();

            throw $failure;
        }
    }

    /**
     * Apply a result-select query's rows to the session's shadow state.
     *
     * @throws ZtdPdoException When the core rejects the simulated mutation.
     */
    public function postProcess(RewritePlan $plan): bool
    {
        try {
            /**
             * @throws DatabaseException
             */
            $this->result = $this->executor->processExecutedStatement($plan, $this);
        } catch (DatabaseException $exception) {
            throw new ZtdPdoException($exception->getMessage(), 0, $exception);
        }
        return $this->result->isSuccess();
    }

    /**
     * Return the driver statement currently serving this execution.
     */
    public function native(): NativePdoStatement
    {
        return $this->statement;
    }

    /**
     * Return the result of shadow post-processing, when the query required it.
     */
    public function result(): ?ExecuteResult
    {
        return $this->result;
    }

    /**
     * Return the bindings retained across native statement replacements.
     */
    public function bindings(): Bindings
    {
        return $this->bindings;
    }

    /**
     * {@inheritDoc}
     */
    public function fetchAll(): array
    {
        return (new PdoStatement($this->statement))->fetchAll();
    }

    /**
     * {@inheritDoc}
     */
    public function resultColumns(ResultColumnTypeResolver $typeResolver): array
    {
        return (new PdoStatement($this->statement))->resultColumns($typeResolver);
    }

    /**
     * {@inheritDoc}
     */
    public function rowCount(): int
    {
        return $this->statement->rowCount();
    }
}
