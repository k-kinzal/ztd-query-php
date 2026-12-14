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

    private readonly ErrorState $errors;

    /**
     * Retain the native statement and the plan that governs its execution.
     *
     * @param ErrorReporting|null $reporting Reports failures as PDO does, or null to raise ZTD's refusals as ZtdPdoException
     */
    public function __construct(
        private NativePdoStatement $statement,
        private readonly QueryExecutor $executor,
        private ?RewritePlan $plan,
        private readonly ?PreparedQuery $prepared = null,
        private readonly Bindings $bindings = new Bindings(),
        private readonly ?ErrorReporting $reporting = null,
        private readonly BufferedRow $rows = new BufferedRow(),
    ) {
        $this->errors = new ErrorState();
    }

    /**
     * Return what errorCode() and errorInfo() answer for the statement.
     */
    public function errors(): ErrorState
    {
        return $this->errors;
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
     * A statement ZTD refuses fails as PDOStatement::execute() fails, and so does one the database refuses. In a
     * transaction PostgreSQL has aborted, the statement is refused, and a statement that fails aborts the
     * transaction where the database does.
     *
     * @param string $function The method PDO names in a warning: PDO::query() when the statement runs for it
     *
     * @throws ZtdPdoException When ZTD refuses the statement and the error mode is ERRMODE_EXCEPTION.
     * @throws PDOException When the database refuses the statement and the error mode is ERRMODE_EXCEPTION.
     */
    public function execute(?array $params = null, string $function = 'PDOStatement::execute()'): bool
    {
        $this->result = null;
        $this->errors->clear();
        $sql = $this->prepared?->sql() ?? $this->statement->queryString;
        try {
            $this->executor->assertNotAborted();
            if ($this->prepared !== null) {
                $this->plan = $this->prepared->rewrite();
                $compiler = $this->executor->platform()->parameterBindingCompiler();
                $compiled = $compiler?->compile($this->plan->sql(), $params)
                    ?? ['sql' => $this->plan->sql(), 'params' => $params];
                $prepared = $this->prepared;
                $statement = $this->reporting === null
                    ? $prepared->prepare($compiled['sql'])
                    : $this->reporting->silently(static fn (): NativePdoStatement|false => $prepared->prepare($compiled['sql']));
                if ($statement === false) {
                    return $this->reporting?->raisedOnConnection($this->errors, $sql, $function) ?? false;
                }
                $this->statement = $statement;
                $params = $compiled['params'];
                $this->bindings->apply($this->statement, $this->bindings->placeholders($compiler, $this->plan->sql()));
            }
            if ($this->plan !== null && !$this->executor->shouldExecute($this->plan)) {
                return false;
            }
            $native = $this->statement;
            $run = $this->prepared === null
                ? static fn (): bool => $native->execute($params)
                : static fn (): bool => (new ParameterBinder())->execute($native, $params);
            $success = $this->reporting === null ? $run() : $this->reporting->silently($run);
            if (!$success) {
                $this->executor->abortTransaction();

                return $this->reporting?->raised($native, $this->errors, $sql, $function) ?? false;
            }

            return $this->plan === null || !$this->executor->needsPostProcessing($this->plan) || $this->postProcess($this->plan);
        } catch (DatabaseException $exception) {
            $this->executor->abortTransaction();

            return $this->reporting?->refused($exception, $this->errors, $sql, $function)
                ?? throw new ZtdPdoException($exception->getMessage(), 0, $exception);
        } catch (PDOException $exception) {
            $this->executor->abortTransaction();
            $this->errors->fail(PdoError::reportedBy($exception));

            throw $exception;
        }
    }

    /**
     * Apply a result-select query's rows to the session's shadow state.
     *
     * @throws DatabaseException When the core rejects the simulated mutation.
     */
    public function postProcess(RewritePlan $plan): bool
    {
        $this->result = $this->executor->processExecutedStatement($plan, $this);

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
     * Return what PDOStatement::getColumnMeta() reports for the column at the position of the result.
     *
     * The driver's metadata is reported, except for a column read as it is from a session table, which the
     * prepared query describes as the driver describes the table's column.
     *
     * @return array{name: string, table?: string, native_type?: string, len: int, flags: array<int, string>, precision: int<0, max>, pdo_type: 0|1|2|3|4|5|6|536870912|1073741824|2147483648}|false
     */
    public function columnMeta(int $column): array|false
    {
        $meta = $this->statement->getColumnMeta($column);

        return $meta === false || $this->prepared === null ? $meta : $this->prepared->columnMeta($meta, $this->plan, $column, $this->statement->columnCount());
    }

    /**
     * Return the result of shadow post-processing, when the query required it.
     */
    public function result(): ?ExecuteResult
    {
        return $this->result;
    }

    /**
     * Return the fetch state that shapes the rows the statement answers.
     */
    public function rows(): BufferedRow
    {
        return $this->rows;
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
     *
     * The rows are read without letting the driver raise what reading them fails with, as the statement was
     * executed, so that a failure on a row after the first is raised once, under the method the application
     * called, as execute() raises a failure of the statement.
     *
     * @throws DatabaseException When the database fails while the rows are read.
     */
    public function fetchAll(): array
    {
        $statement = new PdoStatement($this->statement);
        if ($this->reporting === null) {
            return $statement->fetchAll();
        }
        $rows = [];
        $this->reporting->silently(static function () use ($statement, &$rows): void {
            $rows = $statement->fetchAll();
        });

        return $rows;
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
