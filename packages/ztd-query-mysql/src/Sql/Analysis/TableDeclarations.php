<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Sql\Analysis;

use SqlSemantics\Binding\Field;
use SqlSemantics\Nullability;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\CheckConstraint as DeclaredCheck;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\ForeignKeyConstraint;
use SqlSemantics\Schema\ReferentialAction as DeclaredAction;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Schema\UniqueConstraint;
use SqlSemantics\Span;
use SqlSemantics\TypeHint;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;
use ZtdQuery\Schema\Key\ReferentialAction;
use ZtdQuery\Schema\TableDefinition;

/**
 * Describes the relations a ZTD session holds as SQL Semantics declarations.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class TableDeclarations
{
    /**
     * Reads ENUM and SET members with or without backslash escapes, as the session's mode says.
     */
    public function __construct(private bool $backslashEscapes = true)
    {
    }

    /**
     * Declares a table from the definition the session holds for it.
     */
    public function fromDefinition(string $name, TableDefinition $definition): TableDeclaration
    {
        $notNull = array_fill_keys($definition->notNullColumns, true);
        $primaryKey = array_fill_keys($definition->primaryKeys, true);
        $columns = [];
        foreach ($definition->columns as $column) {
            $columns[] = new ColumnDeclaration(
                $column,
                $this->type($definition->columnTypes[$column] ?? null),
                isset($notNull[$column]) || isset($primaryKey[$column]) ? Nullability::NonNull : Nullability::Nullable,
                hasDefault: isset($definition->columnDefaults[$column]),
                generated: isset($definition->generatedExpressions[$column]),
                primaryKey: isset($primaryKey[$column]),
                defaultExpression: $definition->columnDefaults[$column] ?? null,
                autoIncrement: ($definition->identityStrategies[$column] ?? null) === IdentityGenerationStrategy::MaxValue,
                generatedExpression: $definition->generatedExpressions[$column] ?? null,
            );
        }
        $unique = [];
        foreach ($definition->uniqueConstraints as $constraint => $constraintColumns) {
            $unique[] = new UniqueConstraint($constraint, $constraintColumns);
        }
        $foreignKeys = [];
        foreach ($definition->foreignKeys as $constraint => $foreignKey) {
            $foreignKeys[] = new ForeignKeyConstraint(
                $constraint,
                $foreignKey->columns,
                new QualifiedName(null, $foreignKey->referencedTable),
                $foreignKey->referencedColumns,
                self::action($foreignKey->onDelete),
                self::action($foreignKey->onUpdate),
            );
        }
        $checks = [];
        foreach ($definition->checkConstraints as $check) {
            $checks[] = new DeclaredCheck($check->name, $check->expression, new Span(0, 0), enforced: $check->enforced);
        }
        return new TableDeclaration(
            new QualifiedName(null, $name),
            RelationKind::BaseTable,
            $columns,
            primaryKey: $definition->primaryKeys,
            uniqueConstraints: $unique,
            foreignKeys: $foreignKeys,
            checkConstraints: $checks,
        );
    }

    /**
     * Maps ZTD's referential action to the one SQL Semantics declares.
     */
    public static function action(ReferentialAction $action): DeclaredAction
    {
        return match ($action) {
            ReferentialAction::Cascade => DeclaredAction::Cascade,
            ReferentialAction::Restrict => DeclaredAction::Restrict,
            ReferentialAction::SetNull => DeclaredAction::SetNull,
            ReferentialAction::SetDefault => DeclaredAction::SetDefault,
            ReferentialAction::NoAction => DeclaredAction::NoAction,
        };
    }

    /**
     * Declares a table known only from shadow rows; columns no row holds may still exist.
     *
     * @param list<string> $columns
     */
    public function fromColumns(string $name, array $columns): TableDeclaration
    {
        return new TableDeclaration(
            new QualifiedName(null, $name),
            RelationKind::BaseTable,
            array_map(static fn (string $column): ColumnDeclaration => new ColumnDeclaration($column, TypeHint::unknown()), $columns),
            complete: false,
        );
    }

    /**
     * Declares a view from the result columns of its query.
     *
     * @param list<Field> $fields
     */
    public function fromViewFields(string $name, array $fields, bool $complete): TableDeclaration
    {
        $columns = [];
        foreach ($fields as $field) {
            if ($field->name === null) {
                $complete = false;
                continue;
            }
            $columns[] = new ColumnDeclaration($field->name, $field->type, $field->nullability);
        }
        return new TableDeclaration(new QualifiedName(null, $name), RelationKind::View, $columns, complete: $complete);
    }

    /**
     * Reads a declared type as SQL Semantics classifies it, ENUM and SET members included.
     */
    public function type(?string $declared): TypeHint
    {
        return TypeHint::fromDeclaredType($declared, $this->backslashEscapes);
    }
}
