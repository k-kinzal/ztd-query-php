<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Shadow\Resolution;

use SqlSemantics\Binding\TableReference;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\Row\DeleteMutation;
use ZtdQuery\Shadow\Mutation\Row\MultiDeleteMutation;
use ZtdQuery\Shadow\Mutation\Row\MultiTableMutationTarget;
use ZtdQuery\Shadow\Mutation\Row\MultiUpdateMutation;
use ZtdQuery\Shadow\Mutation\Row\UpdateConflictAction;
use ZtdQuery\Shadow\Mutation\Row\UpdateMutation;
use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\ShadowTableState;

/**
 * Resolves the shadow mutation of an UPDATE or DELETE, on one table or on several.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class RowMutationResolver
{
    /**
     * Binds the registry of table definitions and the shadow store.
     */
    public function __construct(
        private TableDefinitionRegistry $registry,
        private ShadowStore $shadowStore
    ) {
    }

    /**
     * Resolves an UPDATE of the given tables; more than one makes a multi-table update.
     *
     * Every row is checked against the constraints its table declares as it is written. With `IGNORE`, a row
     * that would repeat a key is left as it was instead of refusing the statement.
     *
     * @param list<TableReference> $targets
     * @throws UnknownSchemaException
     * @throws UnsupportedSqlException
     */
    public function resolveUpdate(array $targets, string $sql, bool $ignore = false): ShadowMutation
    {
        $targets = self::distinct($targets);
        $onConflict = $ignore ? UpdateConflictAction::IgnoreDuplicates : UpdateConflictAction::Abort;
        if (count($targets) === 1) {
            $tableName = $this->target($targets[0], $sql);
            $definition = $this->registry->get($tableName);
            return new UpdateMutation($tableName, $definition->primaryKeys ?? [], $definition, $sql, true, $onConflict);
        }
        return new MultiUpdateMutation($this->multiTableTargets($targets, $sql), $sql, $onConflict);
    }

    /**
     * Resolves a DELETE from the given tables; more than one makes a multi-table delete.
     *
     * @param list<TableReference> $targets
     * @throws UnknownSchemaException
     * @throws UnsupportedSqlException
     */
    public function resolveDelete(array $targets, string $sql): ShadowMutation
    {
        $targets = self::distinct($targets);
        if (count($targets) === 1) {
            $tableName = $this->target($targets[0], $sql);
            return new DeleteMutation($tableName, $this->registry->get($tableName)->primaryKeys ?? []);
        }
        return new MultiDeleteMutation($this->multiTableTargets($targets, $sql));
    }

    /**
     * Returns the targets once each, keeping the first reference to each alias, as the projections read them.
     *
     * @param list<TableReference> $targets
     * @return list<TableReference>
     */
    public static function distinct(array $targets): array
    {
        $distinct = [];
        foreach ($targets as $target) {
            $distinct[strtolower($target->alias ?? $target->name->name)] ??= $target;
        }
        return array_values($distinct);
    }

    /**
     * Returns the targets of a multi-table write, with the columns and key their rows are found by.
     *
     * @param list<TableReference> $targets
     * @return list<MultiTableMutationTarget>
     * @throws UnknownSchemaException
     * @throws UnsupportedSqlException
     */
    public function multiTableTargets(array $targets, string $sql): array
    {
        $resolved = [];
        foreach ($targets as $target) {
            $tableName = $this->target($target, $sql);
            $definition = $this->registry->get($tableName);
            $rows = $this->shadowStore->get($tableName);
            $columns = $definition !== null ? $definition->columns : array_keys($rows[0] ?? []);
            $resolved[] = new MultiTableMutationTarget($tableName, array_map('strval', $columns), $definition->primaryKeys ?? [], $definition);
        }
        return $resolved;
    }

    /**
     * Returns the name the session holds a target under, making sure it holds rows for it.
     *
     * @throws UnknownSchemaException
     * @throws UnsupportedSqlException
     */
    public function target(TableReference $target, string $sql): string
    {
        $lookup = new MutationTableLookup($this->registry);
        $tableName = $lookup->tableName($target->name->name, array_map('strval', array_keys($this->shadowStore->getAll())));
        $lookup->assertTableWasNotRemoved($sql, $tableName);
        if (!$this->registry->has($tableName) && $this->shadowStore->state($tableName) !== ShadowTableState::Initialized) {
            throw new UnknownSchemaException($sql, $tableName, 'table');
        }
        $this->shadowStore->ensure($tableName);
        return $tableName;
    }
}
