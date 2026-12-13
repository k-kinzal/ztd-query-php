<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Pdo\Session;

use Closure;
use PDO;
use PDOException;
use PDOStatement;
use ZtdQuery\Adapter\Pdo\Driver\PdoConnection;
use ZtdQuery\Adapter\Pdo\ZtdPdoException;
use ZtdQuery\Config\ZtdConfig;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Platform;
use ZtdQuery\Platform\SqlPlaceholderEscaper;
use ZtdQuery\QueryExecutor;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Sql\TransactionStatement;

/**
 * Coordinates native connection execution with its shadow session.
 *
 * @visibility ZtdQuery\Adapter\Pdo
 */
final class ConnectionExecution
{
    private readonly QueryExecutor $executor;

    private readonly ?SqlPlaceholderEscaper $escaper;

    /**
     * Create a shadow session for the supplied native connection.
     */
    public function __construct(private readonly PDO $pdo, ?ZtdConfig $config = null, ?Platform $platform = null)
    {
        $resolvedPlatform = $platform ?? (new DriverPlatform())->forConnection($pdo);
        $compiler = $resolvedPlatform->parameterBindingCompiler();
        $this->escaper = $compiler instanceof SqlPlaceholderEscaper ? $compiler : null;
        $this->executor = new QueryExecutor(new PdoConnection($pdo, $this->escaper), $resolvedPlatform, $config ?? ZtdConfig::default());
    }

    /**
     * Writes SQL that PDO sends as it is written, so that ZTD, which reads PDO placeholders, reads none in it.
     *
     * PDO reads placeholders in prepare(), and in a query() it prepares on the server. It sends an emulated
     * query() and every exec() as written, so a `?` there is the server's. When the platform cannot write
     * the SQL so, it is left as it is.
     */
    public function literal(string $sql): string
    {
        return $this->escaper?->escape($sql) ?? $sql;
    }

    /**
     * Return the wrapped native connection.
     */
    public function native(): PDO
    {
        return $this->pdo;
    }

    /**
     * Return the core executor shared by all statements on this connection.
     */
    public function executor(): QueryExecutor
    {
        return $this->executor;
    }

    /**
     * Prepare native SQL and let the facade wrap the resulting execution plan.
     *
     * @template TOption
     * @param array<TOption> $options Opaque options forwarded to the native driver.
     * @param Closure(PDOStatement, QueryExecutor, RewritePlan, PreparedQuery, int): PDOStatement $wrap
     * @throws ZtdPdoException When rewriting cannot prepare the statement.
     */
    public function prepare(string $query, array $options, Closure $wrap): PDOStatement|false
    {
        if (!$this->executor->session()->isEnabled()) {
            return $this->pdo->prepare($query, $options);
        }

        try {
            $native = $this->pdo;
            $execution = new PreparedQuery($this->executor, $query, static fn (string $sql): PDOStatement|false => $native->prepare($sql, $options));
            $plan = $execution->rewrite();
            $compiled = $this->executor->platform()->parameterBindingCompiler()?->compile($plan->sql(), null);
            $statement = $execution->prepare($compiled['sql'] ?? $plan->sql());
        } catch (DatabaseException $exception) {
            throw new ZtdPdoException($exception->getMessage(), 0, $exception);
        }

        $defaultFetchMode = $this->pdo->getAttribute(PDO::ATTR_DEFAULT_FETCH_MODE);

        return $wrap(
            $statement,
            $this->executor,
            $plan,
            $execution,
            is_int($defaultFetchMode) ? $defaultFetchMode : PDO::FETCH_BOTH,
        );
    }

    /**
     * Execute a query through the facade's preparation dispatch.
     *
     * @template TFetchArgument
     * @param array<TFetchArgument> $fetchModeArgs Native fetch options.
     * @param Closure(string): (PDOStatement|false) $prepare
     * @throws ZtdPdoException When the transaction is aborted, or the commit is refused.
     * @throws PDOException When the connection fails a transaction statement.
     */
    public function query(string $query, ?int $fetchMode, array $fetchModeArgs, Closure $prepare): PDOStatement|false
    {
        $read = $query;
        if ($this->executor->session()->isEnabled()) {
            $read = $this->escaper !== null && PdoConnection::emulatesPrepares($this->pdo) ? $this->literal($query) : $query;
            $transactionStatement = $this->executor->transactionStatement($read);
            if ($transactionStatement !== null) {
                return $this->transaction(
                    $transactionStatement,
                    $query,
                    fn (string $sql): PDOStatement|false => $this->pdo->query($sql, $fetchMode, ...$fetchModeArgs),
                );
            }
        }

        $stmt = $prepare($read);
        if ($stmt === false) {
            return false;
        }

        if ($fetchMode !== null) {
            $stmt->setFetchMode($fetchMode, ...$fetchModeArgs);
        }

        if (!$stmt->execute()) {
            return false;
        }

        return $stmt;
    }

    /**
     * Execute statements and synchronize native transaction and shadow state.
     *
     * @param Closure(string): (int|false) $execute Preserve facade dispatch for each batch statement.
     * @throws ZtdPdoException When shadow execution rejects the SQL.
     * @throws PDOException When the connection fails a transaction statement.
     */
    public function exec(string $statement, Closure $execute): int|false
    {
        if (!$this->executor->session()->isEnabled()) {
            return $this->pdo->exec($statement);
        }

        $statements = $this->executor->splitStatements($statement);
        if (count($statements) > 1) {
            $affectedRows = 0;
            foreach ($statements as $one) {
                $result = $execute($one);
                if ($result === false) {
                    return false;
                }
                $affectedRows = $result;
            }

            return $affectedRows;
        }

        $read = $this->literal($statement);
        $transactionStatement = $this->executor->transactionStatement($read);
        if ($transactionStatement !== null) {
            return $this->transaction($transactionStatement, $statement, fn (string $sql): int|false => $this->pdo->exec($sql));
        }

        try {
            $this->executor->assertNotAborted();

            return $this->executor->execStatement($read);
        } catch (DatabaseException $e) {
            $this->executor->abortTransaction();

            throw new ZtdPdoException($e->getMessage(), 0, $e);
        }
    }

    /**
     * Runs a transaction statement on the connection and applies it to the session.
     *
     * In a transaction a failed statement has aborted, only COMMIT, ROLLBACK and ROLLBACK TO SAVEPOINT run, and a
     * COMMIT runs as ROLLBACK, as PostgreSQL ends an aborted transaction it is asked to commit. A transaction
     * statement that fails aborts the transaction, as any other statement does.
     *
     * @template TResult of PDOStatement|int|false
     * @param TransactionStatement $statement What the statement does to the transaction
     * @param string $sql Statement as the application wrote it
     * @param Closure(string): TResult $run Runs SQL on the connection
     *
     * @return TResult
     * @throws ZtdPdoException When the transaction is aborted, or the commit is refused.
     * @throws PDOException When the connection fails the statement.
     */
    public function transaction(TransactionStatement $statement, string $sql, Closure $run): PDOStatement|int|false
    {
        try {
            $this->executor->assertNotAborted($statement);
        } catch (DatabaseException $e) {
            throw new ZtdPdoException($e->getMessage(), 0, $e);
        }
        $this->assertCommittable($statement);
        $session = $this->executor->session();
        $rollsBack = $session->isTransactionAborted() && $session->transactionOutcome($statement)->commits();
        try {
            $result = $run($rollsBack ? 'ROLLBACK' : $sql);
        } catch (PDOException $e) {
            $this->executor->abortTransaction();

            throw $e;
        }
        $result === false ? $this->executor->abortTransaction() : $session->applyTransactionStatement($statement);

        return $result;
    }

    /**
     * Begin the native transaction before opening a shadow transaction.
     */
    public function beginTransaction(): bool
    {
        $result = $this->pdo->beginTransaction();
        if ($result) {
            $this->executor->session()->beginTransaction();
        }

        return $result;
    }

    /**
     * Commit the shadow transaction after the native commit succeeds.
     *
     * A transaction a failed statement has aborted is rolled back instead, as PostgreSQL rolls it back.
     *
     * @throws ZtdPdoException When a foreign key checked at the commit does not hold.
     */
    public function commit(): bool
    {
        if ($this->executor->session()->isTransactionAborted()) {
            $result = $this->pdo->rollBack();
            if ($result) {
                $this->executor->session()->commitTransaction();
            }

            return $result;
        }
        $this->assertCommittable();
        $result = $this->pdo->commit();
        if ($result) {
            $this->executor->session()->commitTransaction();
        }

        return $result;
    }

    /**
     * Roll back shadow state after the native rollback succeeds.
     */
    public function rollBack(): bool
    {
        $result = $this->pdo->rollBack();
        if ($result) {
            $this->executor->session()->rollBackTransaction();
        }

        return $result;
    }

    /**
     * Refuses a commit the database would refuse, before the connection commits.
     *
     * Where the database ends a transaction whose commit it refuses, the session's transaction has already been
     * rolled back, and the connection's is rolled back too, so that both end as the database's would.
     *
     * @param TransactionStatement|null $statement Statement that would commit, or null for commit()
     *
     * @throws ZtdPdoException When a foreign key checked at the commit does not hold.
     */
    public function assertCommittable(?TransactionStatement $statement = null): void
    {
        if (!$this->executor->session()->isEnabled()) {
            return;
        }

        try {
            $this->executor->assertCommittable($statement);
        } catch (DatabaseException $refusal) {
            if ($this->executor->refusedCommitRollsBack()) {
                $statement === null ? $this->pdo->rollBack() : $this->pdo->exec('ROLLBACK');
            }

            throw new ZtdPdoException($refusal->getMessage(), 0, $refusal);
        }
    }

    /**
     * Prefer the shadow-generated key when ZTD handles an unnamed sequence.
     */
    public function lastInsertId(?string $name = null): string|false
    {
        if ($this->executor->session()->isEnabled() && $name === null) {
            $lastInsertId = $this->executor->session()->lastInsertId();
            if ($lastInsertId !== false) {
                return $lastInsertId;
            }
        }

        return $this->pdo->lastInsertId($name);
    }
}
