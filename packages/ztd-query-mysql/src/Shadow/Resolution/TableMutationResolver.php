<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Shadow\Resolution;

use SqlSemantics\Platform\MySql\Contract\AnalysisContext;
use SqlSemantics\Platform\MySql\Statement;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\TableDeclaration;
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
     * The columns, keys and constraints the statement declares are checked before, by
     * {@see \ZtdQuery\Platform\MySql\Rewrite\Analysis\CreateTableChecks}, which leaves a table that exists to this.
     * MySQL opens the table LIKE copies before it checks that the table it creates does not exist, so a missing
     * source is reported first, whether or not the statement says IF NOT EXISTS. The table is a temporary table only
     * when the statement says TEMPORARY, also when it copies a temporary table.
     *
     * A temporary table may take the name of a table that is not temporary, which it hides until it is dropped, and
     * a table that is not temporary may take the name of a temporary table, which keeps hiding it. Only a table of the
     * same kind makes the name taken.
     *
     * @throws TableAlreadyExistsException When the table exists and the statement does not say IF NOT EXISTS.
     * @throws UnsupportedSqlException When CREATE TABLE ... AS SELECT also defines columns.
     * @throws UnknownSchemaException When the table LIKE copies does not exist.
     * @throws InvalidStatementException When two CHECK constraints of a table that does not exist share a name.
     */
    public function resolveCreateTable(Statement $statement, SchemaEffect $effect, string $sql): ShadowMutation
    {
        $lookup = new MutationTableLookup($this->registry);
        $tableName = $lookup->tableName($effect->target->name);
        $create = $statement->tree()->find('create_table_stmt')[0] ?? null;
        $source = $create !== null && in_array('LIKE', array_map(static fn ($part): string => $part->name, $create->children), true)
            ? $statement->tableReferences()[0] ?? null
            : null;
        $sourceName = $source === null ? null : $lookup->tableName($source->name->name);
        $temporary = $effect->declaration?->kind === RelationKind::TemporaryTable;
        if ($sourceName !== null && !$this->registry->has($sourceName)) {
            throw new UnknownSchemaException($sql, $sourceName, 'table');
        }
        if (!$effect->conditional && ($temporary ? $this->registry->isTemporary($tableName) : $this->registry->hasBaseTable($tableName))) {
            throw new TableAlreadyExistsException($sql, $tableName);
        }
        if ($sourceName !== null) {
            return new CreateTableLikeMutation(
                $tableName,
                $sourceName,
                $this->registry,
                $effect->conditional,
                static fn (TableDefinition $source): TableDefinition => $source->withCheckConstraints(CheckConstraints::copied($source->checkConstraints, $tableName)),
                $temporary,
            );
        }
        $declaration = $effect->declaration;
        $columns = array_map(static fn (ColumnDeclaration $column): string => $column->name, $declaration->columns ?? []);
        if ($declaration?->querySpan !== null) {
            if ($statement->tree()->find('table_element_list') !== []) {
                throw new UnsupportedSqlException($sql, 'CREATE TABLE ... AS SELECT with column definitions');
            }
            return new CreateTableAsSelectMutation($tableName, $columns, $this->registry, new ColumnType(ColumnTypeFamily::STRING, 'VARCHAR'), $effect->conditional, $temporary);
        }
        $definition = (new MySqlSchemaParser($this->analyzer))->fromStatement($statement);
        if (!$this->registry->has($tableName)) {
            (new AlteredChecks(new CheckConstraints($this->analyzer)))->distinct($definition->checkConstraints ?? [], $sql);
        }

        return new CreateTableMutation($tableName, $definition, $this->registry, $sql, $effect->conditional, $temporary);
    }

    /**
     * Resolves DROP TABLE of one table or several.
     *
     * DROP TEMPORARY TABLE drops only temporary tables: MySQL reports any other table as unknown (error 1051) and
     * drops nothing, or leaves it as it is when the statement says IF EXISTS. A table the session dropped is not
     * refused for that, since MySQL never drops a table that is not temporary for the statement.
     *
     * @throws UnknownSchemaException When a table does not exist, or is not temporary for DROP TEMPORARY TABLE, and
     *         the statement does not say IF EXISTS.
     * @throws UnsupportedSqlException When a table was dropped earlier and the statement does not say IF EXISTS.
     */
    public function resolveDropTable(Statement $statement, string $sql): ShadowMutation
    {
        $lookup = new MutationTableLookup($this->registry);
        $temporary = self::dropsTemporaryTables($statement);
        $drops = [];
        foreach ($statement->schemaEffects() as $effect) {
            $tableName = $lookup->tableName($effect->target->name);
            if (!$effect->conditional && !$temporary && $this->registry->isRemoved($tableName)) {
                throw new UnsupportedSqlException($sql, 'Table was removed from the virtual schema');
            }
            if (!$effect->conditional && !($temporary ? $this->registry->isTemporary($tableName) : $this->registry->has($tableName))) {
                throw new UnknownSchemaException($sql, $tableName, 'table');
            }
            $drops[] = new DropTableMutation($tableName, $this->registry, $sql, $effect->conditional, $temporary);
        }
        return count($drops) === 1 ? $drops[0] : new DropTablesMutation($drops);
    }

    /**
     * Reports whether a DROP TABLE says TEMPORARY, which drops only temporary tables.
     */
    public static function dropsTemporaryTables(Statement $statement): bool
    {
        foreach ($statement->tree()->find('opt_temporary') as $modifier) {
            if ($modifier->tokens() !== []) {
                return true;
            }
        }

        return false;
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
     * Returns the context without the tables a renamed table takes the name of.
     *
     * A temporary table and a table that is not temporary may share a name, so a table may be renamed to the name of
     * a table of the other kind. The context declares only the table the name reaches, and once the statement is
     * applied to it, the renamed table would share its name with that one.
     */
    public static function withoutOtherTablesOf(AnalysisContext $context, string $tableName, string $targetName): AnalysisContext
    {
        $catalog = $context->catalog;
        if (QualifiedName::equalPart($tableName, $targetName, $catalog->caseInsensitive)) {
            return $context;
        }
        $tables = array_values(array_filter(
            $catalog->tables,
            static fn (TableDeclaration $table): bool => !QualifiedName::equalPart($table->name->name, $targetName, $catalog->caseInsensitive),
        ));

        return new AnalysisContext($context->profile, new Catalog($tables, $catalog->searchPath, $catalog->caseInsensitive, $catalog->complete, $catalog->defaultSchema));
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
        $altered = $this->analyzer->semantics()->apply($statement, self::withoutOtherTablesOf($context, $tableName, $targetName))->catalog->resolve(new QualifiedName(null, $targetName))->declaration;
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
            (new AlteredTable($this->castRenderer))->select($effect, $altered, $definition, $tableName, $before),
        );
    }
}
