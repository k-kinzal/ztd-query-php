<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay;

/**
 * Broad semantic classification of an analyzed SQL statement.
 *
 * @visibility public
 * @example Checking a statement kind value
 *     \SqlSemantics\Overlay\StatementKind::Select->value // => 'select'
 */
enum StatementKind: string
{
    case Select = 'select';
    case Insert = 'insert';
    case Update = 'update';
    case Delete = 'delete';
    case Replace = 'replace';
    case Merge = 'merge';
    case CreateTable = 'create_table';
    case CreateView = 'create_view';
    case AlterTable = 'alter_table';
    case DropTable = 'drop_table';
    case DropView = 'drop_view';
    case CreateIndex = 'create_index';
    case DropIndex = 'drop_index';
    case Ddl = 'ddl';
    case Transaction = 'transaction';
    case Session = 'session';
    case Admin = 'admin';
    case Explain = 'explain';
    case ObjectCommand = 'object_command';
    case Script = 'script';
}
