<?php

declare(strict_types=1);

namespace SqlSemantics\Diagnostic;

/**
 * Closed classification of static semantic diagnostics.
 *
 * @visibility public
 * @example Checking diagnostic code values
 *     \SqlSemantics\Diagnostic\DiagnosticCode::UnknownColumn->value // => 'unknown_column'
 */
enum DiagnosticCode: string
{
    case UnknownTable = 'unknown_table';
    case AmbiguousTable = 'ambiguous_table';
    case UnknownColumn = 'unknown_column';
    case AmbiguousColumn = 'ambiguous_column';
    case DuplicateColumn = 'duplicate_column';
    case ColumnCountMismatch = 'column_count_mismatch';
    case InvalidOrdinal = 'invalid_ordinal';
    case DuplicateAlias = 'duplicate_alias';
    case GeneratedColumnWrite = 'generated_column_write';
    case NonUpdatableTarget = 'non_updatable_target';
    case UnknownDeleteTarget = 'unknown_delete_target';
    case InvalidRecursion = 'invalid_recursion';
}
