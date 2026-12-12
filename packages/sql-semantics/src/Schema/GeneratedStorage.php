<?php

declare(strict_types=1);

namespace SqlSemantics\Schema;

/**
 * Storage strategy for a generated column.
 *
 * @visibility public
 * @example Reading the storage kind value
 *     \SqlSemantics\Schema\GeneratedStorage::Stored->value // => 'stored'
 */
enum GeneratedStorage: string
{
    case Virtual = 'virtual';
    case Stored = 'stored';
}
