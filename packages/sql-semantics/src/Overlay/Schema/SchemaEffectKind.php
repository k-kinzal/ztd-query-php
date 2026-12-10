<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay\Schema;

/**
 * The kind of schema catalog change described by a DDL statement.
 *
 * @visibility public
 * @example Checking schema effect kind values
 *     \SqlSemantics\Overlay\Schema\SchemaEffectKind::CreateTable->value // => 'create_table'
 */
enum SchemaEffectKind: string
{
    case CreateTable = 'create_table';
    case CreateView = 'create_view';
    case AlterTable = 'alter_table';
    case DropTable = 'drop_table';
    case DropView = 'drop_view';
    case CreateIndex = 'create_index';
    case DropIndex = 'drop_index';
}
