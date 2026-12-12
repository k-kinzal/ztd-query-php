<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder\Ddl;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;

/**
 * Reads the attributes of a MySQL column definition: `column_attribute` (8.0+) or `attribute` (5.6/5.7) nodes.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class ColumnAttributes
{
    /**
     * Collects all `column_attribute` (8.0+) or `attribute` (5.6/5.7) nodes inside a column definition.
     *
     * @return list<Node>
     */
    public static function collect(Node $colNode): array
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
    public static function isPrimaryKey(Node $attr): bool
    {
        return self::hasDirectToken($attr, 'KEY_SYM') && !self::hasDirectToken($attr, 'UNIQUE_SYM');
    }

    /**
     * Reports whether a column attribute is `NOT NULL`.
     */
    public static function isNotNull(Node $attr): bool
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
