<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Mysqli;

use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use mysqli_stmt;
use mysqli_warning;
use Override;
use ReflectionClass;
use ReturnTypeWillChange;
use SensitiveParameter;
use ZtdQuery\Adapter\Mysqli\Session\ConnectionExecution;
use ZtdQuery\Adapter\Mysqli\Session\LastInsertId;
use ZtdQuery\Adapter\Mysqli\Session\MultiQueryExecution;
use ZtdQuery\Adapter\Mysqli\Session\MysqliRefusal;
use ZtdQuery\Config\ZtdConfig;
use ZtdQuery\Platform;

/**
 * mysqli connection that enforces ZTD behavior for reads and writes.
 *
 * Constructed with connection arguments, or connected with real_connect(), the object is
 * itself the connection: its properties (errno, sqlstate, field_count, server_info, ...)
 * are the native ones and mysqli_poll() polls it. fromMysqli() wraps a connection that
 * already exists instead; that wrapper is not connected itself, so it runs every statement
 * on the wrapped connection, whose properties are read on that connection.
 *
 * Supports optional Platform injection. If no platform is provided,
 * MySqlPlatform is used by default (mysqli is MySQL-only).
 *
 * @visibility public
 * @example Simulate writes without changing the native table
 *     $container = \Testcontainers\Testcontainers::run(\Container\MySqlRelease::fromEnvironment());
 *     $endpoint = $container->getData(\Container\Endpoint::class);
 *     $native = new \mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
 *     $native->set_charset('utf8mb4');
 *     $native->query('CREATE TABLE accounts (id INT PRIMARY KEY, balance INT)');
 *     $native->query('INSERT INTO accounts VALUES (1, 10)');
 *     $ztd = \ZtdQuery\Adapter\Mysqli\ZtdMysqli::fromMysqli($native);
 *     $ztd->query('INSERT INTO accounts VALUES (2, 20)');
 *     $ztd->lastAffectedRows() // => 1
 *     $ztd->query('SELECT id FROM accounts')->fetch_all(MYSQLI_ASSOC) // => [['id' => '2']]
 *     $native->query('SELECT id FROM accounts')->fetch_all(MYSQLI_ASSOC) // => [['id' => '1']]
 *     $native->query('DROP TABLE accounts');
 *     $native->close();
 */
class ZtdMysqli extends mysqli
{
    private ConnectionExecution $execution;

    private MultiQueryExecution $multiQuery;

    /**
     * Configure a new ZTD-enabled mysqli wrapper.
     *
     * If $platform is provided, its database semantics are used by the core executor.
     * If $platform is null, MySqlPlatform is used by default.
     *
     * The object is itself the connection. Without any connection argument it is only
     * initialized, as new mysqli() and mysqli_init() leave it: set options() and connect
     * it with real_connect(). The schema is then read the first time ZTD is used; with connection
     * arguments it is read when the connection is made.
     */
    public function __construct(
        ?string $hostname = null,
        ?string $username = null,
        ?string $password = null,
        ?string $database = null,
        ?int $port = null,
        ?string $socket = null,
        ?ZtdConfig $config = null,
        ?Platform $platform = null
    ) {
        $initialized = [$hostname, $username, $password, $database, $port, $socket] === [null, null, null, null, null, null];
        parent::__construct(...($initialized ? [] : [$hostname, $username, $password, $database, $port, $socket]));
        $this->execution = new ConnectionExecution($this, $config, $platform, true);
        $this->multiQuery = new MultiQueryExecution($this->execution);
        if (!$initialized && $this->connect_errno === 0) {
            $this->execution->executor();
        }
    }

    /**
     * Create a ZtdMysqli wrapper around an existing mysqli instance.
     *
     * This allows reusing an existing mysqli connection instead of creating a new one.
     * The wrapped mysqli instance will be used for all database operations.
     *
     * If $platform is provided, its database semantics are used by the core executor.
     * If $platform is null, MySqlPlatform is used by default.
     */
    public static function fromMysqli(mysqli $mysqli, ?ZtdConfig $config = null, ?Platform $platform = null): self
    {
        /**
         * @var self $instance
         */
        $instance = (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $instance->execution = new ConnectionExecution($mysqli, $config, $platform);
        $instance->multiQuery = new MultiQueryExecution($instance->execution);
        $instance->execution->executor();

        return $instance;
    }

    /**
     * Enable ZTD mode for this connection.
     *
     * The session follows a current database the connection switched to while ZTD was disabled.
     */
    public function enableZtd(): void
    {
        $this->execution->executor()->session()->enable();
        $this->execution->currentDatabaseChanged();
    }

    /**
     * Disable ZTD mode for this connection.
     */
    public function disableZtd(): void
    {
        $this->execution->executor()->session()->disable();
    }

    /**
     * Check whether ZTD mode is enabled.
     */
    public function isZtdEnabled(): bool
    {
        return $this->execution->executor()->session()->isEnabled();
    }

    /**
     * Get the affected row count from the last ZTD or regular operation.
     *
     * The affected_rows property is the one the server reported for the SQL ZTD ran,
     * which for a simulated write is the statement that read its rows back.
     * A later statement reports its own count.
     *
     * @phpstan-impure
     */
    public function lastAffectedRows(): int
    {
        return $this->execution->affectedRows();
    }

    /**
     * Get the key the last simulated insert generated, as LAST_INSERT_ID() answers it.
     *
     * The first AUTO_INCREMENT value the last simulated insert that generated one was given, or 0 when none has; a
     * key the statement gave itself does not count, and a later statement that generates none leaves it as it was.
     * This is the SQL function's rule, not that of mysqli_insert_id() (PDO::lastInsertId() on MySQL), which also
     * reports a key the statement gave itself and 0 after an UPDATE.
     * The insert_id property is the one the server reported for the SQL ZTD ran, which for a simulated write is
     * the statement that read its rows back.
     */
    public function lastInsertId(): int
    {
        return LastInsertId::of($this->execution->native());
    }

    /**
     * {@inheritDoc}
     *
     * A statement ZTD refuses with a MySQL error fails as MySQL fails it, in the mysqli_report() mode.
     *
     * @throws ZtdMysqliException When ZTD refuses the statement with no MySQL error.
     * @throws mysqli_sql_exception When native execution fails.
     */
    #[Override]
    public function prepare(string $query): mysqli_stmt|false
    {
        if (!$this->isZtdEnabled()) {
            return mysqli_prepare($this->execution->native(), $query);
        }
        $statement = new ZtdMysqliStatement($this->execution->native(), $this->execution->executor());

        return $statement->prepare($query) ? $statement : false;
    }

    /**
     * {@inheritDoc}
     *
     * A statement ZTD refuses with a MySQL error fails as MySQL fails it, in the mysqli_report() mode.
     *
     * @throws ZtdMysqliException When ZTD refuses the statement with no MySQL error.
     * @throws mysqli_sql_exception When native execution fails.
     */
    #[Override]
    public function query(string $query, int $resultMode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        $this->multiQuery->stop();
        try {
            return $this->execution->query($query, $resultMode);
        } catch (ZtdMysqliException $refusal) {
            return (new MysqliRefusal($this->execution->native()))->fail($refusal, 'query');
        }
    }

    /**
     * {@inheritDoc}
     *
     * A statement ZTD refuses with a MySQL error fails as MySQL fails it, in the mysqli_report() mode.
     *
     * @throws ZtdMysqliException When ZTD refuses the statement with no MySQL error.
     * @throws mysqli_sql_exception When native execution fails.
     */
    #[Override]
    public function real_query(string $query): bool
    {
        try {
            return $this->execution->realQuery($query);
        } catch (ZtdMysqliException $refusal) {
            return (new MysqliRefusal($this->execution->native()))->fail($refusal, 'real_query');
        }
    }

    /**
     * {@inheritDoc}
     *
     * The statements run one at a time: the first now, and each of the rest when
     * next_result() moves to it, so each is rewritten with the writes of the ones
     * before it applied. Take a read's result with store_result() or use_result().
     *
     * @throws ZtdMysqliException When ZTD-specific exception occurs (wraps DatabaseException).
     * @throws mysqli_sql_exception When native execution fails.
     */
    #[Override]
    public function multi_query(string $query): bool
    {
        $this->execution->reads()->takeResultColumns();

        return $this->multiQuery->multiQuery($query);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function begin_transaction(int $flags = 0, ?string $name = null): bool
    {
        return $this->execution->beginTransaction($flags, $name);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function commit(int $flags = 0, ?string $name = null): bool
    {
        return $this->execution->commit($flags, $name);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function rollback(int $flags = 0, ?string $name = null): bool
    {
        return $this->execution->rollBack($flags, $name);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function autocommit(bool $enable): bool
    {
        return $this->execution->autocommit($enable);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    #[ReturnTypeWillChange]
    public function close()
    {
        mysqli_close($this->execution->native());
        return true;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function select_db(string $database): bool
    {
        $selected = mysqli_select_db($this->execution->native(), $database);
        $this->execution->currentDatabaseChanged();

        return $selected;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function set_charset(string $charset): bool
    {
        return mysqli_set_charset($this->execution->native(), $charset);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function real_escape_string(string $string): string
    {
        return mysqli_real_escape_string($this->execution->native(), $string);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function escape_string(string $string): string
    {
        return mysqli_escape_string($this->execution->native(), $string);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function ping(): bool
    {
        $link = $this->execution->native();

        return $link === $this ? parent::ping() : $link->ping();
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function character_set_name(): string
    {
        return mysqli_character_set_name($this->execution->native());
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function change_user(string $username, #[SensitiveParameter] string $password, ?string $database): bool
    {
        $changed = mysqli_change_user($this->execution->native(), $username, $password, $database);
        $this->execution->currentDatabaseChanged();

        return $changed;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function connect(
        ?string $hostname = null,
        ?string $username = null,
        #[SensitiveParameter] ?string $password = null,
        ?string $database = null,
        ?int $port = null,
        ?string $socket = null
    ): bool {
        return mysqli_real_connect($this->execution->native(), $hostname, $username, $password, $database, $port, $socket);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    #[ReturnTypeWillChange]
    public function debug(string $options)
    {
        mysqli_debug($options);
        return true;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function dump_debug_info(): bool
    {
        return mysqli_dump_debug_info($this->execution->native());
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function get_charset(): ?object
    {
        return $this->execution->charset();
    }

    /**
     * {@inheritDoc}
     *
     * @deprecated 8.1
     */
    #[Override]
    public function get_client_info(): string
    {
        return mysqli_get_client_info();
    }

    /**
     * {@inheritDoc}
     *
     * @return array<string, mixed>
     */
    #[Override]
    public function get_connection_stats(): array
    {
        return mysqli_get_connection_stats($this->execution->native());
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function get_server_info(): string
    {
        return mysqli_get_server_info($this->execution->native());
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function get_warnings(): mysqli_warning|false
    {
        return mysqli_get_warnings($this->execution->native());
    }

    /**
     * {@inheritDoc}
     *
     * @deprecated 8.1
     */
    #[Override]
    public function init(): ?bool
    {
        $link = $this->execution->native();
        if ($link === $this) {
            parent::init();
        } else {
            $link->init();
        }

        return true;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function kill(int $process_id): bool
    {
        $link = $this->execution->native();

        return $link === $this ? parent::kill($process_id) : $link->kill($process_id);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function more_results(): bool
    {
        return $this->multiQuery->moreResults();
    }

    /**
     * {@inheritDoc}
     *
     * @throws ZtdMysqliException When ZTD-specific exception occurs (wraps DatabaseException).
     * @throws mysqli_sql_exception When native execution fails.
     */
    #[Override]
    public function next_result(): bool
    {
        return $this->multiQuery->nextResult();
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function options(int $option, mixed $value): bool
    {
        return mysqli_options($this->execution->native(), $option, $value);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function real_connect(
        ?string $hostname = null,
        ?string $username = null,
        #[SensitiveParameter] ?string $password = null,
        ?string $database = null,
        ?int $port = null,
        ?string $socket = null,
        int $flags = 0
    ): bool {
        return mysqli_real_connect($this->execution->native(), $hostname, $username, $password, $database, $port, $socket, $flags);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function reap_async_query(): mysqli_result|bool
    {
        return $this->execution->reapAsyncQuery();
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function refresh(int $flags): bool
    {
        $link = $this->execution->native();

        return $link === $this ? parent::refresh($flags) : $link->refresh($flags);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function release_savepoint(string $name): bool
    {
        return $this->execution->releaseSavepoint($name);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function savepoint(string $name): bool
    {
        return $this->execution->savepoint($name);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    #[ReturnTypeWillChange]
    public function ssl_set(
        ?string $key,
        ?string $certificate,
        ?string $ca_certificate,
        ?string $ca_path,
        ?string $cipher_algos
    ) {
        mysqli_ssl_set($this->execution->native(), $key, $certificate, $ca_certificate, $ca_path, $cipher_algos);
        return true;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function stat(): string|false
    {
        return mysqli_stat($this->execution->native());
    }

    /**
     * {@inheritDoc}
     *
     * The statement applies ZTD to the SQL its prepare() is given.
     */
    #[Override]
    public function stmt_init(): mysqli_stmt
    {
        return new ZtdMysqliStatement($this->execution->native(), $this->execution->executor());
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function store_result(int $mode = 0): mysqli_result|false
    {
        unset($mode);
        return $this->execution->reads()->result(MYSQLI_STORE_RESULT);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function thread_safe(): bool
    {
        return mysqli_thread_safe();
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function use_result(): mysqli_result|false
    {
        return $this->execution->reads()->result(MYSQLI_USE_RESULT);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function set_opt(int $option, mixed $value): bool
    {
        return mysqli_options($this->execution->native(), $option, $value);
    }

    /**
     * {@inheritDoc}
     *
     * A ZtdMysqli in the arrays is polled through the native connection it wraps, and
     * is answered in place of that connection. Only a call that reaches this method
     * does so: mysqli_poll() and mysqli::poll() poll the proxies themselves.
     *
     * @param array<mixed, mixed>|null $read
     * @param array<mixed, mixed>|null $error
     * @param array<mixed, mixed> $reject
     * @param-out mixed $read
     * @param-out mixed $error
     * @param-out mixed $reject
     */
    #[Override]
    public static function poll(?array &$read, ?array &$error, array &$reject, int $seconds, int $microseconds = 0): int|false
    {
        return (new Native\MysqliPoll(static fn (mysqli $link): mysqli => $link instanceof self ? $link->execution->native() : $link))->poll($read, $error, $reject, $seconds, $microseconds);
    }

    /**
     * {@inheritDoc}
     *
     * @param array<mixed, mixed>|null $params
     * @throws ZtdMysqliException When ZTD-specific exception occurs (wraps DatabaseException).
     * @throws mysqli_sql_exception When native execution fails.
     */
    public function execute_query(string $query, ?array $params = null): mysqli_result|bool
    {
        return $this->execution->executeQuery(
            $query,
            $params,
            fn (string $sql): mysqli_stmt|false => $this->prepare($sql),
            static fn (mysqli_stmt $statement): ?int => $statement instanceof ZtdMysqliStatement ? $statement->ztdAffectedRows() : null,
        );
    }
}
