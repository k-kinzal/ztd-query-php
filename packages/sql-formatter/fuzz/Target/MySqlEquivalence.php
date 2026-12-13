<?php

declare(strict_types=1);

namespace Fuzz\Target;

use Closure;
use Error;
use PDO;
use PDOException;
use SqlFormatter\Core\FormattingException;
use SqlFormatter\Core\Style;
use SqlFormatter\Facade\Formatter;
use SqlParser\Lexer\SourceException;

/**
 * Runs a generated statement and its formatted text on MySQL and reports a different answer.
 *
 * MySQL cannot undo most statements, and the server may be shared with other test runs,
 * so statements run as a user of their own with rights on a database of their own only:
 * the server denies everything that would reach beyond it, such as SHUTDOWN, KILL of other
 * sessions or SET GLOBAL, and the database is dropped and created again before every
 * statement, so both texts meet the same empty schema. A statement that ends the
 * connection, or changes the fuzz user's own password, is followed by a fresh user and
 * connection. The connection is checked right after every statement, so losing it is
 * part of the answer of the statement that caused it, such as `COMMIT RELEASE` or `KILL
 * CONNECTION_ID()`, and never of the statement that runs next. A warning the driver raises
 * is never a finding by itself: when the statement gives no answer but a warning, such as
 * the malformed prepare response MySQL sends an unprivileged user for `SET PERSIST`, the
 * warning is its answer and the connection is replaced. A mismatch is confirmed by running
 * the original once more, so a statement that reads the clock is not reported.
 */
final class MySqlEquivalence
{
    /**
     * The user and database the statements run in, recreated whenever the connection is replaced.
     */
    public const USER = 'sql_formatter_fuzz';

    /**
     * Client and server errors after which the connection is replaced rather than compared:
     * the server went away, the connection was killed, or the fuzz user cannot log in any more.
     *
     * @var list<int>
     */
    public const CONNECTION_ERRORS = [1040, 1045, 1820, 2002, 2006, 2013, 3118];

    private PDO $pdo;

    /**
     * @param Closure(): PDO $connect Opens a connection as the fuzz user with errors as exceptions, such as MySqlFuzzUser::connect(); called again whenever the connection is lost
     * @param Formatter $formatter The formatter under test
     * @param Style $style The layout preset in use, for findings
     * @param string $grammarVersion Grammar version that produced the statement, e.g. "mysql-8.4.7"
     */
    public function __construct(
        private readonly Closure $connect,
        private readonly Formatter $formatter,
        private readonly Style $style,
        private readonly string $grammarVersion,
    ) {
        $this->pdo = ($this->connect)();
    }

    /**
     * Verifies that MySQL answers the formatted statement as it answers the original.
     *
     * @param string $sql Statement produced by the grammar
     * @param string $input Fuzzer input that produced the statement, so a finding can be replayed
     *
     * @throws Error When the statement is empty, formatting fails verification, or the answers differ
     */
    public function verify(string $sql, string $input): void
    {
        if ($sql === '') {
            throw new Error("Statement generation returned an empty string\nInput (hex): " . bin2hex($input));
        }
        $context = "Grammar: {$this->grammarVersion}\nStyle: {$this->style->value}\nInput (hex): " . bin2hex($input) . "\nSQL: {$sql}";
        try {
            $formatted = $this->formatter->format($sql);
        } catch (SourceException) {
            return;
        } catch (FormattingException $failure) {
            throw new Error("Formatting failed verification\n{$context}\nError: {$failure->getMessage()}", 0, $failure);
        }
        $before = $this->execute($sql);
        $after = $this->execute($formatted);
        if ($before === $after || $this->execute($sql) !== $before) {
            return;
        }
        throw new Error(
            "Formatted SQL behaves differently on MySQL\n{$context}\nFormatted: {$formatted}\n" .
            'Before: ' . json_encode($before, JSON_INVALID_UTF8_SUBSTITUTE) . "\n" .
            'After: ' . json_encode($after, JSON_INVALID_UTF8_SUBSTITUTE),
        );
    }

    /**
     * Executes one statement on a recreated database and answers its rows, its affected row count, or its error.
     *
     * A parse error quotes the remaining text and names its line; both are the statement's
     * own layout, so they are dropped before the message is compared. When the connection
     * no longer answers right after the statement, the answer is "lost" with the error that
     * showed it and the statement's own answer, and the connection is replaced. A connection
     * found lost before the database is recreated is replaced without a trace, because no
     * statement of this execution lost it. Warnings the driver raises are caught: when the
     * statement gives no answer, the answer is "protocol" with the first warning it raised,
     * without the process id, and the connection is replaced; otherwise the answer stands.
     *
     * @phpstan-impure
     *
     * @return array{string, mixed}|array{string, int, string}|array{string, int, array{string, mixed}|array{string, int, string}} ["ok", rows or count], ["error", code, message], ["lost", code] when the statement lost the connection, ["lost", code, answer] when the connection was gone after it answered, or ["protocol", warning] when the driver warned instead of answering
     */
    public function execute(string $sql): array
    {
        $warnings = new DriverWarnings();
        $warnings->listen();
        try {
            $this->restore();
            $warnings->forget();
            try {
                $this->pdo->exec('DROP DATABASE IF EXISTS ' . self::USER);
                $this->pdo->exec('CREATE DATABASE ' . self::USER);
                $this->pdo->exec('USE ' . self::USER);
                $statement = $this->pdo->query($sql);
                if ($statement === false) {
                    $warning = $warnings->first();
                    if ($warning === null) {
                        fwrite(STDERR, "PDO::query returned false without throwing or warning.\n");
                        exit(2);
                    }
                    $this->pdo = ($this->connect)();
                    return ['protocol', $warning];
                }
                $rows = $statement->columnCount() > 0 ? $statement->fetchAll(PDO::FETCH_NUM) : $statement->rowCount();
                $statement->closeCursor();
                $answer = ['ok', $rows];
            } catch (PDOException $rejection) {
                $code = $rejection->errorInfo[1] ?? 0;
                $code = is_int($code) ? $code : 0;
                if (in_array($code, self::CONNECTION_ERRORS, true)) {
                    $this->pdo = ($this->connect)();
                    return ['lost', $code];
                }
                $message = $rejection->errorInfo[2] ?? null;
                $message = is_string($message) ? $message : $rejection->getMessage();
                $message = preg_replace("/ near '.*' at line \\d+$/s", '', $message) ?? $message;
                $answer = ['error', $code, $message];
            }
            $lost = $this->restore();
            return $lost === null ? $answer : ['lost', $lost, $answer];
        } finally {
            $warnings->stop();
        }
    }

    /**
     * Replaces the connection when it no longer answers, and answers the error that showed it.
     *
     * A trivial statement is sent; only the errors in CONNECTION_ERRORS count as a lost
     * connection, any other error means the server still answers.
     *
     * @phpstan-impure
     *
     * @return int|null The client or server error code, or null when the connection still answers
     */
    public function restore(): ?int
    {
        try {
            $this->pdo->exec('DO 0');
            return null;
        } catch (PDOException $failure) {
            $code = $failure->errorInfo[1] ?? 0;
            if (!is_int($code) || !in_array($code, self::CONNECTION_ERRORS, true)) {
                return null;
            }
            $this->pdo = ($this->connect)();
            return $code;
        }
    }
}
