<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Mutation\Table;

use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\ShadowStore;

/**
 * The outcome of a schema statement that succeeds without changing anything, such as `CREATE INDEX IF NOT EXISTS`
 * of an index that exists, or `DROP INDEX IF EXISTS` of one that does not.
 *
 * @example Nothing changes
 *     $store = new \ZtdQuery\Shadow\ShadowStore();
 *     (new \ZtdQuery\Shadow\Mutation\Table\UnchangedSchemaMutation('t'))->apply($store, []);
 *     $store->getAll() // => []
 */
final class UnchangedSchemaMutation implements ShadowMutation
{
    /**
     * @param string $tableName The table the statement names, or the name of the object it names
     */
    public function __construct(
        private readonly string $tableName,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function apply(ShadowStore $store, array $rows): void
    {
    }

    /**
     * {@inheritDoc}
     */
    public function tableName(): string
    {
        return $this->tableName;
    }
}
