<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Mutation\Table;

use ZtdQuery\Exception\DuplicateKeyException;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Schema\Key\TableIndex;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Adds an index to a table of the virtual schema, as `CREATE INDEX` does.
 *
 * A unique index is refused when two rows the table holds already repeat each other's values in its columns, and
 * the table is left as it was. A row with NULL in one of the columns repeats no other row.
 *
 * The database package decides whether the statement may create the index at all: whether its name is free, and
 * whether its columns exist. This mutation only applies an index that was allowed.
 *
 * @example Index a table the session holds
 *     $registry = new \ZtdQuery\Schema\TableDefinitionRegistry();
 *     $registry->register('t', new \ZtdQuery\Schema\TableDefinition(['id', 'u'], [], ['id'], [], []));
 *     $index = new \ZtdQuery\Schema\Key\TableIndex('t_u', ['u'], true);
 *     (new \ZtdQuery\Shadow\Mutation\Table\CreateIndexMutation('t', $index, $registry, 'CREATE UNIQUE INDEX t_u ON t (u)'))->apply(new \ZtdQuery\Shadow\ShadowStore(), []);
 *     $registry->get('t')?->uniqueKeys() // => ['t_u' => ['u']]
 */
final class CreateIndexMutation implements ShadowMutation
{
    /**
     * @param string $tableName The table the index is on, as the session registered it
     * @param TableIndex $index The index
     * @param TableDefinitionRegistry $registry The virtual schema
     * @param string $sourceSql The statement, for the refusal
     */
    public function __construct(
        private readonly string $tableName,
        private readonly TableIndex $index,
        private readonly TableDefinitionRegistry $registry,
        private readonly string $sourceSql,
    ) {
    }

    /**
     * {@inheritDoc}
     *
     * @throws UnknownSchemaException When the table is gone
     * @throws DuplicateKeyException When the index is unique and two rows of the table repeat each other in it
     */
    public function apply(ShadowStore $store, array $rows): void
    {
        $definition = $this->registry->get($this->tableName);
        if ($definition === null) {
            throw new UnknownSchemaException($this->sourceSql, $this->tableName, 'table');
        }
        if ($this->index->isKey()) {
            $repetition = (new CandidateKeySet([$this->index->name => $this->index->columns]))->findRepetition($store->get($this->tableName));
            if ($repetition !== null) {
                throw new DuplicateKeyException($this->sourceSql, $this->tableName, $repetition->keyName, $repetition->values);
            }
        }
        $indexes = $definition->indexes;
        $indexes[$this->index->name] = $this->index;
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
