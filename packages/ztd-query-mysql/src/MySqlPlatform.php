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
 * reads them: with the grammar of its version, under its session `sql_mode`, and with its current database as the
 * one unqualified table names belong to, all read when the schema is reflected.
 * @visibility public
 * @example Inject database semantics without creating a session
 *     $platform = new \ZtdQuery\Platform\MySql\MySqlPlatform();
 *     $platform instanceof \ZtdQuery\Platform // => true
 */
final class MySqlPlatform implements Platform
{
    private ?MySqlStatementAnalyzer $analyzer = null;

    /**
     * {@inheritDoc}
     */
    public function reflectSchema(ConnectionInterface $connection): TableDefinitionRegistry
    {
        $session = MySqlServerSession::of($connection);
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
        return new MySqlRewriter($store, $registry, $views, $this->analyzer);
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
