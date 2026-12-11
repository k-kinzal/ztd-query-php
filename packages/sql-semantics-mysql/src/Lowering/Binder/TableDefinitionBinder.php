<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder;

use function array_map;
use function array_push;
use function in_array;

use SqlParser\Parser\Node;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\TypeMapper;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Schema\UniqueConstraint;
use SqlSemantics\Span;

use function strtolower;

/**
 * Extracts `TableDeclaration` and `ColumnDeclaration` metadata from MySQL CREATE TABLE and ALTER TABLE CST nodes.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class TableDefinitionBinder
{
    /**
     * Extracts column declarations (with types, nullability, defaults, generated flags, and primary keys) from a CREATE TABLE node.
     *
     * @return list<ColumnDeclaration>
     */
    public static function extractColumns(Node $createNode, bool $backslashEscapes = true): array
    {
        $listNode = self::findElementList($createNode);
        if ($listNode === null) {
            return [];
        }
        $elements = NameCodec::flattenList($listNode, ['table_element', 'field_list_item', 'field_spec', 'create_field']);
        $columns = [];
        $tablePkCols = [];
        foreach ($elements as $element) {
            $colDef = in_array($element->name, ['table_element', 'field_list_item'], true)
                ? NameCodec::firstChild($element, ['column_def', 'field_spec'])
                : $element;
            if ($colDef !== null && in_array($colDef->name, ['column_def', 'field_spec'], true)) {
                $col = self::extractOneColumn($colDef, $backslashEscapes);
                if ($col !== null) {
                    $columns[] = $col;
                }
                continue;
            }
            $constraint = in_array($element->name, ['table_element', 'field_list_item'], true)
                ? NameCodec::firstChild($element, ['table_constraint_def', 'key_def'])
                : null;
            if ($constraint !== null && NameCodec::hasKeyword($constraint, 'PRIMARY')) {
                array_push($tablePkCols, ...self::extractKeyColumns($constraint));
            }
        }

        return self::applyPrimaryKeys($columns, $tablePkCols);
    }

    /**
     * Builds a complete `TableDeclaration` (columns, primary keys, unique/FK/CHECK constraints, and optional query span) from a CREATE TABLE CST node.
     */
    public static function buildTableDeclaration(Node $createNode, QualifiedName $name, RelationKind $kind, Span $span, bool $complete = true, ?Span $querySpan = null, bool $backslashEscapes = true): TableDeclaration
    {
        $columns = [];
        $primaryKey = [];
        $uniqueConstraints = [];
        $foreignKeys = [];
        $checkConstraints = [];
        $listNode = self::findElementList($createNode);
        if ($listNode !== null) {
            foreach (NameCodec::flattenList($listNode, ['table_element', 'field_list_item', 'field_spec', 'create_field']) as $element) {
                $colDef = in_array($element->name, ['table_element', 'field_list_item'], true)
                    ? NameCodec::firstChild($element, ['column_def', 'field_spec'])
                    : $element;
                if ($colDef === null || !in_array($colDef->name, ['column_def', 'field_spec'], true)) {
                    continue;
                }
                $col = self::extractOneColumn($colDef, $backslashEscapes);
                if ($col === null) {
                    continue;
                }
                $columns[] = $col;
                $meta = TableConstraintBinder::extractColumnConstraints($colDef, $col->name);
                if ($meta['isPrimaryKey']) {
                    $primaryKey[] = $col->name;
                }
                if ($meta['isUnique'] || TypeMapper::isSerialType($col->type->declaredType)) {
                    $uniqueConstraints[] = new UniqueConstraint(null, [$col->name], $col->span);
                }
                if ($meta['inlineForeignKey'] !== null) {
                    $foreignKeys[] = $meta['inlineForeignKey'];
                }
                array_push($checkConstraints, ...$meta['inlineChecks']);
            }
        }
        $tableConstraints = TableConstraintBinder::extractTableConstraints($createNode);
        foreach ($tableConstraints['primaryKey'] as $pkCol) {
            if (!in_array(strtolower($pkCol), array_map('strtolower', $primaryKey), true)) {
                $primaryKey[] = $pkCol;
            }
        }
        $columns = self::applyPrimaryKeys($columns, array_map('strtolower', $primaryKey));
        array_push($uniqueConstraints, ...$tableConstraints['uniqueConstraints']);
        array_push($foreignKeys, ...$tableConstraints['foreignKeys']);
        array_push($checkConstraints, ...$tableConstraints['checkConstraints']);

        return new TableDeclaration($name, $kind, $columns, $complete, $span, [], $primaryKey, $uniqueConstraints, $foreignKeys, $checkConstraints, $querySpan);
    }

    /**
     * Extracts a single `ColumnDeclaration` from a `column_def`, `field_spec`, or `alter_list_item` ADD COLUMN node.
     */
    public static function extractOneColumn(Node $node, bool $backslashEscapes = true): ?ColumnDeclaration
    {
        $source = NameCodec::firstChild($node, ['field_spec']) ?? $node;
        $ident = NameCodec::firstChild($source, ['ident']);
        if ($ident === null) {
            $fieldIdent = NameCodec::firstChild($source, ['field_ident']);
            $ident = $fieldIdent !== null ? NameCodec::firstChild($fieldIdent, ['ident']) : null;
        }
        if ($ident === null) {
            return null;
        }
        $name = NameCodec::ident($ident);
        $fieldDef = NameCodec::firstChild($source, ['field_def', 'type']);
        $typeNode = $fieldDef !== null && $fieldDef->name === 'field_def'
            ? NameCodec::firstChild($fieldDef, ['type'])
            : $fieldDef;
        $rawType = $typeNode?->toString();
        $type = TypeMapper::fromDeclaredType($rawType, $backslashEscapes);
        $isSerial = TypeMapper::isSerialType($rawType);
        $meta = TableConstraintBinder::extractColumnConstraints($node, $name);
        $primaryKey = $meta['isPrimaryKey'] || self::hasPrimaryKey($node);
        $notNull = $primaryKey || $isSerial || self::hasNotNull($node);
        $autoIncrement = $meta['autoIncrement'] || $isSerial;
        $hasDefault = $meta['defaultExpression'] !== null || NameCodec::hasKeyword($node, 'DEFAULT') || $autoIncrement;
        $generated = $meta['generatedStorage'] !== null || NameCodec::hasKeyword($node, 'GENERATED') || NameCodec::hasKeyword($node, 'VIRTUAL') || NameCodec::hasKeyword($node, 'STORED');
        $unique = $meta['isUnique'] || $isSerial;

        return new ColumnDeclaration(
            $name,
            $type,
            $notNull ? Nullability::NonNull : Nullability::Nullable,
            $hasDefault,
            $generated,
            $primaryKey,
            NameCodec::spanOf($node),
            $meta['defaultExpression'],
            $meta['defaultSpan'],
            $autoIncrement,
            $meta['generatedExpression'],
            $meta['generatedSpan'],
            $meta['generatedStorage'],
            $unique,
        );
    }

    /**
     * Builds a `TableDeclaration` from a `RowShape` (used for `CREATE VIEW` and `CREATE TABLE ... AS SELECT`).
     *
     * @param list<string> $columnAliases
     */
    public static function fromRowShape(QualifiedName $name, RelationKind $kind, \SqlSemantics\Binding\RowShape $shape, array $columnAliases, Span $span, ?Span $querySpan = null): TableDeclaration
    {
        $cols = [];
        foreach ($shape->fields as $idx => $field) {
            $colName = $columnAliases[$idx] ?? ($field->name ?? ('column_' . $idx));
            $cols[] = new ColumnDeclaration($colName, $field->type, $field->nullability, false, false, false, $field->span);
        }

        return new TableDeclaration($name, $kind, $cols, $shape->complete, $span, [], [], [], [], [], $querySpan);
    }

    /**
     * Finds the `table_element_list` or legacy `field_list` inside a CREATE TABLE CST node.
     */
    public static function findElementList(Node $node): ?Node
    {
        foreach ($node->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if (in_array($child->name, ['table_element_list', 'field_list'], true)) {
                return $child;
            }
            $nested = self::findElementList($child);
            if ($nested !== null) {
                return $nested;
            }
        }

        return null;
    }

    /**
     * Extracts column names listed inside a table-level `PRIMARY KEY (c1, c2)` constraint.
     *
     * @return list<string>
     */
    public static function extractKeyColumns(Node $constraintNode): array
    {
        $cols = [];
        foreach ($constraintNode->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if ($child->name === 'key_list_with_expression' || $child->name === 'key_list') {
                foreach (NameCodec::flattenList($child, ['key_part_with_expression', 'key_part']) as $part) {
                    $kp = $part->name === 'key_part_with_expression' ? NameCodec::firstChild($part, ['key_part']) : $part;
                    $ident = $kp !== null ? NameCodec::firstChild($kp, ['ident']) : null;
                    if ($ident !== null) {
                        $cols[] = strtolower(NameCodec::ident($ident));
                    }
                }
            }
        }

        return $cols;
    }

    /**
     * Marks columns referenced by table-level PRIMARY KEY constraints as `primaryKey` and `NonNull`.
     *
     * @param list<ColumnDeclaration> $columns
     * @param list<string> $pkNamesLower
     * @return list<ColumnDeclaration>
     */
    public static function applyPrimaryKeys(array $columns, array $pkNamesLower): array
    {
        if ($pkNamesLower === []) {
            return $columns;
        }
        $updated = [];
        foreach ($columns as $col) {
            if (in_array(strtolower($col->name), $pkNamesLower, true) && !$col->primaryKey) {
                $updated[] = new ColumnDeclaration(
                    $col->name,
                    $col->type,
                    Nullability::NonNull,
                    $col->hasDefault,
                    $col->generated,
                    true,
                    $col->span,
                    $col->defaultExpression,
                    $col->defaultSpan,
                    $col->autoIncrement,
                    $col->generatedExpression,
                    $col->generatedSpan,
                    $col->generatedStorage,
                    $col->unique,
                );
            } else {
                $updated[] = $col;
            }
        }

        return $updated;
    }

    /**
     * Reports whether a column definition contains an inline `PRIMARY KEY` attribute.
     */
    public static function hasPrimaryKey(Node $node): bool
    {
        return NameCodec::hasKeyword($node, 'PRIMARY');
    }

    /**
     * Reports whether a column definition contains an inline `NOT NULL` attribute.
     */
    public static function hasNotNull(Node $node): bool
    {
        $tokens = NameCodec::tokens($node);
        $count = count($tokens);
        for ($i = 0; $i + 1 < $count; $i++) {
            if (strtoupper($tokens[$i]->text) === 'NOT' && strtoupper($tokens[$i + 1]->text) === 'NULL') {
                return true;
            }
        }

        return false;
    }
}
