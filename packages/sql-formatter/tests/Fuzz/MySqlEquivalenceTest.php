<?php

declare(strict_types=1);

namespace Tests\Fuzz;

use Fuzz\Target\MySqlEquivalence;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use SqlFormatter\Core\FormatOptions;
use SqlFormatter\Core\Style;
use SqlFormatter\Facade\Formatter;
use SqlParser\MySql\MySqlParser;
use Tests\Fake\SimulatedMySqlServer;

/**
 * The MySQL equivalence fuzz target against a simulated server.
 *
 * SimulatedMySqlConnection lists what the server answers to each statement used here.
 */
#[CoversNothing]
final class MySqlEquivalenceTest extends TestCase
{
    /**
     * A statement that answers and then has its connection closed answers both, and the next statement meets a new connection.
     */
    public function testReleaseIsTheAnswerOfTheStatementThatClosedTheConnection(): void
    {
        $server = new SimulatedMySqlServer();
        $target = new MySqlEquivalence($server->connect(...), new Formatter(new MySqlParser('mysql-9.1.0'), new FormatOptions(Style::Expanded)), Style::Expanded, 'mysql-9.1.0');

        $first = $target->execute('COMMIT AND NO CHAIN RELEASE');
        $second = $target->execute('COMMIT AND NO CHAIN RELEASE');
        $next = $target->execute('SELECT 1');

        self::assertSame(['lost', 2006, ['ok', 0]], $first);
        self::assertSame(['lost', 2006, ['ok', 0]], $second);
        self::assertSame(['ok', [[1]]], $next);
        self::assertCount(3, $server->connections);
    }

    /**
     * The original and the formatted text of a statement that closes the connection answer alike (#1222).
     */
    public function testVerifyFindsNoDifferenceForAStatementThatClosesTheConnection(): void
    {
        $server = new SimulatedMySqlServer();
        $target = new MySqlEquivalence($server->connect(...), new Formatter(new MySqlParser('mysql-9.1.0'), new FormatOptions(Style::Expanded)), Style::Expanded, 'mysql-9.1.0');

        $target->verify('COMMIT AND NO CHAIN RELEASE', 'input');

        self::assertCount(3, $server->connections);
    }

    /**
     * A statement that fails and loses the connection answers its error and the loss.
     */
    public function testKillIsAnsweredWithItsErrorAndTheLostConnection(): void
    {
        $server = new SimulatedMySqlServer();
        $target = new MySqlEquivalence($server->connect(...), new Formatter(new MySqlParser('mysql-9.1.0'), new FormatOptions(Style::Expanded)), Style::Expanded, 'mysql-9.1.0');

        $kill = $target->execute('KILL CONNECTION_ID()');
        $next = $target->execute('SELECT 1');

        self::assertSame(['lost', 2006, ['error', 1317, 'Query execution was interrupted']], $kill);
        self::assertSame(['ok', [[1]]], $next);
    }

    /**
     * A connection lost while the statement runs is its answer, and the connection is replaced.
     */
    public function testConnectionLostDuringTheStatementIsItsAnswer(): void
    {
        $server = new SimulatedMySqlServer();
        $target = new MySqlEquivalence($server->connect(...), new Formatter(new MySqlParser('mysql-9.1.0'), new FormatOptions(Style::Expanded)), Style::Expanded, 'mysql-9.1.0');

        $lost = $target->execute('LOSE THE CONNECTION');
        $next = $target->execute('SELECT 1');

        self::assertSame(['lost', 2013], $lost);
        self::assertSame(['ok', [[1]]], $next);
        self::assertCount(2, $server->connections);
    }

    /**
     * A connection that closes after the check of one statement is replaced before the next, without changing either answer.
     */
    public function testConnectionLostBetweenStatementsIsReplacedWithoutATrace(): void
    {
        $server = new SimulatedMySqlServer();
        $target = new MySqlEquivalence($server->connect(...), new Formatter(new MySqlParser('mysql-9.1.0'), new FormatOptions(Style::Expanded)), Style::Expanded, 'mysql-9.1.0');

        $closing = $target->execute('CLOSE AFTER THE CHECK');
        $next = $target->execute('SELECT 1');

        self::assertSame(['ok', 0], $closing);
        self::assertSame(['ok', [[1]]], $next);
        self::assertCount(2, $server->connections);
        self::assertSame(
            ['DROP DATABASE IF EXISTS sql_formatter_fuzz', 'CREATE DATABASE sql_formatter_fuzz', 'USE sql_formatter_fuzz', 'SELECT 1', 'DO 0'],
            $server->connections[1]->commands,
        );
    }

    /**
     * An error of the check other than a lost connection means the server still answers.
     */
    public function testOtherErrorsOfTheCheckLeaveTheConnectionInPlace(): void
    {
        $server = new SimulatedMySqlServer();
        $target = new MySqlEquivalence($server->connect(...), new Formatter(new MySqlParser('mysql-9.1.0'), new FormatOptions(Style::Expanded)), Style::Expanded, 'mysql-9.1.0');

        $answer = $target->execute('REFUSE THE CHECK');

        self::assertSame(['ok', 0], $answer);
        self::assertCount(1, $server->connections);
    }

    /**
     * A parse error is answered without the quoted text and line, which depend on the layout.
     */
    public function testParseErrorsAreComparedWithoutTheQuotedText(): void
    {
        $server = new SimulatedMySqlServer();
        $target = new MySqlEquivalence($server->connect(...), new Formatter(new MySqlParser('mysql-9.1.0'), new FormatOptions(Style::Expanded)), Style::Expanded, 'mysql-9.1.0');

        $answer = $target->execute('SELEC 1');

        self::assertSame(['error', 1064, 'You have an error in your SQL syntax; check the manual that corresponds to your MySQL server version for the right syntax to use'], $answer);
    }

    /**
     * A statement that closes the connection still answers differently from one that does not, so dropping RELEASE would be a finding.
     */
    public function testClosingTheConnectionStillTellsTheStatementsApart(): void
    {
        $server = new SimulatedMySqlServer();
        $target = new MySqlEquivalence($server->connect(...), new Formatter(new MySqlParser('mysql-9.1.0'), new FormatOptions(Style::Expanded)), Style::Expanded, 'mysql-9.1.0');

        $release = $target->execute('COMMIT AND NO CHAIN RELEASE');
        $commit = $target->execute('COMMIT');

        self::assertNotSame($release, $commit);
    }

    /**
     * A driver warning given instead of an answer is the answer, and the connection is replaced (#1386).
     */
    public function testDriverWarningInsteadOfAnAnswerIsTheAnswer(): void
    {
        $server = new SimulatedMySqlServer();
        $target = new MySqlEquivalence($server->connect(...), new Formatter(new MySqlParser('mysql-9.1.0'), new FormatOptions(Style::Expanded)), Style::Expanded, 'mysql-9.1.0');

        $warned = $target->execute('SET PERSIST TRANSACTION READ ONLY');
        $next = $target->execute('SELECT 1');

        self::assertSame(['protocol', 'PDO::query(): SQLSTATE[HY000]: General error: 1 near "NOT": syntax error'], $warned);
        self::assertSame(['ok', [[1]]], $next);
        self::assertCount(2, $server->connections);
    }

    /**
     * The original and the formatted text of a statement the driver warns about answer alike (#1386, #1430, #1431).
     */
    public function testVerifyFindsNoDifferenceForADriverWarning(): void
    {
        $server = new SimulatedMySqlServer();
        $target = new MySqlEquivalence($server->connect(...), new Formatter(new MySqlParser('mysql-9.1.0'), new FormatOptions(Style::Tabular)), Style::Tabular, 'mysql-9.1.0');

        $target->verify('SET PERSIST TRANSACTION READ ONLY', 'input');

        self::assertCount(3, $server->connections);
    }

    /**
     * A driver warning raised next to an answer leaves the answer and the connection as they are.
     */
    public function testDriverWarningNextToAnAnswerKeepsTheAnswer(): void
    {
        $server = new SimulatedMySqlServer();
        $target = new MySqlEquivalence($server->connect(...), new Formatter(new MySqlParser('mysql-9.1.0'), new FormatOptions(Style::Expanded)), Style::Expanded, 'mysql-9.1.0');

        $answer = $target->execute('WARN THEN ANSWER');

        self::assertSame(['ok', 0], $answer);
        self::assertCount(1, $server->connections);
    }
}
