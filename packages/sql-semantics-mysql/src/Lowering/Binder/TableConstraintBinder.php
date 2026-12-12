<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder;

use function array_push;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\CheckConstraint;
use SqlSemantics\Schema\ForeignKeyConstraint;
use SqlSemantics\Schema\GeneratedStorage;
use SqlSemantics\Schema\IndexDeclaration;
use SqlSemantics\Schema\ReferentialAction;
use SqlSemantics\Schema\UniqueConstraint;
use SqlSemantics\Span;

use function strtoupper;
use function trim;

/**
 * Extracts column-level and table-level constraints, generated-column metadata, and index declarations from MySQL DDL CST nodes.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class TableConstraintBinder
{
    /**
     * Extracts column-level default, auto-increment, generated, and inline constraint details from a `column_def` or `field_spec` node.
     *
     * @return array{
     *     defaultExpression: ?string,
     *     defaultSpan: ?Span,
     *     autoIncrement: bool,
     *     generatedStorage: ?GeneratedStorage,
     *     generatedExpression: ?string,
     *     generatedSpan: ?Span,
     *     isPrimaryKey: bool,
     *     isUnique: bool,
     *     inlineForeignKey: ?ForeignKeyConstraint,
     *     inlineChecks: list<CheckConstraint>,
     * }
     */
    public static function extractColumnConstraints(Node $colNode, string $colName): array
    {
        $defaultExpr = null;
        $defaultSpan = null;
        $autoIncrement = NameCodec::hasKeyword($colNode, 'AUTO_INCREMENT');
        $isPrimaryKey = false;
        $isUnique = false;
        $inlineChecks = [];
        foreach (self::collectColumnAttributes($colNode) as $attr) {
            $isPrimaryKey = $isPrimaryKey || self::isPrimaryKeyAttribute($attr);
            if (NameCodec::hasKeyword($attr, 'UNIQUE')) {
                $isUnique = true;
            }
            if (NameCodec::hasKeyword($attr, 'DEFAULT')) {
                [$defaultExpr, $defaultSpan] = self::extractDefaultExpression($attr);
            }
            $checkNode = NameCodec::firstChild($attr, ['check_constraint']);
            if ($checkNode !== null) {
                $chk = self::parseCheckConstraint($checkNode, self::extractConstraintName($attr), NameCodec::spanOf($attr));
                if ($chk !== null) {
                    $inlineChecks[] = $chk;
                }
            }
        }
        [$genStorage, $genExpr, $genSpan] = self::extractGeneratedInfo($colNode);
        $inlineFk = null;
        $refNode = DdlBinder::findDescendant($colNode, ['references']);
        if ($refNode !== null) {
            $inlineFk = self::parseForeignKey($refNode, [$colName], null, NameCodec::spanOf($refNode));
        }

        return [
            'defaultExpression' => $defaultExpr,
            'defaultSpan' => $defaultSpan,
            'autoIncrement' => $autoIncrement,
            'generatedStorage' => $genStorage,
            'generatedExpression' => $genExpr,
            'generatedSpan' => $genSpan,
            'isPrimaryKey' => $isPrimaryKey,
            'isUnique' => $isUnique,
            'inlineForeignKey' => $inlineFk,
            'inlineChecks' => $inlineChecks,
        ];
    }

    /**
     * Extracts table-level PRIMARY KEY, UNIQUE, FOREIGN KEY, and CHECK constraints from a CREATE TABLE CST node.
     *
     * @return array{
     *     primaryKey: list<string>,
     *     uniqueConstraints: list<UniqueConstraint>,
     *     foreignKeys: list<ForeignKeyConstraint>,
     *     checkConstraints: list<CheckConstraint>,
     * }
     */
    public static function extractTableConstraints(Node $createNode): array
    {
        $primaryKey = [];
        $uniqueConstraints = [];
        $foreignKeys = [];
        $checkConstraints = [];
        $listNode = TableDefinitionBinder::findElementList($createNode);
        if ($listNode === null) {
            return ['primaryKey' => [], 'uniqueConstraints' => [], 'foreignKeys' => [], 'checkConstraints' => []];
        }
        foreach (NameCodec::flattenList($listNode, ['table_element', 'field_list_item', 'key_def', 'create_field']) as $el) {
            $constraint = $el->name === 'table_element'
                ? NameCodec::firstChild($el, ['table_constraint_def'])
                : ($el->name === 'field_list_item'
                    ? NameCodec::firstChild($el, ['key_def', 'table_constraint_def'])
                    : ($el->name === 'key_def' ? $el : null));
            if ($constraint === null) {
                continue;
            }
            self::classifyTableConstraint($constraint, $primaryKey, $uniqueConstraints, $foreignKeys, $checkConstraints);
        }

        return [
            'primaryKey' => $primaryKey,
            'uniqueConstraints' => $uniqueConstraints,
            'foreignKeys' => $foreignKeys,
            'checkConstraints' => $checkConstraints,
        ];
    }

    /**
     * Classifies one `table_constraint_def` (8.0+) or `key_def` (5.6/5.7) node into PK, UNIQUE, FK, or CHECK lists.
     *
     * @param list<string> $primaryKey
     * @param list<UniqueConstraint> $uniqueConstraints
     * @param list<ForeignKeyConstraint> $foreignKeys
     * @param list<CheckConstraint> $checkConstraints
     */
    public static function classifyTableConstraint(
        Node $constraint,
        array &$primaryKey,
        array &$uniqueConstraints,
        array &$foreignKeys,
        array &$checkConstraints,
    ): void {
        $name = self::extractConstraintName($constraint);
        $span = NameCodec::spanOf($constraint);
        $checkNode = NameCodec::firstChild($constraint, ['check_constraint']);
        if ($checkNode !== null) {
            $chk = self::parseCheckConstraint($checkNode, $name, $span);
            if ($chk !== null) {
                $checkConstraints[] = $chk;
            }

            return;
        }
        $refNode = NameCodec::firstChild($constraint, ['references']);
        if ($refNode !== null && NameCodec::hasKeyword($constraint, 'FOREIGN')) {
            $cols = self::extractKeyColumnNames($constraint);
            $fk = self::parseForeignKey($refNode, $cols, $name, $span);
            if ($fk !== null) {
                $foreignKeys[] = $fk;
            }

            return;
        }
        $keyType = NameCodec::firstChild($constraint, ['constraint_key_type']) ?? $constraint;
        if (NameCodec::hasKeyword($keyType, 'PRIMARY')) {
            array_push($primaryKey, ...self::extractKeyColumnNames($constraint));

            return;
        }
        if (NameCodec::hasKeyword($keyType, 'UNIQUE')) {
            $cols = self::extractKeyColumnNames($constraint);
            $indexName = $name ?? self::extractIndexAliasName($constraint);
            if ($cols !== []) {
                $uniqueConstraints[] = new UniqueConstraint($indexName, $cols, $span);
            }
        }
    }

    /**
     * Extracts an `IndexDeclaration` from a `CREATE [UNIQUE|FULLTEXT|SPATIAL] INDEX` CST node.
     */
    public static function extractIndexDeclaration(Node $createIndexNode, QualifiedName $tableName): ?IndexDeclaration
    {
        $ident = NameCodec::firstChild($createIndexNode, ['ident']);
        if ($ident === null) {
            return null;
        }
        $indexName = NameCodec::ident($ident);
        $unique = NameCodec::hasKeyword($createIndexNode, 'UNIQUE');
        $columns = self::extractKeyColumnNames($createIndexNode);

        return new IndexDeclaration(
            new QualifiedName(null, $indexName),
            $tableName,
            $columns,
            $unique,
            null,
            null,
            NameCodec::spanOf($createIndexNode),
        );
    }

    /**
     * Extracts the default expression text and span from a `column_attribute` or legacy `attribute` node containing `DEFAULT`.
     *
     * @return array{?string, ?Span}
     */
    public static function extractDefaultExpression(Node $attrNode): array
    {
        $exprNode = NameCodec::firstChild($attrNode, ['expr', 'now_or_signed_literal', 'signed_literal_or_null', 'signed_literal', 'literal', 'now']);
        if ($exprNode !== null) {
            $text = trim($exprNode->toString());

            return [$text !== '' ? $text : null, NameCodec::spanOf($exprNode)];
        }
        $seenDefault = false;
        foreach ($attrNode->children as $child) {
            if ($child instanceof Token && strtoupper($child->text) === 'DEFAULT') {
                $seenDefault = true;
                continue;
            }
            if (!$seenDefault) {
                continue;
            }
            if ($child instanceof Token && ($child->text === '(' || $child->text === ')')) {
                continue;
            }
            $text = trim($child instanceof Node ? $child->toString() : $child->text);
            if ($text !== '') {
                return [$text, NameCodec::spanOf($child)];
            }
        }

        return [null, null];
    }

    /**
     * Extracts generated column storage (`VIRTUAL`/`STORED`), expression text, and expression span from a column definition node.
     *
     * @return array{?GeneratedStorage, ?string, ?Span}
     */
    public static function extractGeneratedInfo(Node $colNode): array
    {
        $spec = NameCodec::firstChild($colNode, ['field_spec']) ?? $colNode;
        $fieldDef = NameCodec::firstChild($spec, ['field_def']) ?? $spec;
        if (!self::hasDirectToken($fieldDef, 'AS')) {
            return [null, null, null];
        }
        $storage = NameCodec::hasKeyword($colNode, 'STORED') ? GeneratedStorage::Stored : GeneratedStorage::Virtual;
        $genFunc = NameCodec::firstChild($fieldDef, ['generated_column_func']);
        $exprNode = NameCodec::firstChild($genFunc ?? $fieldDef, ['expr']);
        if ($exprNode === null) {
            return [$storage, null, null];
        }

        return [$storage, trim($exprNode->toString()), NameCodec::spanOf($exprNode)];
    }

    /**
     * Parses a `references` CST node into a `ForeignKeyConstraint` with optional ON DELETE / ON UPDATE actions.
     *
     * @param list<string> $columns
     */
    public static function parseForeignKey(Node $refNode, array $columns, ?string $name, Span $span): ?ForeignKeyConstraint
    {
        $tableIdent = NameCodec::firstChild($refNode, ['table_ident']);
        if ($tableIdent === null) {
            return null;
        }
        $refTable = NameCodec::qualifiedTableName($tableIdent);
        $refColumns = [];
        $optRefList = NameCodec::firstChild($refNode, ['opt_ref_list']);
        if ($optRefList !== null) {
            $list = NameCodec::firstChild($optRefList, ['reference_list', 'ref_list']);
            if ($list !== null) {
                foreach (NameCodec::flattenList($list, ['ident']) as $id) {
                    $refColumns[] = NameCodec::ident($id);
                }
            }
        }
        [$onDelete, $onUpdate] = self::extractReferentialActions($refNode);

        return new ForeignKeyConstraint($name, $columns, $refTable, $refColumns, $onDelete, $onUpdate, $span);
    }

    /**
     * Parses `ON DELETE <action>` and `ON UPDATE <action>` clauses from a `references` CST node.
     *
     * @return array{?ReferentialAction, ?ReferentialAction}
     */
    public static function extractReferentialActions(Node $refNode): array
    {
        $onDelete = null;
        $onUpdate = null;
        $clause = NameCodec::firstChild($refNode, ['opt_on_update_delete']);
        if ($clause === null) {
            return [null, null];
        }
        $pending = null;
        foreach ($clause->children as $child) {
            if ($child instanceof Token) {
                $upper = strtoupper($child->text);
                if ($upper === 'DELETE' || $upper === 'UPDATE') {
                    $pending = $upper;
                }
                continue;
            }
            if ($child->name === 'delete_option' && $pending !== null) {
                $action = self::mapReferentialAction($child->toString());
                if ($pending === 'DELETE') {
                    $onDelete = $action;
                } else {
                    $onUpdate = $action;
                }
                $pending = null;
            }
        }

        return [$onDelete, $onUpdate];
    }

    /**
     * Maps a raw MySQL referential action string (`CASCADE`, `SET NULL`, `RESTRICT`, `NO ACTION`, `SET DEFAULT`) to `ReferentialAction`.
     */
    public static function mapReferentialAction(string $raw): ?ReferentialAction
    {
        $normalized = strtoupper(trim((string) preg_replace('/\s+/', ' ', $raw)));

        return match ($normalized) {
            'CASCADE' => ReferentialAction::Cascade,
            'SET NULL' => ReferentialAction::SetNull,
            'SET DEFAULT' => ReferentialAction::SetDefault,
            'RESTRICT' => ReferentialAction::Restrict,
            'NO ACTION' => ReferentialAction::NoAction,
            default => null,
        };
    }

    /**
     * Parses a `check_constraint` CST node into a `CheckConstraint`.
     */
    public static function parseCheckConstraint(Node $checkNode, ?string $name, Span $span): ?CheckConstraint
    {
        $exprNode = NameCodec::firstChild($checkNode, ['expr']);
        if ($exprNode === null) {
            return null;
        }

        return new CheckConstraint($name, trim($exprNode->toString()), NameCodec::spanOf($exprNode), $span);
    }

    /**
     * Extracts column names preserving original case from a `key_list_with_expression` or `key_list` child node.
     *
     * @return list<string>
     */
    public static function extractKeyColumnNames(Node $node): array
    {
        $cols = [];
        $list = NameCodec::firstChild($node, ['key_list_with_expression', 'key_list']);
        if ($list === null) {
            return [];
        }
        foreach (NameCodec::flattenList($list, ['key_part_with_expression', 'key_part']) as $part) {
            $kp = $part->name === 'key_part_with_expression' ? NameCodec::firstChild($part, ['key_part']) : $part;
            $ident = $kp !== null ? NameCodec::firstChild($kp, ['ident']) : null;
            if ($ident !== null) {
                $cols[] = NameCodec::ident($ident);
            }
        }

        return $cols;
    }

    /**
     * Extracts an optional `CONSTRAINT <name>` identifier from a constraint or attribute node.
     */
    public static function extractConstraintName(Node $node): ?string
    {
        $optName = NameCodec::firstChild($node, ['opt_constraint_name', 'opt_constraint']);
        if ($optName === null) {
            return null;
        }
        $ident = DdlBinder::findDescendant($optName, ['ident']);

        return $ident !== null ? NameCodec::ident($ident) : null;
    }

    /**
     * Extracts an optional index name from `opt_index_name_and_type` or `opt_ident` on a UNIQUE key definition.
     */
    public static function extractIndexAliasName(Node $constraint): ?string
    {
        $opt = NameCodec::firstChild($constraint, ['opt_index_name_and_type', 'opt_ident']);
        if ($opt === null) {
            return null;
        }
        $ident = DdlBinder::findDescendant($opt, ['ident']);

        return $ident !== null ? NameCodec::ident($ident) : null;
    }

    /**
     * Collects all `column_attribute` (8.0+) or `attribute` (5.6/5.7) nodes inside a column definition.
     *
     * @return list<Node>
     */
    public static function collectColumnAttributes(Node $colNode): array
    {
        $attrs = DdlBinder::findAllDescendants($colNode, ['column_attribute', 'attribute']);
        if ($attrs !== []) {
            return $attrs;
        }

        return [];
    }

    /**
     * Reports whether a column attribute is `KEY` or `PRIMARY KEY`, which both make the column the primary key.
     */
    public static function isPrimaryKeyAttribute(Node $attr): bool
    {
        return self::hasDirectToken($attr, 'KEY_SYM') && !self::hasDirectToken($attr, 'UNIQUE_SYM');
    }

    /**
     * Reports whether a column attribute is `NOT NULL`.
     */
    public static function isNotNullAttribute(Node $attr): bool
    {
        return NameCodec::firstChild($attr, ['not']) !== null && self::hasDirectToken($attr, 'NULL_SYM');
    }

    /**
     * Reports whether a node has a token of the given grammar name among its direct children.
     */
    public static function hasDirectToken(Node $node, string $name): bool
    {
        foreach (NameCodec::children($node) as $child) {
            if ($child instanceof Token && $child->name === $name) {
                return true;
            }
        }

        return false;
    }
}
