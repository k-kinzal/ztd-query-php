<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Write;

/**
 * Where the value a write proposes for a column of a row comes from.
 *
 * A database decides some values of a row by where they come from as well as by what they are. MySQL, for one,
 * refuses a NULL that a single-row INSERT writes to a NOT NULL column even outside strict mode, but writes the
 * column's implicit default when the statement leaves the column out.
 *
 * @example A column the row does not say otherwise for is given
 *     (new \ZtdQuery\Shadow\Write\ProposedRow(['id' => 1]))->source('id') // => \ZtdQuery\Shadow\Write\ValueSource::Given
 */
enum ValueSource
{
    /**
     * The statement gives the column the value: a literal, a parameter, an expression or a column of its query.
     */
    case Given;

    /**
     * The column takes its own default: the statement leaves it out of its column list or writes `DEFAULT` for it.
     */
    case Omitted;
}
