<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Shadow\Write;

use ZtdQuery\Shadow\Write\ValueSource;

/**
 * When MySQL writes a NOT NULL column's implicit default in place of a NULL, instead of refusing the row.
 *
 * The implicit default is the type's: 0 for a number, the empty string for a string, the first member of an ENUM,
 * the zero value of a temporal type (https://dev.mysql.com/doc/refman/8.4/en/data-type-defaults.html). MySQL writes
 * it to a column the statement leaves out, or writes `DEFAULT` to, and that has no default, unless strict mode
 * refuses the row. It writes it in place of a NULL the statement gives the column with IGNORE, and outside strict
 * mode for a statement that writes rows of a query or several rows of `VALUES`; outside strict mode a single row of
 * `VALUES`, `SET` or `DEFAULT VALUES` that gives a NOT NULL column NULL is still refused.
 *
 * The values a write proposes are evaluated by MySQL, and the statement reads them again to find the rows they
 * collide with and to evaluate ON DUPLICATE KEY UPDATE, so the result select writes the implicit default itself where
 * this rule says MySQL does.
 *
 * @visibility ZtdQuery\Platform\MySql
 *
 * @example A multi-row INSERT outside strict mode writes the implicit default for a NULL it gives
 *     (new \ZtdQuery\Platform\MySql\Shadow\Write\ImplicitDefaults(strict: false, ignore: false, singleRow: false))->fills(\ZtdQuery\Shadow\Write\ValueSource::Given) // => true
 */
final class ImplicitDefaults
{
    /**
     * States the statement.
     *
     * @param bool $strict Whether the session's `sql_mode` has STRICT_TRANS_TABLES or STRICT_ALL_TABLES
     * @param bool $ignore Whether the statement carries IGNORE
     * @param bool $singleRow Whether the statement writes a single row of `VALUES`, `SET` or `DEFAULT VALUES`, not the rows of a query
     */
    public function __construct(
        public readonly bool $strict,
        public readonly bool $ignore,
        public readonly bool $singleRow,
    ) {
    }

    /**
     * Answers whether MySQL writes the implicit default in place of a NULL in a NOT NULL column whose value comes
     * from the source.
     *
     * @example
     *     (new \ZtdQuery\Platform\MySql\Shadow\Write\ImplicitDefaults(strict: false, ignore: false, singleRow: true))->fills(\ZtdQuery\Shadow\Write\ValueSource::Given) // => false
     *     (new \ZtdQuery\Platform\MySql\Shadow\Write\ImplicitDefaults(strict: false, ignore: false, singleRow: true))->fills(\ZtdQuery\Shadow\Write\ValueSource::Omitted) // => true
     *     (new \ZtdQuery\Platform\MySql\Shadow\Write\ImplicitDefaults(strict: true, ignore: true, singleRow: true))->fills(\ZtdQuery\Shadow\Write\ValueSource::Given) // => true
     */
    public function fills(ValueSource $source): bool
    {
        return match ($source) {
            ValueSource::Omitted => !$this->strict || $this->ignore,
            ValueSource::Given => $this->ignore || (!$this->strict && !$this->singleRow),
        };
    }
}
