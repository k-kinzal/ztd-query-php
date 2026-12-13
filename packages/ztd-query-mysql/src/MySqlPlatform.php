<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql;

use SqlSemantics\Platform\MySql\Mode;
use ZtdQuery\Connection\ConnectionInterface;
use ZtdQuery\Platform;
use ZtdQuery\Platform\CopySupport;
use ZtdQuery\Platform\MySql\Connection\MySqlServerSession;
use ZtdQuery\Platform\MySql\Connection\Result\MySqlResultColumnTypeResolver;
use ZtdQuery\Platform\MySql\Rewrite\MySqlRewriter;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaReflector;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\ParameterBindingCompiler;
use ZtdQuery\Platform\ResultColumnTypeResolver;
use ZtdQuery\Rewrite\SqlRewriter;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Database semantics for MySQL.
 *
 * Inject this platform into a QueryExecutor or a driver adapter. Each executor owns
 * its session state and receives an independent rewrite pipeline. Statements are read as the connected server
 * reads them: with the grammar of its version and under its session `sql_mode`, both read when the schema is
 * reflected, and with its current database as the one unqualified table names belong to. The session keeps the
 * tables of each database apart and follows the current database when `USE` or the client switches it.
 * @visibility public
 * @example Inject database semantics without creating a session
 *     $platform = new \ZtdQuery\Platform\MySql\MySqlPlatform();
 *     $platform instanceof \ZtdQuery\Platform // => true
 */
final class MySqlPlatform implements Platform
{
    private ?MySqlStatementAnalyzer $analyzer = null;

    private ?ConnectionInterface $connection = null;

    private ?MySqlRewriter $rewriter = null;

    /**
     * {@inheritDoc}
     */
    public function reflectSchema(ConnectionInterface $connection): TableDefinitionRegistry
    {
        $session = MySqlServerSession::of($connection);
        $this->connection = $connection;
        $this->analyzer = new MySqlStatementAnalyzer($session->version, Mode::fromString($session->sqlMode), $session->database, $session->sqlMode);
        $schemaParser = new MySqlSchemaParser($this->analyzer);
        $registry = new TableDefinitionRegistry();
        foreach ((new MySqlSchemaReflector($connection, $this->analyzer))->reflectAll() as $tableName => $createSql) {
            $definition = $schemaParser->parse($createSql);
            if ($definition !== null) {
                $registry->register($tableName, $definition);
            }
        }
        return $registry;
    }

    /**
     * {@inheritDoc}
     */
    public function reflectViews(ConnectionInterface $connection): ViewDefinitionSet
    {
        $views = new ViewDefinitionSet();
        foreach ((new MySqlSchemaReflector($connection, $this->analyzer))->reflectViews() as $viewName => $definition) {
            $views->register($viewName, $definition);
        }
        return $views;
    }

    /**
     * {@inheritDoc}
     */
    public function createRewriter(ShadowStore $store, TableDefinitionRegistry $registry, ViewDefinitionSet $views): SqlRewriter
    {
        $reflector = $this->connection === null ? null : new MySqlSchemaReflector($this->connection, $this->analyzer);

        return $this->rewriter = new MySqlRewriter($store, $registry, $views, $this->analyzer, null, $reflector);
    }

    /**
     * Records that the client may have switched the session's current database outside SQL, as
     * `mysqli::select_db()` and `mysqli::change_user()` do.
     *
     * The session asks the server for its current database before it reads the next statement, and from then on
     * reads and writes the tables of that database. A `USE` statement the session runs needs no call.
     *
     * @example Record a switch before any session exists
     *     (new \ZtdQuery\Platform\MySql\MySqlPlatform())->currentDatabaseChanged() // => null
     */
    public function currentDatabaseChanged(): void
    {
        $this->rewriter?->currentDatabaseChanged();
    }

    /**
     * {@inheritDoc}
     */
    public function copySupport(): ?CopySupport
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function parameterBindingCompiler(): ?ParameterBindingCompiler
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function resultColumnTypeResolver(): ResultColumnTypeResolver
    {
        return new MySqlResultColumnTypeResolver();
    }
}
