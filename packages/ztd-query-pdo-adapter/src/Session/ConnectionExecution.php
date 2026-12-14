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

    private readonly ErrorReporting $reporting;

    private readonly ErrorState $errors;

    private readonly ?MySqlColumnMeta $columnMeta;

    /**
     * The method PDO names in a warning about a statement prepare() refuses: PDO::query() while it prepares one.
     */
    private string $preparing = 'PDO::prepare()';

    /**
     * Create a shadow session for the supplied native connection.
     */
    public function __construct(private readonly PDO $pdo, ?ZtdConfig $config = null, ?Platform $platform = null)
    {
        $resolvedPlatform = $platform ?? (new DriverPlatform())->forConnection($pdo);
        $compiler = $resolvedPlatform->parameterBindingCompiler();
        $this->escaper = $compiler instanceof SqlPlaceholderEscaper ? $compiler : null;
        $this->executor = new QueryExecutor(new PdoConnection($pdo, $this->escaper), $resolvedPlatform, $config ?? ZtdConfig::default());
        $this->reporting = new ErrorReporting($pdo, $this->executor);
        $this->errors = new ErrorState();
        $this->columnMeta = MySqlColumnMeta::forConnection($pdo, $this->executor, $this->reporting);
    }

    /**
     * Return what errorCode() and errorInfo() answer for the connection.
     */
    public function errors(): ErrorState
    {
        return $this->errors;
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
     * A statement ZTD refuses, or one the driver will not prepare, fails as PDO::prepare() fails. Where the
     * driver prepares the statement as written, as MySQL's emulated prepares and PostgreSQL's deferred ones
     * do, the refusal is reported when the statement runs instead, where the driver reports the same error.
     *
     * @template TOption
     * @param array<TOption> $options Opaque options forwarded to the native driver.
     * @param Closure(PDOStatement, QueryExecutor, ?RewritePlan, PreparedQuery, int, ErrorReporting): PDOStatement $wrap
     * @throws ZtdPdoException When ZTD or the driver refuses the statement and the error mode is ERRMODE_EXCEPTION.
     */
    public function prepare(string $query, array $options, Closure $wrap): PDOStatement|false
    {
        if (!$this->executor->session()->isEnabled()) {
            $this->errors->delegate();

            return $this->pdo->prepare($query, $options);
        }

        $this->errors->clear();
        $native = $this->pdo;
        $execution = new PreparedQuery($this->executor, $query, static fn (string $sql): PDOStatement|false => $native->prepare($sql, $options), $this->columnMeta);
        try {
            $plan = $execution->rewrite();
            $compiled = $this->executor->platform()->parameterBindingCompiler()?->compile($plan->sql(), null);
            $sql = $compiled['sql'] ?? $plan->sql();
            $statement = $this->reporting->silently(static fn (): PDOStatement|false => $native->prepare($sql, $options));
        } catch (DatabaseException $exception) {
            $deferred = $exception->databaseError() === null ? null : $this->reporting->deferred($query, $options);
            if ($deferred === null) {
                return $this->reporting->refused($exception, $this->errors, $query, $this->preparing);
            }
            $statement = $deferred;
            $plan = null;
        }
        if ($statement === false) {
            return $this->reporting->raised($this->pdo, $this->errors, $query, $this->preparing);
        }

        $defaultFetchMode = $this->pdo->getAttribute(PDO::ATTR_DEFAULT_FETCH_MODE);

        return $wrap(
            $statement,
            $this->executor,
            $plan,
            $execution,
            is_int($defaultFetchMode) ? $defaultFetchMode : PDO::FETCH_BOTH,
            $this->reporting,
        );
    }

    /**
     * Execute a query through the facade's preparation dispatch.
     *
     * A failure of the statement is the connection's too, as it is for PDO::query().
     *
     * @template TFetchArgument
     * @param array<TFetchArgument> $fetchModeArgs Native fetch options.
     * @param Closure(string): (PDOStatement|false) $prepare
     * @param Closure(PDOStatement): bool $run Runs the prepared statement as PDO::query() runs it
     * @throws ZtdPdoException When ZTD refuses the statement, the transaction is aborted, or the commit is refused,
     *     and the error mode is ERRMODE_EXCEPTION.
     * @throws PDOException When the statement fails and the error mode is ERRMODE_EXCEPTION.
     */
    public function query(string $query, ?int $fetchMode, array $fetchModeArgs, Closure $prepare, Closure $run): PDOStatement|false
    {
        $read = $query;
        if ($this->executor->session()->isEnabled()) {
            $read = $this->escaper !== null && PdoConnection::emulatesPrepares($this->pdo) ? $this->literal($query) : $query;
            $transactionStatement = $this->executor->transactionStatement($read);
            if ($transactionStatement !== null) {
                return $this->transaction(
                    $transactionStatement,
                    $query,
                    'PDO::query()',
                    fn (string $sql): PDOStatement|false => $this->pdo->query($sql, $fetchMode, ...$fetchModeArgs),
                );
            }
        }

        $this->preparing = 'PDO::query()';
        try {
            $stmt = $prepare($read);
        } finally {
            $this->preparing = 'PDO::prepare()';
        }
        if ($stmt === false) {
            return false;
        }

        if ($fetchMode !== null) {
            $stmt->setFetchMode($fetchMode, ...$fetchModeArgs);
        }

        try {
            $executed = $run($stmt);
        } catch (PDOException $exception) {
            $this->errors->fail(PdoError::reportedBy($exception));

            throw $exception;
        }
        if (!$executed) {
            $this->errors->fail(PdoError::reportedBy($stmt));

            return false;
        }

        return $stmt;
    }


    /**
     * Execute statements and synchronize native transaction and shadow state.
     *
     * A statement ZTD refuses fails as PDO::exec() fails, and so does one the database refuses. In
     * ERRMODE_WARNING the statements ZTD runs in its place do not warn themselves; the failure is warned
     * about once, under PDO::exec(), as the driver warns about it.
     *
     * @param Closure(string): (int|false) $execute Preserve facade dispatch for each batch statement.
     * @throws ZtdPdoException When shadow execution rejects the SQL and the error mode is ERRMODE_EXCEPTION.
     * @throws PDOException When the connection fails the statement and the error mode is ERRMODE_EXCEPTION.
     */
    public function exec(string $statement, Closure $execute): int|false
    {
        if (!$this->executor->session()->isEnabled()) {
            $this->errors->delegate();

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

        $this->errors->clear();
        $read = $this->literal($statement);
        $transactionStatement = $this->executor->transactionStatement($read);
        if ($transactionStatement !== null) {
            return $this->transaction($transactionStatement, $statement, 'PDO::exec()', fn (string $sql): int|false => $this->pdo->exec($sql));
        }

        $executor = $this->executor;
        try {
            $executor->assertNotAborted();
            $result = $this->reporting->ran(static fn (): int|false => $executor->execStatement($read), $this->errors, $statement, 'PDO::exec()');
        } catch (DatabaseException $e) {
            $executor->abortTransaction();

            return $this->reporting->refused($e, $this->errors, $statement, 'PDO::exec()');
        }
        if ($result === false) {
            $executor->abortTransaction();
        }

        return $result;
    }

    /**
     * Runs a transaction statement on the connection and applies it to the session.
     *
     * In a transaction a failed statement has aborted, only COMMIT, ROLLBACK and ROLLBACK TO SAVEPOINT run, and a
     * COMMIT runs as ROLLBACK, as PostgreSQL ends an aborted transaction it is asked to commit. A transaction
     * statement that fails aborts the transaction, as any other statement does. A statement refused in the
     * database's place fails as the database fails it, in the connection's error mode.
     *
     * @template TResult of PDOStatement|int|false
     * @param TransactionStatement $statement What the statement does to the transaction
     * @param string $sql Statement as the application wrote it
     * @param string $function The method PDO names in a warning
     * @param Closure(string): TResult $run Runs SQL on the connection
     *
     * @return TResult|false
     * @throws ZtdPdoException When the transaction is aborted, or the commit is refused, and the error mode is
     *     ERRMODE_EXCEPTION.
     * @throws PDOException When the connection fails the statement.
     */
    public function transaction(TransactionStatement $statement, string $sql, string $function, Closure $run): PDOStatement|int|false
    {
        try {
            $this->executor->assertNotAborted($statement);
        } catch (DatabaseException $e) {
            return $this->reporting->refused($e, $this->errors, $sql, $function);
        }
        if (!$this->assertCommittable($statement, $sql, $function)) {
            return false;
        }
        $this->errors->delegate();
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
        $this->errors->delegateUnless($result);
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
        if (!$this->assertCommittable()) {
            return false;
        }
        $result = $this->pdo->commit();
        $this->errors->delegateUnless($result);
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
        $this->errors->delegateUnless($result);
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
     * The refusal fails the commit as the database fails it, in the connection's error mode.
     *
     * @param TransactionStatement|null $statement Statement that would commit, or null for commit()
     * @param string $sql The statement, as the application wrote it
     * @param string $function The method PDO names in a warning
     *
     * @return bool Whether the commit may go ahead
     *
     * @throws ZtdPdoException When a foreign key checked at the commit does not hold and the error mode is
     *     ERRMODE_EXCEPTION.
     */
    public function assertCommittable(?TransactionStatement $statement = null, string $sql = 'COMMIT', string $function = 'PDO::commit()'): bool
    {
        if (!$this->executor->session()->isEnabled()) {
            return true;
        }

        try {
            $this->executor->assertCommittable($statement);
        } catch (DatabaseException $refusal) {
            if ($this->executor->refusedCommitRollsBack()) {
                $statement === null ? $this->pdo->rollBack() : $this->pdo->exec('ROLLBACK');
            }

            return $this->reporting->refused($refusal, $this->errors, $sql, $function);
        }

        return true;
    }

    /**
     * Prefer the shadow-generated key when ZTD handles an unnamed sequence.
     */
    public function lastInsertId(?string $name = null): string|false
    {
        if ($this->executor->session()->isEnabled() && $name === null) {
            $lastInsertId = $this->executor->session()->lastInsertId();
            if ($lastInsertId !== false) {
                $this->errors->clear();

                return $lastInsertId;
            }
        }
        $this->errors->delegate();

        return $this->pdo->lastInsertId($name);
    }
}
