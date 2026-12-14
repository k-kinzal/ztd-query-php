<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\LoadData;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Platform\MySql\Statement;
use SqlSemantics\Span;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\MySql\Sql\Analysis\TokenDecoder;

/**
 * Reads the clauses of a LOAD DATA LOCAL statement from its syntax.
 *
 * Only `LOCAL` input is read: the client sends its own file, which is the file ZTD can read. Without `LOCAL` the
 * server reads a file on its own host, where `secure_file_priv` and the `FILE` privilege allow it, and no rewrite can
 * read that file, so such a statement is refused before anything else about it is looked at.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class LoadDataStatement
{
    /**
     * What a LOAD DATA without LOCAL is refused as.
     */
    public const SERVER_FILE = 'LOAD DATA without LOCAL cannot be simulated';

    private Node $load;

    /**
     * Reads the statement's literals and names with the given decoder.
     *
     * @throws UnsupportedSqlException When the statement is not LOAD DATA, loads XML, or reads a file on the server.
     */
    public function __construct(private Statement $statement, private TokenDecoder $decoder, private string $sql)
    {
        $load = $statement->tree()->find('load_stmt')[0] ?? null;
        if ($load === null || ($load->find('data_or_xml')[0]->tokens()[0]->name ?? '') !== 'DATA_SYM') {
            throw new UnsupportedSqlException($sql, 'Only LOAD DATA can be simulated');
        }
        $this->load = $load;
        if (!$this->has('opt_local')) {
            throw UnsupportedSqlException::notSimulated($sql, self::SERVER_FILE);
        }
    }

    /**
     * Returns the table the statement loads into.
     *
     * @throws UnsupportedSqlException
     */
    public function table(): string
    {
        foreach ($this->statement->tableReferences() as $reference) {
            if ($reference->writeTarget) {
                return $reference->name->name;
            }
        }
        throw new UnsupportedSqlException($this->sql, 'Cannot resolve LOAD DATA target');
    }

    /**
     * Returns the path of the file the statement reads.
     */
    public function file(): string
    {
        $token = ($this->load->find('TEXT_STRING_filesystem')[0] ?? null)?->firstToken();
        return $token === null ? '' : $this->decoder->string($token);
    }

    /**
     * Returns how the statement treats a row that collides on a key: REPLACE, or IGNORE.
     *
     * LOCAL input is read as IGNORE unless REPLACE is given, as MySQL cannot stop the client sending the rest of the
     * file.
     */
    public function duplicates(): string
    {
        return ($this->load->find('opt_duplicate')[0] ?? null)?->firstToken()?->name === 'REPLACE_SYM' ? 'REPLACE' : 'IGNORE';
    }

    /**
     * Refuses the clauses ZTD does not simulate: partitions and a character set to convert from.
     *
     * @throws UnsupportedSqlException
     */
    public function assertSimulated(): void
    {
        if ($this->has('opt_use_partition') || $this->has('use_partition')) {
            throw new UnsupportedSqlException($this->sql, 'LOAD DATA PARTITION cannot be simulated safely');
        }
        if ($this->has('opt_load_data_charset')) {
            throw new UnsupportedSqlException($this->sql, 'LOAD DATA CHARACTER SET conversion is not supported');
        }
    }

    /**
     * Returns how the file separates fields and lines.
     *
     * @throws UnsupportedSqlException When fields or lines have no terminator, or a field enclosure or escape is
     *     longer than one byte.
     */
    public function format(): InputFormat
    {
        $fields = $this->terms('field_term');
        $lines = $this->terms('line_term');
        $format = new InputFormat(
            $fields['TERMINATED'] ?? "\t",
            $fields['ENCLOSED'] ?? $fields['OPTIONALLY'] ?? '',
            $fields['ESCAPED'] ?? '\\',
            $lines['STARTING'] ?? '',
            $lines['TERMINATED'] ?? "\n",
        );
        if ($format->fieldTerminator === '' || $format->lineTerminator === '') {
            throw new UnsupportedSqlException($this->sql, 'LOAD DATA fixed-row input is not supported');
        }
        if (strlen($format->enclosure) > 1 || strlen($format->escape) > 1) {
            throw new UnsupportedSqlException($this->sql, 'LOAD DATA enclosure and escape must be single-byte values');
        }
        return $format;
    }

    /**
     * Returns the options of the field or line terminations, by the keyword each starts with.
     *
     * @return array<string, string>
     */
    public function terms(string $name): array
    {
        $terms = [];
        foreach ($this->load->find($name) as $term) {
            $tokens = $term->tokens();
            $value = $tokens[count($tokens) - 1] ?? null;
            if ($value !== null && $value->name === 'TEXT_STRING') {
                $terms[strtoupper($tokens[0]->text)] = $this->decoder->string($value);
            }
        }
        return $terms;
    }

    /**
     * Returns the number of lines to skip at the start of the file.
     */
    public function ignoredLines(): int
    {
        $count = ($this->load->find('opt_ignore_lines')[0] ?? null)?->tokens()[1] ?? null;
        return $count === null ? 0 : (int) TokenDecoder::integer($count->text);
    }

    /**
     * Returns what each field of a line is read into: a column, or a user variable as `@name`, or null when the
     * statement lists none.
     *
     * @return list<string>|null
     */
    public function targets(): ?array
    {
        $fields = $this->load->find('field_or_var');
        if ($fields === []) {
            return null;
        }
        $targets = [];
        foreach ($fields as $field) {
            $first = $field->firstToken();
            $last = $field->lastToken();
            if ($first === null || $last === null) {
                continue;
            }
            $targets[] = ($first->name === '@' ? '@' : '') . $this->identifier($last);
        }
        return $targets;
    }

    /**
     * Returns the expressions SET assigns, by column, with the user variables each reads.
     *
     * @return list<array{string, Span, list<array{Span, string}>}>
     */
    public function assignments(): array
    {
        $assignments = [];
        foreach ($this->load->find('load_data_set_elem') as $element) {
            $parts = StatementTokens::children($element);
            $column = $parts[0] ?? null;
            $value = $parts[2] ?? null;
            $name = $column instanceof Node ? $column->lastToken() : null;
            if ($name === null || !$value instanceof Node) {
                continue;
            }
            $variables = [];
            foreach ($value->find('rvalue_system_or_user_variable') as $variable) {
                $tokens = $variable->tokens();
                if (count($tokens) === 2 && $tokens[0]->name === '@') {
                    $variables[] = [StatementTokens::span($variable), strtolower($this->identifier($tokens[1]))];
                }
            }
            $assignments[] = [$this->decoder->name($name), StatementTokens::span($value), $variables];
        }
        return $assignments;
    }

    /**
     * Answers whether the statement holds a clause, given by its grammar name, that is not empty.
     */
    public function has(string $name): bool
    {
        foreach ($this->load->find($name) as $node) {
            if ($node->tokens() !== []) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns the name a token spells, quoted or not; a user variable may be named by a string.
     */
    public function identifier(Token $token): string
    {
        return $token->name === 'TEXT_STRING' ? $this->decoder->string($token) : $this->decoder->name($token);
    }
}
