<?php

declare(strict_types=1);

namespace Tests\Fake;

use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Mutation\RowConstraints;
use ZtdQuery\Shadow\Write\ProposedRow;
use ZtdQuery\Shadow\Write\RowRequirement;

/**
 * A requirement of no database that refuses a NULL in a NOT NULL column of the table, a NULL the statement gives
 * before one in a column it leaves out.
 */
final class FakeNullRefusal implements RowRequirement
{
    /**
     * Binds the table the rows are written to.
     */
    public function __construct(private readonly ?TableDefinition $definition, private readonly string $tableName = 't', private readonly string $sql = 'SQL')
    {
    }

    /**
     * Returns the refusal of the first NULL in a NOT NULL column.
     */
    public function refusal(ProposedRow $row): ?NotNullViolationException
    {
        return (new RowConstraints($this->definition, $this->tableName, $this->sql))->nullRefusal($row->values, $row->omittedColumns());
    }
}
