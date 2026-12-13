<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Pdo\Session;

use Closure;
use PDO;
use PDOException;
use PDOStatement;
use ZtdQuery\Adapter\Pdo\Driver\PdoConnection;
use ZtdQuery\Adapter\Pdo\ZtdPdoException;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\QueryExecutor;

/**
 * Reports the failures of a connection's operations as PDO reports the database's errors.
 *
 * A failure is recorded for errorCode() and errorInfo(), and raised as the connection's error mode says: an
 * exception in ERRMODE_EXCEPTION, a warning in ERRMODE_WARNING, nothing in ERRMODE_SILENT, the operation
 * answering false. A refusal ZTD makes in the database's place is reported with what the database reports
 * for the statement. A failure the driver raised itself was already raised in the error mode, and is only
 * recorded, unless it stands for a refusal ZTD made the database raise, which is reported in its place.
 * A refusal ZTD makes in words of its own, such as SQL it cannot simulate, is no error of the database, and
 * is raised as a ZtdPdoException whatever the error mode.
 *
 * Reading an attribute of a PDO connection clears its error, so the connection's error mode is read only
 * once its error is no longer needed.
 *
 * @visibility ZtdQuery\Adapter\Pdo
 */
final class ErrorReporting
{
    private readonly string $driver;

    /**
     * @var array{0: string, 1: int|null, 2: string|null}|null What the connection last failed with in silently(),
     *     which restoring the error mode clears off the connection
     */
    private ?array $silenced = null;

    /**
     * Reads the driver of the connection the failures are reported for.
     */
    public function __construct(private readonly PDO $pdo, private readonly QueryExecutor $executor)
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $this->driver = is_string($driver) ? $driver : '';
    }

    /**
     * Reports a failure ZTD passed on: a refusal, or an error of the database ZTD ran into.
     *
     * @param DatabaseException $failure What ZTD passed on
     * @param ErrorState $state Where the failure is recorded
     * @param string $statement The statement, as the application wrote it
     * @param string $function The method PDO names in a warning, such as `PDO::exec()`
     *
     * @return false What the operation answers when the error mode raises no exception
     *
     * @throws ZtdPdoException When the error mode is ERRMODE_EXCEPTION, or ZTD refused the statement in words of its own
     */
    public function refused(DatabaseException $failure, ErrorState $state, string $statement, string $function): bool
    {
        $error = $failure->databaseError();
        if ($error !== null) {
            return $this->raise(PdoError::of($error, $this->driver, $statement, $failure), $state, $function);
        }
        $cause = $failure->getPrevious();
        while ($cause !== null && !$cause instanceof PDOException) {
            $cause = $cause->getPrevious();
        }
        if (!$cause instanceof PDOException) {
            throw new ZtdPdoException($failure->getMessage(), 0, $failure);
        }
        $reported = PdoError::fromException($cause);

        return $this->raise($this->standsFor($reported, $statement) ?? new PdoError($reported->info, $reported->message, $failure), $state, $function);
    }

    /**
     * Records a failure the driver reported by answering false, after raising it in the error mode itself.
     *
     * @param PDO|PDOStatement $source The connection or statement of the driver that failed
     * @param ErrorState $state Where the failure is recorded
     * @param string $statement The statement, as the application wrote it
     *
     * @return false What the operation answers
     */
    public function returned(PDO|PDOStatement $source, ErrorState $state, string $statement): bool
    {
        $known = PdoError::reportedBy($source);
        if ($known === null) {
            $state->delegate();

            return false;
        }
        $reported = PdoError::fromInfo($known);
        $state->fail(($this->standsFor($reported, $statement) ?? $reported)->info);

        return false;
    }

    /**
     * Prepares a statement ZTD refuses the way the driver prepares it, so that the refusal is reported when the
     * statement runs, where the driver itself would report an error in it.
     *
     * MySQL's emulated prepares and PostgreSQL's prepares, which pdo_pgsql defers to the first execution, send
     * nothing to the server before the statement runs, so the server finds what is wrong with it only then;
     * SQLite and MySQL's server-side prepares find it at once.
     *
     * @template TOption
     * @param string $query The statement, as the application wrote it
     * @param array<TOption> $options The driver options the application prepares it with
     *
     * @return PDOStatement|null The driver's statement, or null when the driver would find the error at once
     */
    public function deferred(string $query, array $options): ?PDOStatement
    {
        $defers = match ($this->driver) {
            'pgsql' => true,
            'mysql' => (bool) ($options[PDO::ATTR_EMULATE_PREPARES] ?? PdoConnection::emulatesPrepares($this->pdo)),
            default => false,
        };
        if (!$defers) {
            return null;
        }
        $pdo = $this->pdo;
        $statement = $this->silently(static fn (): PDOStatement|false => $pdo->prepare($query, $options));

        return $statement === false ? null : $statement;
    }

    /**
     * Runs an operation of the driver without letting the driver raise what it fails with, so that the failure
     * is raised under the method the application called, as raised() does.
     *
     * Setting the error mode back clears the connection's error, so what the connection failed with is kept
     * here for raised() to read.
     *
     * @template TResult
     * @param Closure(): TResult $operation The operation
     * @param-immediately-invoked-callable $operation
     *
     * @return TResult What the operation answers
     */
    public function silently(Closure $operation)
    {
        $mode = $this->pdo->getAttribute(PDO::ATTR_ERRMODE);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        try {
            return $operation();
        } finally {
            $this->silenced = PdoError::reportedBy($this->pdo);
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, $mode);
        }
    }

    /**
     * Records a failure the driver answered false for in silently(), and raises it as the connection's error
     * mode says, under the method the application called.
     *
     * @param PDO|PDOStatement $source The connection or statement of the driver that failed
     * @param ErrorState $state Where the failure is recorded
     * @param string $statement The statement, as the application wrote it
     * @param string $function The method PDO names in a warning
     *
     * @return false What the operation answers
     *
     * @throws ZtdPdoException When the error mode is ERRMODE_EXCEPTION.
     */
    public function raised(PDO|PDOStatement $source, ErrorState $state, string $statement, string $function): bool
    {
        $known = $source === $this->pdo ? $this->silenced : PdoError::reportedBy($source);
        if ($known === null) {
            $state->delegate();

            return false;
        }
        $reported = PdoError::fromInfo($known);

        return $this->raise($this->standsFor($reported, $statement) ?? $reported, $state, $function);
    }

    /**
     * Runs statements on the connection in the application's place and records what they fail with.
     *
     * In ERRMODE_WARNING the statements do not warn themselves; their failure is warned about once, under the
     * method the application called, as the driver warns about it. In the other modes the driver raises it.
     *
     * @template TResult
     * @param Closure(): (TResult|false) $operation The statements
     * @param-immediately-invoked-callable $operation
     * @param ErrorState $state Where a failure is recorded
     * @param string $statement The statement, as the application wrote it
     * @param string $function The method PDO names in a warning
     *
     * @return TResult|false What the statements answer, or false when they fail
     */
    public function ran(Closure $operation, ErrorState $state, string $statement, string $function)
    {
        if ($this->pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_WARNING) {
            $result = $operation();

            return $result === false ? $this->returned($this->pdo, $state, $statement) : $result;
        }
        $result = $this->silently($operation);

        return $result === false ? $this->raised($this->pdo, $state, $statement, $function) : $result;
    }

    /**
     * Records a failure the driver answered false for on the connection in silently(), as raised() does.
     *
     * @param ErrorState $state Where the failure is recorded
     * @param string $statement The statement, as the application wrote it
     * @param string $function The method PDO names in a warning
     *
     * @return false What the operation answers
     *
     * @throws ZtdPdoException When the error mode is ERRMODE_EXCEPTION.
     */
    public function raisedOnConnection(ErrorState $state, string $statement, string $function): bool
    {
        return $this->raised($this->pdo, $state, $statement, $function);
    }

    /**
     * Answers the refusal a failure of the database stands for, when ZTD made the database raise it.
     *
     * @param PdoError $reported The failure, as the driver reported it
     * @param string $statement The statement, as the application wrote it
     *
     * @return PdoError|null The refusal, or null when the failure is the database's own
     */
    public function standsFor(PdoError $reported, string $statement): ?PdoError
    {
        $message = $reported->info[2];
        $refusal = $message === null ? null : $this->executor->raisedRefusal($message);

        return $refusal === null ? null : PdoError::of($refusal, $this->driver, $statement, $reported->cause);
    }

    /**
     * Records an error and raises it as the connection's error mode says.
     *
     * @param PdoError $error The error
     * @param ErrorState $state Where the error is recorded
     * @param string $function The method PDO names in a warning
     *
     * @return false What the operation answers when no exception is raised
     *
     * @throws ZtdPdoException In ERRMODE_EXCEPTION
     */
    public function raise(PdoError $error, ErrorState $state, string $function): bool
    {
        $state->fail($error->info);
        $mode = $this->pdo->getAttribute(PDO::ATTR_ERRMODE);
        $error->raise(is_int($mode) ? $mode : PDO::ERRMODE_EXCEPTION, $function);

        return false;
    }
}
