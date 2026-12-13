<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Shadow;

use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Mutation\MutationImpact;

/**
 * The identity a MySQL client reports for a statement, as mysql_insert_id() and PDO::lastInsertId() report it.
 *
 * The server sends it with the statement's result. A statement that inserted rows with keys it generated sends the
 * first of them, however many rows it inserted. One that only wrote keys it was given, or an upsert that only
 * updated, sends the AUTO_INCREMENT value of the last row it wrote. Anything else sends 0, an UPDATE after an insert
 * included, as does a write to a table without an AUTO_INCREMENT column.
 */
final class MySqlInsertId
{
    /**
     * Answers the identity the client reports after the statement.
     *
     * @param int|null $generatedKey The first key the statement generated, or null when it generated none
     * @param MutationImpact $impact What the statement came to
     * @param TableDefinition|null $table What the written table declares, or null when it is not known
     *
     * @return string The identity, or '0' when the statement reports none
     */
    public function of(?int $generatedKey, MutationImpact $impact, ?TableDefinition $table): string
    {
        $column = array_key_first($table->identityStrategies ?? []);
        if (!$impact->isInsertLike() || $column === null) {
            return '0';
        }
        if ($generatedKey !== null && $impact->newRowCount($column) > 0) {
            return (string) $generatedKey;
        }
        $rows = $impact->returningRows();
        $value = $rows === [] ? null : ($rows[array_key_last($rows)][$column] ?? null);

        return is_int($value) || is_string($value) ? (string) $value : '0';
    }
}
