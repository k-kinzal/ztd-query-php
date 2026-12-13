<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Pdo\Session;

use PDO;

/**
 * Says which of PDO's parameter kinds a value is to be bound as.
 *
 * PDO::bindValue() takes the kind separately from the value, and a caller who
 * passes parameters to execute() never names one. PDO binds every such value
 * as a string, an integer and a boolean included, and NULL as NULL; this binds
 * them so too, so that the database reads them as it reads them without ZTD:
 * PostgreSQL reads the `false` PDO sends as the empty string as no boolean, and
 * MySQL with emulated prepares reads `LIMIT ?` given 1 as `LIMIT '1'`. A
 * stream is bound as a large object.
 *
 * @visibility ZtdQuery\Adapter\Pdo
 */
final class ParameterKind
{
    /**
     * Return PDO's binding flag for the type reported by gettype().
     */
    public static function fromType(string $type): int
    {
        return match ($type) {
            'NULL' => PDO::PARAM_NULL,
            'resource' => PDO::PARAM_LOB,
            default => PDO::PARAM_STR,
        };
    }
}
