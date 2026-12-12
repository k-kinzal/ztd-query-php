<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Postgres\Connection\Parameter;

use SqlParser\Lexer\SourceException;
use SqlParser\PostgreSql\PostgreSqlParser;
use ZtdQuery\Platform\ParameterBindingCompiler;

/**
 * Binds the parameters of a rewritten PostgreSQL statement through PDO.
 *
 * The rewriter numbers PDO's positional `?` placeholders as `$1`, `$2`, ... before it reads a statement,
 * so every `?` left in the rewritten SQL belongs to an operator. Read with the PostgreSQL lexer, each
 * `$n` becomes the named placeholder `:__ztd_pdo_n` bound to the n-th positional value, and each `?` of
 * an operator is written `??`, which PDO sends to the server as `?`. Strings, quoted identifiers,
 * dollar-quoted bodies and comments are left as they are.
 *
 * @visibility ZtdQuery\Platform\Postgres
 */
final class PgSqlPdoParameterBindingCompiler implements ParameterBindingCompiler
{
    private static ?PostgreSqlParser $lexer = null;

    /**
     * Binds PDO placeholders using the PostgreSQL lexical rules.
     *
     * @param array<int|string, mixed>|null $params
     *
     * @return array{sql: string, params: array<int|string, mixed>|null}
     */
    public function compile(string $sql, ?array $params): array
    {
        try {
            $tokens = (self::$lexer ??= new PostgreSqlParser())->tokenize($sql);
        } catch (SourceException) {
            return ['sql' => $sql, 'params' => $params];
        }
        $compiled = '';
        $offset = 0;
        $positions = [];
        foreach ($tokens as $token) {
            $replacement = null;
            if ($token->name === 'PARAM') {
                $position = (int) substr($token->text, 1);
                if ($position >= 1) {
                    $positions[$position] = $position;
                    $replacement = ':__ztd_pdo_' . $position;
                }
            } elseif ($token->name === 'Op' && str_contains($token->text, '?')) {
                $replacement = str_replace('?', '??', $token->text);
            }
            if ($replacement === null) {
                continue;
            }
            $compiled .= substr($sql, $offset, $token->offset - $offset) . $replacement;
            $offset = $token->offset + strlen($token->text);
        }
        $compiled .= substr($sql, $offset);
        if ($positions === [] || $params === null) {
            return ['sql' => $compiled, 'params' => $params];
        }
        $mapped = [];
        foreach ($positions as $position) {
            if (array_key_exists($position - 1, $params)) {
                $mapped['__ztd_pdo_' . $position] = $params[$position - 1];
            }
        }

        return ['sql' => $compiled, 'params' => $mapped];
    }
}
