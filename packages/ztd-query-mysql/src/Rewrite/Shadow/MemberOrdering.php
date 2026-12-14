<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\Shadow;

use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Platform\MySql\Statement;
use SqlSemantics\Span;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;

/**
 * Orders ENUM and SET columns of shadowed tables by their members, as MySQL orders them.
 *
 * MySQL sorts an ENUM column by the position of its value among the members, and a SET column by the number whose
 * bits are its members. A shadow CTE holds the values as strings, which sort by their text. An ORDER BY item that is
 * such a column, directly or through a derived table or CTE, is therefore ordered by the position or by the bits
 * instead. Comparisons are left alone: MySQL
 * compares these columns with strings as strings.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class MemberOrdering
{
    /**
     * Binds the shadowed relations.
     */
    public function __construct(private ShadowRelations $relations)
    {
    }

    /**
     * Returns the edits that order each ENUM or SET column of a shadowed table by its members.
     *
     * @return list<array{Span, string}>
     */
    public function edits(Statement $statement, SourceText $source, StatementTokens $tokens): array
    {
        $edits = [];
        foreach ($tokens->nodes('order_expr') as $item) {
            $expression = StatementTokens::children($item)[0] ?? null;
            if ($expression === null) {
                continue;
            }
            $span = StatementTokens::span($expression);
            $column = $this->columnAt($statement, $span);
            $members = $column?->column?->type->enumValues ?? [];
            if ($column === null || $members === []) {
                continue;
            }
            $text = $source->slice($span);
            $edits[] = [$span, $this->isSet($column) ? $this->bits($text, $members) : $this->position($text, $members)];
        }
        return $edits;
    }

    /**
     * Returns the column the expression at the span is, or null when it is anything else.
     *
     * The column is one of a shadowed table, or one of a derived table or CTE, whose type carries the members of
     * the column it selects: every relation of a rewritten statement reads the shadow, where the values are strings.
     */
    public function columnAt(Statement $statement, Span $span): ?ColumnReference
    {
        foreach ($statement->columnReferencesIn($span) as $column) {
            $table = $column->table?->name->name;
            if ($column->span->equals($span) && ($table === null || $this->relations->columns($table) !== null)) {
                return $column;
            }
        }
        return null;
    }

    /**
     * Answers whether the column's declared type is SET, whose members are bits, rather than ENUM.
     */
    public function isSet(ColumnReference $column): bool
    {
        $declared = strtoupper(ltrim($column->column->type->declaredType ?? '', " \n\r\t\v\x00"));
        return str_starts_with($declared, 'SET');
    }

    /**
     * Returns the position of the value among the members, counted from 1, and 0 for any other value.
     *
     * @param list<string> $members
     */
    public function position(string $column, array $members): string
    {
        return 'FIELD(' . $column . ', ' . implode(', ', array_map(self::literal(...), $members)) . ')';
    }

    /**
     * Returns the number whose bits are the members the value holds.
     *
     * @param list<string> $members
     */
    public function bits(string $column, array $members): string
    {
        $terms = [];
        foreach ($members as $index => $member) {
            $terms[] = 'IF(FIND_IN_SET(' . self::literal($member) . ', ' . $column . ') > 0, ' . (2 ** $index) . ', 0)';
        }
        return '(' . implode(' + ', $terms) . ')';
    }

    /**
     * Writes a string literal that reads the same under every `sql_mode`.
     */
    public static function literal(string $value): string
    {
        return "X'" . bin2hex($value) . "'";
    }
}
