<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Shadow\Mutation\Upsert;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Clause\UpsertClause;
use SqlSemantics\Platform\MySql\Statement;
use SqlSemantics\Span;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\MySql\Sql\Analysis\TokenDecoder;
use ZtdQuery\Shadow\Mutation\UpsertColumnSource;
use ZtdQuery\Shadow\Mutation\UpsertExpression;
use ZtdQuery\Shadow\Mutation\UpsertExpressionKind;

/**
 * Reads the assignments of ON DUPLICATE KEY UPDATE as expressions ZTD can evaluate itself.
 *
 * When one statement inserts two rows that collide on a key, the second collides with a row the statement wrote,
 * which the database never saw; its assignments are evaluated by ZTD. Literals, columns of the existing row, columns
 * of the incoming row (the row alias and `VALUES(col)`), parentheses, unary `+`, `-` and `NOT`, arithmetic,
 * comparisons, `AND` and `OR` can be; any other expression cannot, and makes such a statement unsupported.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class UpsertExpressions
{
    private const BINARY = [
        '+' => UpsertExpressionKind::Add,
        '-' => UpsertExpressionKind::Subtract,
        '*' => UpsertExpressionKind::Multiply,
        '/' => UpsertExpressionKind::Divide,
        '%' => UpsertExpressionKind::Modulo,
        'MOD_SYM' => UpsertExpressionKind::Modulo,
        'EQ' => UpsertExpressionKind::Equal,
        'NE' => UpsertExpressionKind::NotEqual,
        'LT' => UpsertExpressionKind::Less,
        'LE' => UpsertExpressionKind::LessOrEqual,
        'GT_SYM' => UpsertExpressionKind::Greater,
        'GE' => UpsertExpressionKind::GreaterOrEqual,
        'AND_SYM' => UpsertExpressionKind::And,
        'AND_AND_SYM' => UpsertExpressionKind::And,
        'OR_SYM' => UpsertExpressionKind::Or,
        'OR2_SYM' => UpsertExpressionKind::Or,
    ];

    private const UNARY = [
        '+' => UpsertExpressionKind::UnaryPlus,
        '-' => UpsertExpressionKind::UnaryMinus,
        'NOT_SYM' => UpsertExpressionKind::Not,
        '!' => UpsertExpressionKind::Not,
    ];

    private TokenDecoder $decoder;

    /**
     * Binds the statement, its ON DUPLICATE KEY UPDATE clause and the table it writes.
     */
    public function __construct(
        private Statement $statement,
        private UpsertClause $upsert,
        private string $tableName,
        private string $sql,
        ?TokenDecoder $decoder = null,
    ) {
        $this->decoder = $decoder ?? new TokenDecoder();
    }

    /**
     * Returns the expression at a span, or null when ZTD cannot evaluate it.
     */
    public function at(Span $span): ?UpsertExpression
    {
        foreach ((new StatementTokens($this->statement))->nodes('expr') as $node) {
            if (StatementTokens::span($node)->equals($span)) {
                try {
                    return $this->expression($node);
                } catch (UnsupportedSqlException) {
                    return null;
                }
            }
        }
        return null;
    }

    /**
     * Reads one node of an expression.
     *
     * @throws UnsupportedSqlException
     */
    public function expression(Node $node): UpsertExpression
    {
        $children = StatementTokens::children($node);
        if (count($children) === 1 && $children[0] instanceof Node) {
            return in_array($children[0]->name, ['simple_ident', 'simple_ident_q'], true)
                ? $this->column(StatementTokens::span($children[0]))
                : $this->expression($children[0]);
        }
        if (count($children) === 1 && $children[0] instanceof Token) {
            return $this->literal($children[0]);
        }
        return $this->composite($children) ?? throw $this->unsupported();
    }

    /**
     * Reads a node made of more than one part.
     *
     * @param list<Node|Token> $children
     * @throws UnsupportedSqlException
     */
    public function composite(array $children): ?UpsertExpression
    {
        [$first, $second, $third] = [$children[0] ?? null, $children[1] ?? null, $children[2] ?? null];
        if (count($children) === 2 && $first instanceof Token && isset(self::UNARY[$first->name]) && $second instanceof Node) {
            return UpsertExpression::unary(self::UNARY[$first->name], $this->expression($second));
        }
        if (count($children) === 4 && $first instanceof Token && $first->name === 'VALUES' && $third instanceof Node) {
            return UpsertExpression::column(UpsertColumnSource::Incoming, $this->columnName(StatementTokens::span($third)));
        }
        return count($children) === 3 ? $this->ternary($first, $second, $third) : null;
    }

    /**
     * Reads a production of three children: a parenthesized expression or a binary operation.
     *
     * @throws UnsupportedSqlException
     */
    public function ternary(Node|Token|null $first, Node|Token|null $second, Node|Token|null $third): ?UpsertExpression
    {
        if ($first instanceof Token && $first->name === '(' && $second instanceof Node) {
            return $this->expression($second);
        }
        $operator = $second instanceof Node ? ($second->tokens()[0] ?? null) : $second;
        if ($first instanceof Node && $operator instanceof Token && isset(self::BINARY[$operator->name]) && $third instanceof Node) {
            return UpsertExpression::binary(self::BINARY[$operator->name], $this->expression($first), $this->expression($third));
        }
        return null;
    }

    /**
     * Reads a literal.
     *
     * @throws UnsupportedSqlException
     */
    public function literal(Token $token): UpsertExpression
    {
        if (!in_array($token->name, ['TEXT_STRING', 'NUM', 'LONG_NUM', 'ULONGLONG_NUM', 'DECIMAL_NUM', 'FLOAT_NUM', 'NULL_SYM', 'TRUE_SYM', 'FALSE_SYM'], true)) {
            throw $this->unsupported();
        }
        return UpsertExpression::literal($this->decoder->literal($token));
    }

    /**
     * Reads a column: of the incoming row when it names the row alias, else of the existing row.
     *
     * @throws UnsupportedSqlException
     */
    public function column(Span $span): UpsertExpression
    {
        $column = $this->statement->columnReferencesIn($span)[0] ?? null;
        if ($column === null) {
            throw $this->unsupported();
        }
        $name = $column->column->name ?? $column->name;
        $alias = $this->upsert->rowAlias;
        if ($column->qualifier !== null && $alias !== null && strcasecmp($column->qualifier, $alias) === 0) {
            return UpsertExpression::column(UpsertColumnSource::Incoming, $name);
        }
        foreach ($this->upsert->rowAliasColumns as $aliasColumn) {
            if ($column->qualifier === null && strcasecmp($aliasColumn, $column->name) === 0) {
                return UpsertExpression::column(UpsertColumnSource::Incoming, $name);
            }
        }
        if ($column->qualifier !== null && strcasecmp($column->qualifier, $this->tableName) !== 0) {
            throw $this->unsupported();
        }
        return UpsertExpression::column(UpsertColumnSource::Existing, $name);
    }

    /**
     * Returns the name of the column a reference binds to.
     *
     * @throws UnsupportedSqlException
     */
    public function columnName(Span $span): string
    {
        $column = $this->statement->columnReferencesIn($span)[0] ?? null;
        return $column === null ? throw $this->unsupported() : ($column->column->name ?? $column->name);
    }

    /**
     * Returns the exception for an expression ZTD cannot evaluate.
     */
    public function unsupported(): UnsupportedSqlException
    {
        return new UnsupportedSqlException($this->sql, 'Unsupported UPSERT expression');
    }
}
