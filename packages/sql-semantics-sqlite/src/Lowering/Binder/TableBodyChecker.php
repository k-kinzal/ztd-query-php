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
 * Checks what in the body of a `CREATE TABLE` the analysis cannot bind.
 *
 * These are not checks of whether SQLite accepts the statement. A table body is analyzed only as far as its
 * meaning can be bound: a table has one primary key, so a second one cannot be bound and stops the analysis, and
 * a constraint naming a column the table does not declare is a name that resolves to nothing.
 *
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class TableBodyChecker
{
    /**
     * Stops the analysis at the second primary key a table body declares.
     *
     * SQLite's language defines at most one primary key for a table
     * (https://www.sqlite.org/lang_createtable.html#the_primary_key), and the model binds that one key. A second key
     * has no meaning the model could bind: taking it would merge two column keys into one composite key, or let a
     * table key silently replace a column key. Column constraints come before table constraints in the grammar, so
     * the keys are met in declaration order.
     *
     * @throws AnalysisException When the columns and table constraints declare a second primary key
     */
    public static function assertOnePrimaryKey(QualifiedName $table, Node $args): void
    {
        $bound = false;
        foreach ([...$args->find('ccons'), ...$args->find('tcons')] as $constraint) {
            if (!NameCodec::hasToken($constraint, 'PRIMARY')) {
                continue;
            }
            if ($bound) {
                throw new AnalysisException('Table "' . $table->name . '" declares a second primary key; a table has one primary key, so the second cannot be bound.');
            }
            $bound = true;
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
                $builder->addError(DiagnosticCode::UnknownColumn, "Constraint column '{$name}' does not exist.", $span);
            }
        }
    }
}
