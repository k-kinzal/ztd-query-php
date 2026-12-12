<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering\Binder;

use function array_map;
use function in_array;

use SqlParser\Parser\Node;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\Sqlite\Contract\AnalysisException;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;
use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\ForeignKeyConstraint;
use SqlSemantics\Schema\UniqueConstraint;
use SqlSemantics\Span;

/**
 * Checks the body of a `CREATE TABLE` the way SQLite does while it builds the table.
 *
 * SQLite rejects a second primary key and a table of generated columns only while it prepares the statement, so
 * they are AnalysisExceptions, like the grammar's own rejections. A constraint naming a column the table does not
 * declare is an `UnknownColumn` error.
 *
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class TableBodyChecker
{
    /**
     * Rejects a table body with more than one primary key, as SQLite does.
     *
     * @throws AnalysisException When the columns and table constraints declare more than one primary key
     */
    public static function assertOnePrimaryKey(QualifiedName $table, Node $args): void
    {
        $count = 0;
        foreach ([...$args->find('ccons'), ...$args->find('tcons')] as $constraint) {
            if (NameCodec::hasToken($constraint, 'PRIMARY')) {
                $count++;
            }
        }
        if ($count > 1) {
            throw new AnalysisException('table "' . $table->name . '" has more than one primary key');
        }
    }

    /**
     * Rejects a table whose columns are all generated, as SQLite does.
     *
     * @param list<ColumnDeclaration> $columns
     *
     * @throws AnalysisException When every column is generated
     */
    public static function assertStoredColumn(array $columns): void
    {
        foreach ($columns as $column) {
            if (!$column->generated) {
                return;
            }
        }
        if ($columns !== []) {
            throw new AnalysisException('must have at least one non-generated column');
        }
    }

    /**
     * Reports an `UnknownColumn` error for each column a table constraint names that the table does not declare.
     *
     * Names compare case-insensitively, and the implicit `rowid` is not a column a constraint can name.
     *
     * @param list<ColumnDeclaration> $columns
     * @param list<string> $primaryKey
     * @param list<UniqueConstraint> $unique
     * @param list<ForeignKeyConstraint> $foreignKeys
     */
    public static function reportUnknownColumns(array $columns, array $primaryKey, array $unique, array $foreignKeys, StatementAnalysisBuilder $builder, Span $span): void
    {
        $declared = array_map(static fn (ColumnDeclaration $column): string => NameCodec::normalize($column->name), $columns);
        $named = $primaryKey;
        foreach ([...$unique, ...$foreignKeys] as $constraint) {
            $named = [...$named, ...$constraint->columns];
        }
        foreach ($named as $name) {
            if (!in_array(NameCodec::normalize($name), $declared, true)) {
                $builder->addError(DiagnosticCode::UnknownColumn, "No such column: {$name}.", $span);
            }
        }
    }
}
