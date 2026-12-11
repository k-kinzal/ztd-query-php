<?php

declare(strict_types=1);

namespace SqlSemantics\Schema;

/**
 * Referential integrity action for ON DELETE or ON UPDATE clauses of a foreign key constraint.
 *
 * @visibility public
 * @example Reading a referential action value
 *     \SqlSemantics\Schema\ReferentialAction::Cascade->value // => 'cascade'
 */
enum ReferentialAction: string
{
    case NoAction = 'no_action';
    case Restrict = 'restrict';
    case Cascade = 'cascade';
    case SetNull = 'set_null';
    case SetDefault = 'set_default';
}
