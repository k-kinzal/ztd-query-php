<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Shadow\Mutation\Table;

use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\Mutation\Table\DropTableMutation;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Drops each table a DROP TABLE names, in the order it names them.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class DropTablesMutation implements ShadowMutation
{
    /**
     * Binds the drop of each table.
     *
     * @param list<DropTableMutation> $drops
     */
    public function __construct(private readonly array $drops)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function apply(ShadowStore $store, array $rows): void
    {
        foreach ($this->drops as $drop) {
            $drop->apply($store, $rows);
        }
    }

    /**
     * Returns the first table the statement drops.
     */
    public function tableName(): string
    {
        return ($this->drops[0] ?? null)?->tableName() ?? '';
    }
}
