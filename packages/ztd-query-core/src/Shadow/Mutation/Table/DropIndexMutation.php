<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Mutation\Table;

use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Removes an index from a table of the virtual schema, as `DROP INDEX` does. The rows are left as they are.
 *
 * The database package finds the table the index is on and decides whether the statement may drop it.
 *
 * @example Drop an index the session created
 *     $registry = new \ZtdQuery\Schema\TableDefinitionRegistry();
 *     $index = new \ZtdQuery\Schema\Key\TableIndex('t_u', ['u'], true);
 *     $registry->register('t', (new \ZtdQuery\Schema\TableDefinition(['id', 'u'], [], ['id'], [], []))->withIndexes(['t_u' => $index]));
 *     (new \ZtdQuery\Shadow\Mutation\Table\DropIndexMutation('t', 't_u', $registry, 'DROP INDEX t_u'))->apply(new \ZtdQuery\Shadow\ShadowStore(), []);
 *     $registry->get('t')?->indexes // => []
 */
final class DropIndexMutation implements ShadowMutation
{
    /**
     * @param string $tableName The table the index is on, as the session registered it
     * @param string $indexName The index's name
     * @param TableDefinitionRegistry $registry The virtual schema
     * @param string $sourceSql The statement, for the refusal
     */
    public function __construct(
        private readonly string $tableName,
        private readonly string $indexName,
        private readonly TableDefinitionRegistry $registry,
        private readonly string $sourceSql,
    ) {
    }

    /**
     * {@inheritDoc}
     *
     * @throws UnknownSchemaException When the table or the index is gone
     */
    public function apply(ShadowStore $store, array $rows): void
    {
        $definition = $this->registry->get($this->tableName);
        $index = $definition?->index($this->indexName);
        if ($definition === null || $index === null) {
            throw new UnknownSchemaException($this->sourceSql, $this->indexName, 'index');
        }
        $indexes = $definition->indexes;
        unset($indexes[$index->name]);
        $this->registry->register($this->tableName, $definition->withIndexes($indexes), $this->registry->isTemporary($this->tableName));
    }

    /**
     * {@inheritDoc}
     */
    public function tableName(): string
    {
        return $this->tableName;
    }
}
