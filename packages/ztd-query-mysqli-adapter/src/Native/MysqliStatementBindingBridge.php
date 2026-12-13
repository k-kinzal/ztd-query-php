<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Mysqli\Native;

use mysqli_stmt;
use Override;

/**
 * Isolates native mysqli by-reference signatures that PHPStan models incorrectly.
 *
 * The variables are bound to the statement itself, as mysqli_stmt binds them.
 */
abstract class MysqliStatementBindingBridge extends mysqli_stmt
{
    /**
     * @param mixed ...$vars
     */
    #[Override]
    final public function bind_param(string $types, mixed &...$vars): bool
    {
        return parent::bind_param($types, ...$vars);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    final public function bind_result(mixed &...$vars): bool
    {
        return parent::bind_result(...$vars);
    }
}
