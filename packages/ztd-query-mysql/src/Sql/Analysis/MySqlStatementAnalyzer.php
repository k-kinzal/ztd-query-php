<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Sql\Analysis;

use SqlParser\Lexer\ParameterSyntax;
use SqlParser\MySql\MySqlParser;
use SqlParser\MySql\SqlMode;
use SqlParser\Resource\VersionRegistry;
use SqlSemantics\AnalysisContext;
use SqlSemantics\AnalysisException;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\ParameterStyle;
use SqlSemantics\Platform\MySql\Contract\SearchPath;
use SqlSemantics\Platform\MySql\Mode;
use SqlSemantics\Platform\MySql\Semantics;
use SqlSemantics\Platform\MySql\Statement;

/**
 * Reads MySQL statements with the MySQL grammar through SQL Semantics.
 *
 * Every decision ZTD takes about a statement (its kind, the tables it reads, its clauses and their spans)
 * comes from the analysis this class returns, never from scanning the SQL text.
 *
 * Statements are read with the grammar of the server's release, under the parts of its `sql_mode` that change
 * how text is read, and with its current database as the one unqualified table names belong to. Both `?` and
 * `:name` are parameters, as PDO accepts both.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class MySqlStatementAnalyzer
{
    /**
     * @var array<string, Semantics>
     */
    private static array $shared = [];

    /**
     * @var array<string, MySqlParser>
     */
    private static array $parsers = [];

    private Semantics $semantics;

    private ?string $database = null;

    private ?string $release;

    private string $sqlMode;

    /**
     * Reads statements with the grammar of the given server release, session mode and current database.
     *
     * The release is a server version such as `8.0.36`; without one, the default grammar of SQL Semantics is used.
     * The session's `sql_mode`, as the server reports it, is kept whole for what depends on more than how text is
     * read, such as whether a value that does not fit its column is refused.
     */
    public function __construct(?string $serverVersion = null, private ?Mode $mode = null, ?string $database = null, ?string $sqlMode = null)
    {
        $this->sqlMode = $sqlMode ?? $mode?->toString() ?? '';
        $this->release = self::release($serverVersion);
        $this->useDatabase($database);
    }

    /**
     * Reads the statements that follow in another current database, or in none, as the session that switched to it
     * does.
     */
    public function useDatabase(?string $database): void
    {
        $database = $database === '' ? null : $database;
        $this->database = $database;
        $key = ($this->release ?? '') . '|' . ($this->mode?->toString() ?? '') . '|' . ($database ?? '');
        $this->semantics = self::$shared[$key] ??= new Semantics(
            $this->release,
            $this->mode,
            ParameterStyle::Named,
            $database === null ? null : new SearchPath($database),
        );
    }

    /**
     * Returns the current database the statements are read in, or null when there is none.
     */
    public function database(): ?string
    {
        return $this->database;
    }

    /**
     * Returns the session's `sql_mode`, as the server reported it, or the mode statements are read with when the
     * server did not say.
     */
    public function sqlMode(): string
    {
        return $this->sqlMode;
    }

    /**
     * Returns the semantics the statements are read with.
     */
    public function semantics(): Semantics
    {
        return $this->semantics;
    }

    /**
     * Returns the decoder of single tokens under the session mode the statements are read with.
     */
    public function decoder(): TokenDecoder
    {
        return new TokenDecoder(!$this->semantics->profile()->lexical->noBackslashEscapes);
    }

    /**
     * Returns the parser of the grammar and mode the statements are read with, reading `?` and `:name` parameters.
     */
    public function parser(): MySqlParser
    {
        $profile = $this->semantics->profile();
        $lexical = $profile->lexical;
        return self::$parsers[$profile->grammar->value . '|' . $lexical->toString()] ??= new MySqlParser(
            $profile->grammar->value,
            new SqlMode($lexical->ansiQuotes, $lexical->pipesAsConcat, $lexical->highNotPrecedence, $lexical->noBackslashEscapes, $lexical->ignoreSpace),
            new VersionRegistry(),
            ParameterSyntax::Named,
        );
    }

    /**
     * Returns the grammar release closest to a server version, or null when there is no version to read.
     *
     * A server is read with the grammar of its own minor release; a patch release with the newest patch grammar of
     * that minor release, and a release newer than every grammar with the newest grammar.
     */
    public static function release(?string $serverVersion): ?string
    {
        if ($serverVersion === null || preg_match('/^(\d+)\.(\d+)/', $serverVersion, $match) !== 1) {
            return null;
        }
        $wanted = [(int) $match[1], (int) $match[2]];
        $chosen = null;
        foreach (GrammarRelease::cases() as $release) {
            [$major, $minor] = array_map('intval', explode('.', substr($release->value, strlen('mysql-'))));
            if ([$major, $minor] <= $wanted) {
                $chosen = $release->value;
            }
        }
        return $chosen;
    }

    /**
     * Reads one statement against the given context, keeping its diagnostics instead of throwing.
     *
     * Returns null when the text is not one statement of the MySQL grammar: when it holds no statement, more
     * than one, or text the grammar rejects.
     */
    public function analyze(string $sql, ?AnalysisContext $context = null): ?Statement
    {
        try {
            $statement = $this->semantics->inspect($sql, $context);
        } catch (AnalysisException) {
            return null;
        }
        return (new StatementText($statement))->body() === null ? null : $statement;
    }

    /**
     * Returns why the analysis of a text stopped, or null when it did not stop.
     *
     * The reason is SQL Semantics' own: a syntax error, or something in the statement it cannot bind. ZTD passes it
     * on without reading it.
     */
    public function failure(string $sql, ?AnalysisContext $context = null): ?AnalysisException
    {
        try {
            $this->semantics->inspect($sql, $context);
        } catch (AnalysisException $exception) {
            return $exception;
        }
        return null;
    }

    /**
     * Splits a script into its statements, each without the semicolon that ends it.
     *
     * Empty statements are dropped. A script the grammar cannot split is returned whole, so that reading it
     * reports the syntax error.
     *
     * @return list<string>
     */
    public function split(string $sql): array
    {
        try {
            $pieces = $this->semantics->split($sql);
        } catch (AnalysisException) {
            return [$sql];
        }
        $statements = [];
        foreach ($pieces as $piece) {
            $statement = $this->analyze($piece);
            if ($statement === null) {
                if ($this->hasTokens($piece)) {
                    $statements[] = $piece;
                }
                continue;
            }
            $statements[] = (new StatementText($statement))->withoutTerminator();
        }
        return $statements;
    }

    /**
     * Answers whether a piece of a script holds anything but comments, whitespace and terminators.
     */
    public function hasTokens(string $piece): bool
    {
        try {
            return (new StatementText($this->semantics->inspect($piece)))->body() !== null;
        } catch (AnalysisException) {
            return true;
        }
    }
}
