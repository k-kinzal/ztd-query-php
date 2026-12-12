<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Analysis;

use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Platform\MySql\Contract\AnalysisContext;
use SqlSemantics\Platform\MySql\Statement;
use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\TableDeclaration;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\TableDeclarations;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

/**
 * The analysis context of the relations a ZTD session holds.
 *
 * When the session knows any relation, the context is complete: a table or column the session does not hold
 * is reported as a name that resolves to nothing. A session that knows no relation yet
 * gives an open context, in which every name is taken to exist.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class SessionCatalog
{
    /**
     * Binds the session state the context describes.
     */
    public function __construct(
        private MySqlStatementAnalyzer $analyzer,
        private TableDefinitionRegistry $registry,
        private ShadowStore $shadowStore,
        private ViewDefinitionSet $views,
    ) {
    }

    /**
     * Answers whether the session knows any relation.
     */
    public function knowsRelations(): bool
    {
        return $this->shadowStore->getAll() !== []
            || $this->registry->hasAnyTables()
            || $this->registry->getAllRemoved() !== []
            || $this->views->hasAnyViews();
    }

    /**
     * Returns the context of the relations the session holds, or null when it knows none.
     *
     * The relations are declared in the current database, and also in each of the given databases.
     *
     * @param list<string> $databases
     */
    public function context(array $databases = []): ?AnalysisContext
    {
        if (!$this->knowsRelations()) {
            return null;
        }
        $declarations = new TableDeclarations(!$this->analyzer->semantics()->profile()->lexical->noBackslashEscapes);
        $tables = [];
        foreach ($this->registry->getAll() as $name => $definition) {
            $tables[strtolower($name)] ??= $declarations->fromDefinition($name, $definition);
        }
        foreach ($this->shadowStore->getAll() as $name => $rows) {
            $tables[strtolower($name)] ??= $declarations->fromColumns($name, ShadowRelations::rowColumns($rows));
        }
        $semantics = $this->analyzer->semantics();
        $context = $semantics->context(array_values($tables));
        foreach ($this->views->orderedDefinitions() as $name => $definition) {
            if (isset($tables[strtolower($name)])) {
                continue;
            }
            $tables[strtolower($name)] = $this->view($declarations, $name, $definition->query, $context);
            $context = $semantics->context(array_values($tables));
        }
        if ($databases === []) {
            return $context;
        }
        $declared = array_values($tables);
        foreach ($databases as $database) {
            foreach ($tables as $table) {
                $declared[] = self::inDatabase($table, $database);
            }
        }

        return $semantics->context($declared);
    }

    /**
     * Returns the databases that qualify a table the statement names and the session holds, when there is no
     * current database.
     *
     * The session's tables belong to no database then, as they did before SQL Semantics read the statements: a
     * table qualified with any database is the session's table of that name.
     *
     * @return list<string>
     */
    public function databasesOf(Statement $statement): array
    {
        if ($this->analyzer->database() !== null) {
            return [];
        }
        $databases = [];
        foreach ($statement->tableReferences() as $reference) {
            $database = $reference->name->schema;
            if ($database !== null && $reference->resolution === TableResolutionKind::Missing && $this->holds($reference->name->name)) {
                $databases[strtolower($database)] ??= $database;
            }
        }

        return array_values($databases);
    }

    /**
     * Answers whether the session holds a table or view of the name.
     */
    public function holds(string $name): bool
    {
        return $this->registry->has($name) || $this->shadowStore->has($name) || $this->views->has($name);
    }

    /**
     * Returns the declaration of a relation, named in the given database.
     */
    public static function inDatabase(TableDeclaration $table, string $database): TableDeclaration
    {
        return new TableDeclaration(
            new QualifiedName($database, $table->name->name),
            $table->kind,
            $table->columns,
            $table->complete,
            $table->span,
            $table->implicitColumns,
            $table->primaryKey,
            $table->uniqueConstraints,
            $table->foreignKeys,
            $table->checkConstraints,
            $table->querySpan,
        );
    }

    /**
     * Declares a view from the result of its query against the relations declared before it.
     */
    public function view(TableDeclarations $declarations, string $name, string $query, AnalysisContext $context): TableDeclaration
    {
        $shape = $this->analyzer->analyze($query, $context)?->shape();

        return $declarations->fromViewFields($name, $shape->fields ?? [], $shape->complete ?? false);
    }
}
