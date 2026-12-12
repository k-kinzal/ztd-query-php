<?php

declare(strict_types=1);

namespace SqlSemantics\Clause;

/**
 * Conflict resolution action for an UPSERT clause (ON CONFLICT or ON DUPLICATE KEY UPDATE).
 *
 * @visibility public
 * @example Reading an upsert action value
 *     \SqlSemantics\Clause\UpsertAction::DoUpdate->value // => 'do_update'
 */
enum UpsertAction: string
{
    case DoNothing = 'do_nothing';
    case DoUpdate = 'do_update';
}
