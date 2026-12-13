<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Mysqli\Session;

use Closure;
use mysqli;
use mysqli_result;
use mysqli_stmt;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliConnection;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliLink;
use ZtdQuery\Adapter\Mysqli\ZtdMysqliException;
use ZtdQuery\Config\ZtdConfig;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Platform;
use ZtdQuery\Platform\MySql\MySqlPlatform;
use ZtdQuery\QueryExecutor;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Schema\ResultColumnOrigin;
use ZtdQuery\Sql\TransactionStatement;

/**
 * Coordinates native connection execution with its shadow session.
 *
 * @visibility ZtdQuery\Adapter\Mysqli
 */
final class ConnectionExecution
{
    private ?QueryExecutor $executor = null;

    private ?int $ztdAffectedRowCount = null;

    private ?RewritePlan $asyncPlan = null;

    /**
     * The metadata to report for the columns of the result the connection holds unread, when ZTD describes them.
     *
     * @var list<array<string, int|string>|null>|null
     */
    private ?array $resultColumns = null;

    private readonly MysqliLink $link;

    /**
     * Create a shadow session for the supplied connection.
     *
     * The session reads the schema the first time it is used, so the connection
     * may still be connected after this, as with mysqli_init(). The connection may
     * be a ZtdMysqli itself, whose methods apply ZTD, so it is driven through the
     * native mysqli_* functions. A connection that owns the session, a ZtdMysqli, is
     * referred to weakly, so that dropping it closes it as dropping a mysqli does.
     */
    public function __construct(mysqli $mysqli, private readonly ?ZtdConfig $config = null, private readonly ?Platform $platform = null, bool $ownsSession = false)
    {
        $this->link = new MysqliLink($mysqli, $ownsSession);
    }

    /**
     * Return the connection statements run on.
     */
    public function native(): mysqli
    {
        return $this->link->connection();
    }

    /**
     * Return the core executor shared by statements on this connection.
     */
    public function executor(): QueryExecutor
    {
        return $this->executor ??= new QueryExecutor(new MysqliConnection($this->link), $this->platform ?? new MySqlPlatform(), $this->config ?? ZtdConfig::default());
    }

    /**
     * Records that the connection's current database may have changed outside the statements the session reads.
     *
     * The session asks the server for its current database before it reads the next statement, and from then on
     * reads and writes the tables of that database. A session not created yet reads it when it is.
     */
    public function currentDatabaseChanged(): void
    {
        $platform = $this->executor?->platform();
        if ($platform instanceof MySqlPlatform) {
            $platform->currentDatabaseChanged();
        }
    }

    /**
     * Return the simulated count when native affected_rows must be overridden.
     */
    public function simulatedAffectedRows(): ?int
    {
        return $this->ztdAffectedRowCount;
    }

    /**
     * Run a query over the text protocol, as mysqli::query() does, with the SQL ZTD rewrote it to.
     *
     * A read is sent with the caller's result mode, so the result is the native one. A simulated
     * write reads back the rows it would produce, applies them to the session, and answers true,
     * since a write has no result set. An asynchronous write is submitted, and applied when it is
     * reaped.
     *
     * @throws ZtdMysqliException When ZTD cannot rewrite the statement or apply what it read back.
     */
    public function query(string $query, int $resultMode): mysqli_result|bool
    {
        $this->ztdAffectedRowCount = null;
        $this->asyncPlan = null;
        $this->resultColumns = null;
        $plan = $this->plan($query);
        if (!$plan instanceof RewritePlan) {
            return $this->passthrough($plan, mysqli_query($this->native(), $query, $resultMode));
        }
        if (!$this->executor()->shouldExecute($plan)) {
            return false;
        }
        if (!$this->executor()->needsPostProcessing($plan)) {
            return $this->read($plan, $resultMode);
        }
        if (($resultMode & MYSQLI_ASYNC) !== 0) {
            $submitted = mysqli_query($this->native(), $plan->sql(), MYSQLI_ASYNC);
            $this->asyncPlan = $submitted === false ? null : $plan;

            return $submitted;
        }

        return $this->simulate($plan, mysqli_query($this->native(), $plan->sql()));
    }

    /**
     * Run a query over the text protocol, as mysqli::real_query() does, leaving a read's result
     * for store_result() or use_result() on the native connection.
     *
     * A simulated write leaves no result, so store_result() and use_result() answer false after
     * it, as they do after a native write.
     *
     * @throws ZtdMysqliException When ZTD cannot rewrite the statement or apply what it read back.
     */
    public function realQuery(string $query): bool
    {
        $this->ztdAffectedRowCount = null;
        $this->asyncPlan = null;
        $this->resultColumns = null;
        $plan = $this->plan($query);
        if (!$plan instanceof RewritePlan) {
            return $this->passthrough($plan, mysqli_real_query($this->native(), $query)) !== false;
        }
        if (!$this->executor()->shouldExecute($plan)) {
            return false;
        }
        if (!$this->executor()->needsPostProcessing($plan)) {
            return $this->send($plan, $this->describedColumns($plan));
        }

        return $this->simulate($plan, mysqli_query($this->native(), $plan->sql()));
    }

    /**
     * Run a read as mysqli::query() does, reporting the metadata ZTD describes for the columns of its result.
     *
     * A read whose columns ZTD does not describe, or one run asynchronously, answers the native result.
     */
    public function read(RewritePlan $plan, int $resultMode): mysqli_result|bool
    {
        $columns = $this->describedColumns($plan);
        if ($columns === null || !in_array($resultMode, [MYSQLI_STORE_RESULT, MYSQLI_USE_RESULT], true)) {
            return mysqli_query($this->native(), $plan->sql(), $resultMode);
        }

        if (!$this->send($plan, $columns)) {
            return false;
        }

        return $this->resultColumns === null ? true : $this->result($resultMode);
    }

    /**
     * Send a read as mysqli::real_query() does, remembering the metadata to report for the columns of its result.
     *
     * @param list<array<string, int|string>|null>|null $columns The metadata, or null when ZTD describes no column.
     */
    public function send(RewritePlan $plan, ?array $columns): bool
    {
        $sent = mysqli_real_query($this->native(), $plan->sql());
        $fields = $sent ? mysqli_field_count($this->native()) : 0;
        $this->resultColumns = $columns === null || $fields === 0 ? null : (count($columns) === $fields ? $columns : []);

        return $sent;
    }

    /**
     * The metadata to report for each result column of a read, or null when ZTD describes none of them.
     *
     * A column read as it is from a session table is described as the server describes the table's
     * column; the server's own metadata is reported for the others.
     *
     * @return list<array<string, int|string>|null>|null
     */
    public function describedColumns(RewritePlan $plan): ?array
    {
        if (array_filter($plan->resultColumns(), static fn (?ResultColumnOrigin $origin): bool => $origin !== null) === []) {
            return null;
        }
        $charset = mysqli_get_charset($this->native());
        $bytes = $charset === null ? 1 : (get_object_vars($charset)['max_length'] ?? 1);
        $columns = (new ResultColumns())->of($plan, $this->executor()->session()->registry(), is_int($bytes) ? max(1, $bytes) : 1);

        return array_filter($columns, static fn (?array $column): bool => $column !== null) === [] ? null : $columns;
    }

    /**
     * Answer the metadata to report for the columns of the result the connection holds unread, and forget it.
     *
     * Null means that ZTD describes none of them, or that the last statement left no result.
     *
     * @return list<array<string, int|string>|null>|null
     */
    public function takeResultColumns(): ?array
    {
        $columns = $this->resultColumns;
        $this->resultColumns = null;

        return $columns;
    }

    /**
     * Take the result of the last statement, as mysqli_store_result() or mysqli_use_result() does in the mode.
     *
     * A result whose columns ZTD describes reports the described metadata.
     */
    public function result(int $mode): mysqli_result|false
    {
        $columns = $this->takeResultColumns();
        if ($columns === null) {
            return $mode === MYSQLI_USE_RESULT ? mysqli_use_result($this->native()) : mysqli_store_result($this->native());
        }

        return new MysqliDescribedResult($this->native(), $mode, $columns);
    }

    /**
     * Reap an asynchronous query, applying a simulated write once its rows have arrived.
     *
     * @throws ZtdMysqliException When ZTD cannot apply what the write read back.
     */
    public function reapAsyncQuery(): mysqli_result|bool
    {
        $plan = $this->asyncPlan;
        $this->asyncPlan = null;
        $result = mysqli_reap_async_query($this->native());
        if ($plan === null) {
            return $result;
        }

        return $this->simulate($plan, $result);
    }

    /**
     * Decide what a statement sent over the text protocol comes to.
     *
     * Answers the rewrite plan when ZTD carries the statement out, the transaction statement when
     * it is one and runs natively, and null when ZTD is off and it runs natively as written.
     *
     * @throws ZtdMysqliException When ZTD cannot rewrite the statement.
     */
    public function plan(string $query): RewritePlan|TransactionStatement|null
    {
        if (!$this->executor()->session()->isEnabled()) {
            return null;
        }
        $transactionStatement = $this->executor()->transactionStatement($query);
        if ($transactionStatement !== null) {
            return $transactionStatement;
        }
        try {
            return $this->executor()->rewrite($query);
        } catch (DatabaseException $e) {
            throw new ZtdMysqliException($e->getMessage(), 0, $e);
        }
    }

    /**
     * Answer what a natively run statement came to, applying a transaction statement that succeeded.
     */
    public function passthrough(?TransactionStatement $transactionStatement, mysqli_result|bool $result): mysqli_result|bool
    {
        if ($transactionStatement !== null && $result !== false) {
            $this->executor()->session()->applyTransactionStatement($transactionStatement);
        }

        return $result;
    }

    /**
     * Apply the rows a simulated write read back to the session, and answer whether it succeeded.
     *
     * The rows are read in full and the result is freed, so nothing is left pending on the
     * native connection, just as after a native write.
     *
     * @throws ZtdMysqliException When the session refuses the write.
     */
    public function simulate(RewritePlan $plan, mysqli_result|bool $result): bool
    {
        if ($result === false) {
            return false;
        }
        $native = $result instanceof mysqli_result ? $result : false;
        $processed = (new MysqliResultProcessor())->process($this->executor(), $plan, $native, $this->native()->affected_rows);
        if ($native !== false) {
            $native->free();
        }
        $this->ztdAffectedRowCount = $processed->rowCount();

        return $processed->isSuccess();
    }

    /**
     * Synchronize native execution with shadow transaction state; the session reads the schema first.
     */
    public function beginTransaction(int $flags = 0, ?string $name = null): bool
    {
        $session = $this->executor()->session();
        $result = mysqli_begin_transaction($this->native(), $flags, $name);
        if ($result) {
            $session->beginTransaction();
        }

        return $result;
    }

    /**
     * Synchronize native execution with shadow transaction state.
     */
    public function commit(int $flags = 0, ?string $name = null): bool
    {
        $session = $this->executor()->session();
        $result = mysqli_commit($this->native(), $flags, $name);
        if ($result) {
            $session->commitTransaction();
        }

        return $result;
    }

    /**
     * Synchronize native execution with shadow transaction state.
     */
    public function rollBack(int $flags = 0, ?string $name = null): bool
    {
        $session = $this->executor()->session();
        $result = mysqli_rollback($this->native(), $flags, $name);
        if ($result) {
            $session->rollBackTransaction();
        }

        return $result;
    }

    /**
     * Synchronize native execution with shadow transaction state.
     */
    public function autocommit(bool $enable): bool
    {
        $session = $this->executor()->session();
        $result = mysqli_autocommit($this->native(), $enable);
        if ($result) {
            if ($enable) {
                $session->commitTransaction();
            } else {
                $session->beginTransaction();
            }
        }

        return $result;
    }

    /**
     * Synchronize native execution with shadow transaction state.
     */
    public function releaseSavepoint(string $name): bool
    {
        $session = $this->executor()->session();
        $result = mysqli_release_savepoint($this->native(), $name);
        if ($result) {
            $session->applyTransactionStatement(TransactionStatement::release($name));
        }

        return $result;
    }

    /**
     * Synchronize native execution with shadow transaction state.
     */
    public function savepoint(string $name): bool
    {
        $session = $this->executor()->session();
        $result = mysqli_savepoint($this->native(), $name);
        if ($result) {
            $session->applyTransactionStatement(TransactionStatement::savepoint($name));
        }

        return $result;
    }

    /**
     * Execute through the facade while retaining the simulated affected-row count.
     *
     * @param Closure(string): (mysqli_stmt|false) $prepare
     * @param Closure(mysqli_stmt): ?int $affectedRows
     *
     * @template TParameter
     * @param array<TParameter>|null $params
     */
    public function executeQuery(string $query, ?array $params, Closure $prepare, Closure $affectedRows): mysqli_result|bool
    {
        $stmt = $prepare($query);
        if ($stmt === false || !$stmt->execute($params)) {
            return false;
        }
        $this->ztdAffectedRowCount = $affectedRows($stmt);
        $result = $stmt->get_result();
        return $result === false ? true : $result;
    }

    /**
     * Get the affected row count from the last ZTD or regular operation.
     *
     * The affected_rows property is the one the server reported for the SQL ZTD ran,
     * which for a simulated write is the statement that read its rows back.
     */
    public function affectedRows(): int
    {
        if ($this->ztdAffectedRowCount !== null) {
            return $this->ztdAffectedRowCount;
        }

        return (int) $this->native()->affected_rows;
    }
}
