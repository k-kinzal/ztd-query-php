<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Mutation;

use ZtdQuery\Schema\TableDefinition;

/**
 * Answers the identity a driver reports after a write, where a database has its own rule for it.
 *
 * Databases disagree on what the last insert identity is. A driver on one reports the first key a multi-row insert
 * generated and nothing after an UPDATE; a driver on another reports the last row inserted and keeps it across
 * other writes. A rewriter that knows its database's rule implements this; without it the identity of the last row
 * inserted is reported, and other writes keep the previous one.
 */
interface InsertIdDialect
{
    /**
     * Answers the identity the driver reports after a simulated write.
     *
     * @param int|null $generatedKey The first key the statement generated, or null when it generated none
     * @param MutationImpact $impact What the statement came to
     * @param TableDefinition|null $table What the written table declares, or null when it is not known
     *
     * @return string|null The identity, or null when the driver keeps the one it reported before
     */
    public function insertIdOf(?int $generatedKey, MutationImpact $impact, ?TableDefinition $table): ?string;
}
