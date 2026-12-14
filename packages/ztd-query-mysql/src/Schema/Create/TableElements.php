<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Schema\Create;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;

/**
 * The columns, keys and constraints a `CREATE TABLE` declares, read from its parse tree in the order it declares them.
 *
 * A key is read as MySQL lists it: a `PRIMARY KEY`, `KEY` or `UNIQUE` attribute of a column is a key of that column,
 * where the column is declared. A key's name is the name it is given, or null when MySQL generates one: `PRIMARY` for
 * a primary key; for a `UNIQUE` key the index name, else the constraint name; for an `INDEX`, `FULLTEXT` or `SPATIAL`
 * key the index name; for a foreign key the constraint name. A key part that is an expression (a functional key part)
 * has no column name.
 *
 * MySQL creates an index for each foreign key, listed just before it, unless another key can serve it: it is
 * named by the `CONSTRAINT` name, else by the index name `FOREIGN KEY name (...)` gives, else after its first
 * column. It is listed here as a generated index. MySQL 9.0 and later also make a foreign key of a column's
 * `REFERENCES` attribute, listed after the column's other keys; earlier releases ignore the attribute.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class TableElements
{
    /**
     * @param list<array{name: string, visible: bool, node: Node}> $columns
     * @param list<array{type: string, name: ?string, columns: list<?string>, node: Node, generated: bool}> $keys
     * @param list<array{name: ?string, column: ?string, node: Node}> $checks
     */
    public function __construct(
        public readonly array $columns,
        public readonly array $keys,
        public readonly array $checks,
    ) {
    }

    /**
     * Reads the elements of a `table_element_list` node, taking the `REFERENCES` attribute of a column for a foreign
     * key when asked to, as MySQL 9.0 and later do.
     */
    public static function of(Node $list, bool $columnReferences = false): self
    {
        $columns = [];
        $keys = [];
        $checks = [];
        foreach ($list->find('table_element') as $element) {
            $definition = $element->children[0] ?? null;
            if (!$definition instanceof Node) {
                continue;
            }
            if ($definition->name === 'column_def') {
                $name = self::name(self::child($definition, 'ident')) ?? '';
                $columns[] = ['name' => $name, 'visible' => self::visible($definition), 'node' => $definition];
                foreach ($definition->find('column_attribute') as $attribute) {
                    $check = self::child($attribute, 'check_constraint');
                    if ($check !== null) {
                        $checks[] = ['name' => self::constraintName($attribute), 'column' => $name, 'node' => $check];
                    } elseif (self::token($attribute, 'UNIQUE_SYM') !== null) {
                        $keys[] = ['type' => 'unique', 'name' => null, 'columns' => [$name], 'node' => $attribute, 'generated' => false];
                    } elseif (self::token($attribute, 'KEY_SYM') !== null) {
                        $keys[] = ['type' => 'primary', 'name' => 'PRIMARY', 'columns' => [$name], 'node' => $attribute, 'generated' => false];
                    }
                }
                $references = self::child($definition, 'opt_references');
                if ($columnReferences && $references !== null && self::child($references, 'references') !== null) {
                    $keys[] = ['type' => 'index', 'name' => null, 'columns' => [$name], 'node' => $references, 'generated' => true];
                    $keys[] = ['type' => 'foreign', 'name' => null, 'columns' => [$name], 'node' => $references, 'generated' => false];
                }
                continue;
            }
            if ($definition->name !== 'table_constraint_def') {
                continue;
            }
            $check = self::child($definition, 'check_constraint');
            if ($check !== null) {
                $checks[] = ['name' => self::constraintName($definition), 'column' => null, 'node' => $check];
                continue;
            }
            $type = self::keyType($definition);
            $parts = self::keyColumns($definition);
            if ($type === 'foreign') {
                $index = self::constraintName($definition) ?? self::foreignIndexName($definition);
                $keys[] = ['type' => 'index', 'name' => $index, 'columns' => $parts, 'node' => $definition, 'generated' => true];
            }
            $keys[] = ['type' => $type, 'name' => self::keyName($definition), 'columns' => $parts, 'node' => $definition, 'generated' => false];
        }

        return new self($columns, $keys, $checks);
    }

    /**
     * Answers whether a column is declared that its last `VISIBLE` or `INVISIBLE` attribute does not hide.
     */
    public function hasVisibleColumn(): bool
    {
        foreach ($this->columns as $column) {
            if ($column['visible']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Answers whether a column's last `VISIBLE` or `INVISIBLE` attribute leaves it visible.
     */
    public static function visible(Node $column): bool
    {
        $visibility = $column->find('visibility');
        $last = $visibility === [] ? null : $visibility[count($visibility) - 1];

        return $last?->firstToken()?->name !== 'INVISIBLE_SYM';
    }

    /**
     * Returns the kind of a key a `table_constraint_def` declares: `primary`, `unique`, `index`, `fulltext`,
     * `spatial` or `foreign`.
     */
    public static function keyType(Node $definition): string
    {
        $type = self::child($definition, 'constraint_key_type');
        if ($type !== null) {
            return self::token($type, 'PRIMARY_SYM') !== null ? 'primary' : 'unique';
        }

        return match (true) {
            self::token($definition, 'FOREIGN') !== null => 'foreign',
            self::token($definition, 'FULLTEXT_SYM') !== null => 'fulltext',
            self::token($definition, 'SPATIAL_SYM') !== null => 'spatial',
            default => 'index',
        };
    }

    /**
     * Returns the name of the key a `table_constraint_def` declares, or null when MySQL generates it; for a foreign
     * key, the constraint name.
     */
    public static function keyName(Node $definition): ?string
    {
        $type = self::keyType($definition);
        if ($type === 'primary') {
            return 'PRIMARY';
        }
        if ($type === 'foreign') {
            return self::constraintName($definition);
        }
        $index = self::child($definition, 'opt_index_name_and_type') ?? $definition;
        $name = self::name(self::child($index, 'opt_ident'));

        return $name ?? ($type === 'unique' ? self::constraintName($definition) : null);
    }

    /**
     * Returns the index name a `FOREIGN KEY` gives, or null when it gives none.
     */
    public static function foreignIndexName(Node $definition): ?string
    {
        return self::name(self::child($definition, 'opt_ident'));
    }

    /**
     * Returns the column each part of a key names, or null for a part that is an expression.
     *
     * @return list<?string>
     */
    public static function keyColumns(Node $definition): array
    {
        $columns = [];
        foreach (self::keyParts($definition) as $part) {
            $keyPart = $part->name === 'key_part' ? $part : self::child($part, 'key_part');
            $columns[] = $keyPart === null ? null : self::name(self::child($keyPart, 'ident'));
        }

        return $columns;
    }

    /**
     * Returns the parts of a key a `table_constraint_def` declares, in order: `key_part_with_expression` nodes, or
     * `key_part` nodes for a foreign key.
     *
     * @return list<Node>
     */
    public static function keyParts(Node $definition): array
    {
        $list = self::child($definition, 'key_list_with_expression') ?? self::child($definition, 'key_list');
        if ($list === null) {
            return [];
        }
        $parts = $list->find('key_part_with_expression');

        return $parts !== [] ? $parts : $list->find('key_part');
    }

    /**
     * Returns the columns a `references` node names in the referenced table.
     *
     * @return list<string>
     */
    public static function referencedColumns(?Node $references): array
    {
        $list = $references === null ? null : self::child($references, 'opt_ref_list');
        $columns = [];
        foreach ($list?->find('ident') ?? [] as $ident) {
            $columns[] = self::name($ident) ?? '';
        }

        return $columns;
    }

    /**
     * Answers whether the table's engine keeps foreign keys: InnoDB, the default engine, does; a table that names
     * another engine (`ENGINE = MyISAM`) keeps none, and MySQL ignores its foreign keys.
     */
    public static function keepsForeignKeys(Node $statement): bool
    {
        foreach ($statement->find('create_table_option') as $option) {
            $engine = self::token($option, 'ENGINE_SYM');
            $name = $option->find('ident_or_text')[0] ?? null;
            if ($engine !== null && $name !== null && strcasecmp(self::name($name) ?? '', 'InnoDB') !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns the name `CONSTRAINT name` gives, or null when the element gives none.
     */
    public static function constraintName(Node $element): ?string
    {
        $constraint = self::child($element, 'opt_constraint_name');

        return $constraint === null ? null : self::name(self::child($constraint, 'opt_ident') ?? self::child($constraint, 'ident'));
    }

    /**
     * Returns the name an `ident`, `opt_ident` or `ident_or_text` node holds, without its quotes, or null for an
     * empty node.
     */
    public static function name(?Node $node): ?string
    {
        $text = $node?->lastToken()?->text;
        if ($text === null) {
            return null;
        }
        if (strlen($text) >= 2 && $text[0] === "'" && str_ends_with($text, "'")) {
            return str_replace("''", "'", substr($text, 1, -1));
        }

        return CheckConstraints::unquoted($text);
    }

    /**
     * Returns the first child node of a node with the given name.
     */
    public static function child(Node $node, string $name): ?Node
    {
        foreach ($node->children as $child) {
            if ($child instanceof Node && $child->name === $name) {
                return $child;
            }
        }

        return null;
    }

    /**
     * Returns a token of the given kind that is a child of the node or of one of its child nodes that are not
     * constructs of their own.
     */
    public static function token(Node $node, string $name): ?Token
    {
        foreach ($node->children as $child) {
            if ($child instanceof Token && $child->name === $name) {
                return $child;
            }
            if ($child instanceof Node && in_array($child->name, ['opt_primary', 'opt_key_or_index', 'key_or_index'], true)) {
                $found = self::token($child, $name);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }
}
