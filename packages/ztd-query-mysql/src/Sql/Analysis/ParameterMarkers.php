<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Sql\Analysis;

use SqlParser\Lexer\SourceException;
use SqlParser\Lexer\Token;
use ZtdQuery\Exception\UnsupportedSqlException;

/**
 * Writes the parameter markers of a rewritten statement back as `?`, each binding the value it bound as written.
 *
 * MySQL has no numbered parameter: the n-th `?` of a statement binds the n-th value. {@see SourceText} reads each
 * `?` as a marker naming its position, so that a rewrite may move it. When the rewrite keeps the markers in their
 * order, each is written back as `?`. Otherwise the values are bound once, in their order, by a CTE in front of the
 * statement, and each marker reads its value from that CTE.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class ParameterMarkers
{
    private const PREFIX = ':__ztd_p';
    private const CTE = '`__ztd_params`';

    /**
     * Reads the rewritten statement with the analyzer's grammar and mode.
     */
    public function __construct(private MySqlStatementAnalyzer $analyzer)
    {
    }

    /**
     * Returns the marker that stands for the positional parameter at a position, counted from 1.
     */
    public static function marker(int $position): string
    {
        return self::PREFIX . $position;
    }

    /**
     * Returns the statement with its markers written back as `?`, binding the given number of values in order.
     *
     * @throws UnsupportedSqlException When a value has to be read from the CTE where MySQL takes only a literal.
     */
    public function restore(string $sql, int $count): string
    {
        if ($count === 0) {
            return $sql;
        }
        try {
            $tokens = $this->analyzer->parser()->tokenize($sql);
        } catch (SourceException $exception) {
            throw new UnsupportedSqlException($sql, 'Cannot bind the parameters of the rewritten statement', $exception);
        }
        $markers = [];
        foreach ($tokens as $token) {
            $position = $this->position($token);
            if ($position !== null) {
                $markers[] = [$token, $position];
            }
        }
        if (array_column($markers, 1) === range(1, $count)) {
            return $this->replaced($sql, array_map(static fn (array $marker): array => [$marker[0], '?'], $markers));
        }
        return $this->hoisted($sql, $markers, $count);
    }

    /**
     * Binds every value once in a CTE in front of the statement, and reads each marker from it.
     *
     * @param list<array{Token, int}> $markers
     * @throws UnsupportedSqlException
     */
    public function hoisted(string $sql, array $markers, int $count): string
    {
        $this->assertNotInLimit($sql);
        $replacements = array_map(
            static fn (array $marker): array => [$marker[0], '(SELECT `__ztd_p' . $marker[1] . '` FROM ' . self::CTE . ')'],
            $markers,
        );
        $values = array_map(static fn (int $position): string => '? AS `__ztd_p' . $position . '`', range(1, $count));
        $cte = self::CTE . ' AS (SELECT ' . implode(', ', $values) . ')';
        $body = $this->replaced($sql, $replacements);
        $tokens = $this->analyzer->parser()->tokenize($body);
        $first = $tokens[0] ?? null;
        if ($first?->name !== 'WITH') {
            return 'WITH ' . $cte . "\n" . $body;
        }
        $after = ($tokens[1] ?? null)?->name === 'RECURSIVE_SYM' ? $tokens[1] : $first;
        return substr($body, 0, $after->end()) . ' ' . $cte . ',' . substr($body, $after->end());
    }

    /**
     * Refuses a statement that would read a value from the CTE in LIMIT, which takes only a literal or a parameter.
     *
     * @throws UnsupportedSqlException
     */
    public function assertNotInLimit(string $sql): void
    {
        try {
            $tree = $this->analyzer->parser()->parse($sql);
        } catch (SourceException $exception) {
            throw new UnsupportedSqlException($sql, 'Cannot bind the parameters of the rewritten statement', $exception);
        }
        foreach ($tree->find('limit_option') as $limit) {
            foreach ($limit->tokens() as $token) {
                if ($this->position($token) !== null) {
                    throw new UnsupportedSqlException($sql, 'A LIMIT parameter that the rewrite moves');
                }
            }
        }
    }

    /**
     * Returns the position a marker token names, or null for any other token.
     */
    public function position(Token $token): ?int
    {
        if ($token->name !== 'PARAM_MARKER' || !str_starts_with($token->text, self::PREFIX)) {
            return null;
        }
        $position = filter_var(substr($token->text, strlen(self::PREFIX)), FILTER_VALIDATE_INT);
        return $position === false ? null : $position;
    }

    /**
     * Replaces tokens, given in text order, by other text.
     *
     * @param list<array{Token, string}> $replacements
     */
    public function replaced(string $sql, array $replacements): string
    {
        foreach (array_reverse($replacements) as [$token, $text]) {
            $sql = substr_replace($sql, $text, $token->offset, strlen($token->text));
        }
        return $sql;
    }
}
