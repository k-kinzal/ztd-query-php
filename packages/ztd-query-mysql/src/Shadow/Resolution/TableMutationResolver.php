<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Shadow\Resolution;

use SqlSemantics\Platform\MySql\Contract\AnalysisContext;
use SqlSemantics\Platform\MySql\Statement;
use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\SchemaEffect;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\TableAlreadyExistsException;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\CastRenderer;
use ZtdQuery\Platform\MySql\Schema\Create\CheckConstraints;
use ZtdQuery\Platform\MySql\Schema\Create\DeclaredTable;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Table\Alter\AlterActions;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Table\Alter\AlteredChecks;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Table\Alter\AlteredTable;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Table\AlterTableMutation;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Table\DropTablesMutation;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Schema\ColumnDeclaration as ColumnType;
use ZtdQuery\Schema\ColumnTypeFamily;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\Mutation\Table\CreateTableAsSelectMutation;
use ZtdQuery\Shadow\Mutation\Table\CreateTableLikeMutation;
use ZtdQuery\Shadow\Mutation\Table\CreateTableMutation;
use ZtdQuery\Shadow\Mutation\Table\DropTableMutation;
use ZtdQuery\Shadow\Mutation\Table\TruncateMutation;

/**
 * Resolves the shadow mutation of CREATE TABLE, DROP TABLE, TRUNCATE TABLE and ALTER TABLE from their analysis.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class TableMutationResolver
{
    /**
     * Binds the registry, the analyzer and the renderer of casts.
     */
    public function __construct(
        private TableDefinitionRegistry $registry,
        private MySqlStatementAnalyzer $analyzer,
        private CastRenderer $castRenderer,
    ) {
    }

    /**
     * Resolves CREATE TABLE, CREATE TABLE ... LIKE and CREATE TABLE ... AS SELECT.
     *
     * A table needs a column; MySQL refuses one whose every column is invisible or that has none.
     *
     * @throws TableAlreadyExistsException When the table exists and the statement does not say IF NOT EXISTS.
     * @throws UnsupportedSqlException When CREATE TABLE ... AS SELECT also defines columns.
     * @throws UnknownSchemaException When the table LIKE copies does not exist.
     * @throws InvalidStatementException When the table would have no column, or two CHECK constraints share a name.
     */
    public function resolveCreateTable(Statement $statement, SchemaEffect $effect, string $sql): ShadowMutation
    {
        $lookup = new MutationTableLookup($this->registry);
        $tableName = $lookup->tableName($effect->target->name);
        if (!$effect->conditional && $this->registry->has($tableName)) {
            throw new TableAlreadyExistsException($sql, $tableName);
        }
        $create = $statement->tree()->find('create_table_stmt')[0] ?? null;
        $source = $create !== null && in_array('LIKE', array_map(static fn ($part): string => $part->name, $create->children), true)
            ? $statement->tableReferences()[0] ?? null
            : null;
        if ($source !== null) {
            $sourceName = $lookup->tableName($source->name->name);
            if (!$this->registry->has($sourceName)) {
                throw new UnknownSchemaException($sql, $sourceName, 'table');
            }
            return new CreateTableLikeMutation(
                $tableName,
                $sourceName,
                $this->registry,
                $effect->conditional,
                static fn (TableDefinition $source): TableDefinition => $source->withCheckConstraints(CheckConstraints::copied($source->checkConstraints, $tableName)),
            );
        }
        $declaration = $effect->declaration;
        $columns = array_map(static fn (ColumnDeclaration $column): string => $column->name, $declaration->columns ?? []);
        if ($declaration?->querySpan !== null) {
            if ($statement->tree()->find('table_element_list') !== []) {
                throw new UnsupportedSqlException($sql, 'CREATE TABLE ... AS SELECT with column definitions');
            }
            return new CreateTableAsSelectMutation($tableName, $columns, $this->registry, new ColumnType(ColumnTypeFamily::STRING, 'VARCHAR'), $effect->conditional);
        }
        if ($columns === []) {
            throw new InvalidStatementException($sql, 'no_visible_column', 'A table must have at least one visible column.', new DatabaseError('HY000', 4028, 'A table must have at least one visible column.'));
        }
        $definition = (new MySqlSchemaParser($this->analyzer))->fromStatement($statement);
        (new AlteredChecks(new CheckConstraints($this->analyzer)))->distinct($definition->checkConstraints ?? [], $sql);

        return new CreateTableMutation($tableName, $definition, $this->registry, $sql, $effect->conditional);
    }

    /**
     * Resolves DROP TABLE of one table or several.
     *
     * @param list<SchemaEffect> $effects
     * @throws UnknownSchemaException When a table does not exist and the statement does not say IF EXISTS.
     * @throws UnsupportedSqlException When a table was dropped earlier and the statement does not say IF EXISTS.
     */
    public function resolveDropTable(array $effects, string $sql): ShadowMutation
    {
        $lookup = new MutationTableLookup($this->registry);
        $drops = [];
        foreach ($effects as $effect) {
            $tableName = $lookup->tableName($effect->target->name);
            if (!$effect->conditional && $this->registry->isRemoved($tableName)) {
                throw new UnsupportedSqlException($sql, 'Table was removed from the virtual schema');
            }
            if (!$effect->conditional && !$this->registry->has($tableName)) {
                throw new UnknownSchemaException($sql, $tableName, 'table');
            }
            $drops[] = new DropTableMutation($tableName, $this->registry, $sql, $effect->conditional);
        }
        return count($drops) === 1 ? $drops[0] : new DropTablesMutation($drops);
    }

    /**
     * Resolves TRUNCATE TABLE.
     *
     * @throws UnsupportedSqlException When the statement names no table.
     */
    public function resolveTruncate(Statement $statement, string $sql): ShadowMutation
    {
        $table = $statement->tableReferences()[0] ?? null;
        if ($table === null) {
            throw new UnsupportedSqlException($sql, 'Cannot resolve table name');
        }
        $lookup = new MutationTableLookup($this->registry);
        $tableName = $lookup->tableName($table->name->name);
        $lookup->assertTableWasNotRemoved($sql, $tableName);
        return new TruncateMutation($tableName);
    }

    /**
     * Resolves ALTER TABLE: the table it leaves is the one SQL Semantics declares after applying the statement to
     * the session's tables.
     *
     * @throws UnknownSchemaException When the table does not exist.
     * @throws UnsupportedSqlException When the table was dropped, or an action is one ZTD does not simulate.
     * @throws InvalidStatementException When a CHECK constraint names a column the statement drops or renames, or
     *         two CHECK constraints share a name.
     */
    public function resolveAlterTable(Statement $statement, SchemaEffect $effect, AnalysisContext $context, string $sql): AlterTableMutation
    {
        $lookup = new MutationTableLookup($this->registry);
        $tableName = $lookup->tableName($effect->target->name);
        $lookup->assertTableWasNotRemoved($sql, $tableName);
        $before = $this->registry->get($tableName) ?? throw new UnknownSchemaException($sql, $tableName, 'table');
        (new AlterActions($this->analyzer->decoder()))->assertSupported($statement, $before, $sql);
        $targetName = $effect->renamedTo->name ?? $tableName;
        $altered = $this->analyzer->semantics()->apply($statement, $context)->catalog->resolve(new QualifiedName(null, $targetName))->declaration;
        $definition = $altered === null ? null : (new DeclaredTable())->definition($altered, $before->partitioning);
        if ($altered === null || $definition === null) {
            throw new UnsupportedSqlException($sql, 'ALTER TABLE would remove every column');
        }
        $checks = new AlteredChecks(new CheckConstraints($this->analyzer));
        $definition = $definition->withCheckConstraints($checks->distinct(CheckConstraints::renamedWithTable($checks->afterColumnChanges(
            $definition->checkConstraints,
            $before->columns,
            $effect->droppedColumns,
            $effect->renamedColumns,
            $sql,
        ), $tableName, $targetName), $sql));
        return new AlterTableMutation(
            $sql,
            $tableName,
            $targetName,
            $definition,
            $this->registry,
            (new AlteredTable($this->castRenderer))->select($effect, $altered, $definition, $tableName),
        );
    }
}
