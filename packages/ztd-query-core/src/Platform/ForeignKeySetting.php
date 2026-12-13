<?php

declare(strict_types=1);

namespace ZtdQuery\Platform;

use ZtdQuery\Connection\ConnectionInterface;

/**
 * Answers whether a session checks foreign keys, for a database where that is a setting of the session.
 *
 * A platform implements this when its database lets a session stop checking foreign keys. A session that does not
 * check them neither refuses a write that leaves a reference dangling nor carries out what a key declares ON DELETE
 * or ON UPDATE, and ZTD does the same. A session can change the setting between statements, so it is asked before
 * each write. A platform that does not implement this checks foreign keys always.
 *
 * @visibility public
 * @example Answer for a session that always checks foreign keys
 *     $setting = new class () implements \ZtdQuery\Platform\ForeignKeySetting {
 *         public function enforcesForeignKeys(\ZtdQuery\Connection\ConnectionInterface $connection): bool
 *         {
 *             return true;
 *         }
 *     };
 *     $setting instanceof \ZtdQuery\Platform\ForeignKeySetting // => true
 */
interface ForeignKeySetting
{
    /**
     * Answers whether the session the connection holds checks foreign keys now.
     *
     * @param ConnectionInterface $connection Connection whose session is asked
     *
     * @return bool True when the session checks foreign keys
     */
    public function enforcesForeignKeys(ConnectionInterface $connection): bool;
}
