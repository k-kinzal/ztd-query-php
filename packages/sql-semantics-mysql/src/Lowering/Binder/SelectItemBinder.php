<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder;

use function count;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;

/**
 * Binds MySQL SELECT projection lists, including `*`, `t.*`, and aliased/implicit expressions.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class SelectItemBinder
{
    /**
     * Creates a projection list binder backed by the statement analysis builder and expression binder.
     *
     * @param StatementAnalysisBuilder $builder    StatementAnalysis accumulator for diagnostics.
     * @param ExprBinder     $exprBinder Expression binder for projected expressions.
     */
    public function __construct(
        private readonly StatementAnalysisBuilder $builder,
        private readonly ExprBinder $exprBinder,
    ) {
    }

    /**
     * Binds a `select_item_list` (including `*`, `t.*`, and `expr [AS alias]`) into a `RowShape`.
     */
    public function bindSelectItemList(Node $listNode, Scope $scope): RowShape
    {
        $fields = [];
        $complete = true;
        $this->collectSelectItems($listNode, $scope, $fields, $complete);

        return new RowShape($fields, $complete);
    }

    /**
     * Walks a recursive `select_item_list` node in source order, appending bound `Field`s.
     *
     * @param list<Field> $fields
     */
    public function collectSelectItems(Node $listNode, Scope $scope, array &$fields, bool &$complete): void
    {
        foreach ($listNode->children as $child) {
            if ($child instanceof Token && $child->text === '*') {
                $this->expandUnqualifiedStar($child, $scope, $fields, $complete);
            } elseif ($child instanceof Node && $child->name === 'select_item_list') {
                $this->collectSelectItems($child, $scope, $fields, $complete);
            } elseif ($child instanceof Node && $child->name === 'select_item') {
                $this->bindSelectItem($child, $scope, $fields, $complete);
            }
        }
    }

    /**
     * Expands an unqualified `*` across all visible FROM relations in order.
     *
     * @param list<Field> $fields
     */
    public function expandUnqualifiedStar(Token $starToken, Scope $scope, array &$fields, bool &$complete): void
    {
        if ($scope->relations === []) {
            $complete = false;

            return;
        }
        $span = NameCodec::spanOf($starToken);
        foreach ($scope->relations as $rel) {
            if (!$rel->shape->complete) {
                $complete = false;
            }
            foreach ($rel->shape->fields as $field) {
                if ($field->name !== null && isset($rel->hiddenUnqualified[strtolower($field->name)])) {
                    continue;
                }
                $fields[] = new Field(
                    $field->name,
                    $span,
                    $field->type,
                    $field->nullability,
                    $field->sourceTable,
                    $field->sourceColumn,
                    true,
                    $rel->alias,
                );
            }
        }
    }

    /**
     * Binds one `select_item` (`table_wild` or `expr select_alias`).
     *
     * @param list<Field> $fields
     */
    public function bindSelectItem(Node $itemNode, Scope $scope, array &$fields, bool &$complete): void
    {
        $wild = NameCodec::firstChild($itemNode, ['table_wild']);
        if ($wild !== null) {
            $this->expandQualifiedStar($wild, $scope, $fields, $complete);

            return;
        }
        $expr = NameCodec::firstChild($itemNode, ['expr']);
        if ($expr === null) {
            return;
        }
        $info = $this->exprBinder->bind($expr, $scope);
        $aliasNode = NameCodec::firstChild($itemNode, ['select_alias']);
        $alias = $aliasNode !== null ? NameCodec::alias($aliasNode) : null;
        $name = $alias ?? NameCodec::implicitColumnName($expr);
        $fields[] = new Field(
            $name,
            NameCodec::spanOf($itemNode),
            $info['type'],
            $info['nullability'],
            $info['sourceTable'],
            $info['sourceColumn'],
        );
    }

    /**
     * Expands a qualified `t.*` (`table_wild`) projection.
     *
     * @param list<Field> $fields
     */
    public function expandQualifiedStar(Node $wildNode, Scope $scope, array &$fields, bool &$complete): void
    {
        $parts = NameCodec::identParts($wildNode);
        $span = NameCodec::spanOf($wildNode);
        $qualifier = $parts !== [] ? $parts[count($parts) - 1] : '';
        $schema = count($parts) > 1 && $parts[0] !== '' ? $parts[0] : null;
        $found = $scope->findQualifier($qualifier, $schema);
        if ($found === null) {
            $complete = false;
            $name = $schema !== null ? $schema . '.' . $qualifier : $qualifier;
            $this->builder->addError(DiagnosticCode::UnknownTable, sprintf("Unknown table '%s' in %s.*.", $name, $name), $span);

            return;
        }
        $rel = $found[0];
        if (!$rel->shape->complete) {
            $complete = false;
        }
        foreach ($rel->shape->fields as $field) {
            $fields[] = new Field(
                $field->name,
                $span,
                $field->type,
                $field->nullability,
                $field->sourceTable,
                $field->sourceColumn,
                true,
                $qualifier,
            );
        }
    }
}
