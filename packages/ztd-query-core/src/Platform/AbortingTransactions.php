<?php

declare(strict_types=1);

namespace ZtdQuery\Platform;

/**
 * Marks a database whose transaction cannot go on once a statement in it fails.
 *
 * PostgreSQL is one: a COMMIT it refuses, because a constraint checked at the
 * commit does not hold, ends the transaction, rolled back. A database without
 * this mark leaves the transaction open after a refused COMMIT, for the
 * application to repair or roll back.
 *
 * @visibility public
 * @example Mark a platform whose transactions abort
 *     $platform = new class () implements \ZtdQuery\Platform\AbortingTransactions {
 *     };
 *     $platform instanceof \ZtdQuery\Platform\AbortingTransactions // => true
 */
interface AbortingTransactions
{
}
