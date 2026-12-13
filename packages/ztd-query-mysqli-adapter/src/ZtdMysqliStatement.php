<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Mysqli;

use mysqli;
use mysqli_result;
use Override;
use ZtdQuery\Adapter\Mysqli\Native\MysqliStatementBindingBridge;
use ZtdQuery\Adapter\Mysqli\Session\MysqliRefusal;
use ZtdQuery\Adapter\Mysqli\Session\StatementExecution;
use ZtdQuery\QueryExecutor;

/**
 * mysqli_stmt that applies ZTD rewrite/simulation on prepare() and execute().
 *
 * The object is itself the prepared statement: it is prepared with the SQL ZTD
 * rewrites the statement to, so its properties (param_count, field_count, num_rows,
 * errno, ...) and every method it does not override are those of that statement.
 *
 * @visibility public
 * @example Execute a parameterized simulated insert
 *     $container = \Testcontainers\Testcontainers::run(\Container\MySqlRelease::fromEnvironment());
 *     $endpoint = $container->getData(\Container\Endpoint::class);
 *     $native = new \mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
 *     $native->set_charset('utf8mb4');
 *     $native->query('CREATE TABLE contacts (id INT PRIMARY KEY, name VARCHAR(100))');
 *     $ztd = \ZtdQuery\Adapter\Mysqli\ZtdMysqli::fromMysqli($native);
 *     $statement = $ztd->prepare('INSERT INTO contacts VALUES (?, ?)');
 *     $statement->execute([7, 'Alice']) // => true
 *     $statement->ztdAffectedRows() // => 1
 *     $ztd->query('SELECT name FROM contacts')->fetch_all(MYSQLI_ASSOC) // => [['name' => 'Alice']]
 *     $native->query('SELECT name FROM contacts')->fetch_all(MYSQLI_ASSOC) // => []
 *     $native->query('DROP TABLE contacts');
 *     $native->close();
 */
final class ZtdMysqliStatement extends MysqliStatementBindingBridge
{
    private StatementExecution $execution;

    private MysqliRefusal $refusal;

    /**
     * Initialize a statement on the connection, as mysqli::stmt_init() does, that runs against the session.
     *
     * Prepare it with prepare(), which prepares the SQL ZTD rewrites the statement to.
     */
    public function __construct(mysqli $mysql, QueryExecutor $executor)
    {
        parent::__construct($mysql);
        $this->execution = new StatementExecution($this, $executor, null, $mysql);
        $this->refusal = new MysqliRefusal($mysql);
    }

    /**
     * Get affected rows for ZTD results.
     *
     * The affected_rows property is the one the server reported for the SQL ZTD ran,
     * which for a simulated write is the statement that read its rows back.
     *
     * @return int The number of affected rows from ZTD processing, or from the statement.
     */
    public function ztdAffectedRows(): int
    {
        return $this->execution->affectedRows();
    }

    /**
     * Execute the statement, applying ZTD simulation as needed.
     *
     * @param array<mixed, mixed>|null $params Optional parameters to bind (PHP 8.1+).
     * A statement ZTD refuses with a MySQL error fails as MySQL fails it, in the mysqli_report() mode.
     *
     * @throws ZtdMysqliException When ZTD refuses the statement with no MySQL error.
     */
    #[Override]
    public function execute(?array $params = null): bool
    {
        try {
            return $this->execution->execute($params);
        } catch (ZtdMysqliException $refusal) {
            return $this->refusal->fail($refusal, 'real_query');
        }
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function get_result(): mysqli_result|false
    {
        return $this->execution->getResult();
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function fetch(): ?bool
    {
        return $this->execution->fetch();
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function reset(): bool
    {
        return $this->execution->reset();
    }

    /**
     * {@inheritDoc}
     *
     * The statement is prepared with the SQL ZTD rewrites it to.
     *
     * A statement ZTD refuses with a MySQL error fails as MySQL fails it, in the mysqli_report() mode.
     *
     * @throws ZtdMysqliException When ZTD refuses the statement with no MySQL error.
     */
    #[Override]
    public function prepare(string $query): bool
    {
        try {
            return $this->execution->prepare($query);
        } catch (ZtdMysqliException $refusal) {
            return $this->refusal->fail($refusal, 'real_query');
        }
    }
}
