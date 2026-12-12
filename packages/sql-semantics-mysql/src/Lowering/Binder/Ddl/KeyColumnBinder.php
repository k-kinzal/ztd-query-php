<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder\Ddl;

use function sprintf;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\MySql\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Scope;
use SqlSemantics\Platform\MySql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\TypeHint;

/**
 * Binds the columns a key or a constraint of a table names against the columns of that table.
 *
 * A key part (`PRIMARY KEY`, `UNIQUE`, `INDEX`, `FULLTEXT`, `SPATIAL`) and a column of a `FOREIGN KEY` name a column
 * of the table that declares them; MySQL rejects a column the table lacks with error 1072 ("Key column ... doesn't
 * exist in table"). The expression of a functional key part (`INDEX ((a + 1))`, MySQL 8.0.13 and later) is bound like
 * any expression over the table's columns. The columns of the referenced table are not bound here.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class KeyColumnBinder
{
    /**
     * Creates a key column binder backed by the shared statement analysis builder and expression binder.
     *
     * @param StatementAnalysisBuilder $builder    Accumulator for column references and diagnostics.
     * @param ExprBinder               $exprBinder Expression binder for functional key parts.
     */
    public function __construct(
        private readonly StatementAnalysisBuilder $builder,
        private readonly ExprBinder $exprBinder,
    ) {
    }

    /**
     * Binds the key parts of a `table_constraint_def` (MySQL 8.0 and later) or `key_def` (5.6 and 5.7) node.
     *
     * @param Scope $scope Scope whose last relation is the table declaring the key.
     */
    public function bindKeyParts(Node $constraint, Scope $scope): void
    {
        $table = $scope->relations[count($scope->relations) - 1] ?? null;
        $list = NameCodec::firstChild($constraint, ['key_list_with_expression', 'key_list']);
        if ($table === null || $list === null) {
            return;
        }
        foreach (NameCodec::flattenList($list, ['key_part_with_expression', 'key_part']) as $part) {
            $keyPart = $part->name === 'key_part' ? $part : NameCodec::firstChild($part, ['key_part']);
            $ident = $keyPart !== null ? NameCodec::firstChild($keyPart, ['ident']) : null;
            $expr = NameCodec::firstChild($part, ['expr']);
            if ($ident !== null) {
                $this->bindKeyColumn($ident, $table, $scope->scopeId);
            } elseif ($expr !== null) {
                $this->exprBinder->bind($expr, $scope);
            }
        }
    }

    /**
     * Binds one column a key names, and reports it when the complete table lacks it.
     */
    public function bindKeyColumn(Node $ident, VisibleRelation $table, ?int $scopeId): void
    {
        $this->bindNamedColumn($ident, NameCodec::ident($ident), $table, $scopeId, "Key column '%s' doesn't exist in table.");
    }

    /**
     * Binds a column a DDL item names, and reports it with the message `$format` (`%s` is the name) when the complete table lacks it.
     */
    public function bindNamedColumn(Node $node, string $name, VisibleRelation $table, ?int $scopeId, string $format): void
    {
        $span = NameCodec::spanOf($node);
        $field = Scope::findFieldInRelation($table, $name);
        if ($field !== null) {
            $this->builder->addColumn(new ColumnReference($span, null, $name, $table->resolutionKindFor($name), $table->tableDecl, $field->sourceColumn, $field->type, $field->nullability, $scopeId));

            return;
        }
        $resolution = $table->shape->complete ? ColumnResolutionKind::Missing : ColumnResolutionKind::Undeclared;
        $this->builder->addColumn(new ColumnReference($span, null, $name, $resolution, $table->tableDecl, null, TypeHint::unknown(), Nullability::Unknown, $scopeId));
        if ($table->shape->complete) {
            $this->builder->addError(DiagnosticCode::UnknownColumn, sprintf($format, $name), $span);
        }
    }
}
