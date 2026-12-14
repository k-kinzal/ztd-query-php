<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Analysis;

use Deriver\Deriver\Evaluator\Call\Plan\Expression;
use Deriver\Deriver\Evaluator\Call\Plan\ExpressionKind;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Analysis\Record;

#[CoversClass(Record::class)]
final class RecordTest extends TestCase
{
    public function testTermMarksTheArrayWithItsKind(): void
    {
        $record = Record::term(Record::STATEMENT, ['sql' => Term::constant('SELECT 1')]);

        self::assertSame(TermKind::Array, $record->kind);
        self::assertSame(['@sql-catalog' => 'statement', 'sql' => 'SELECT 1'], $record->native());
    }

    public function testTermKeepsTheMarkerAheadOfAFieldOfTheSameName(): void
    {
        $record = Record::term(Record::EXECUTE, [Record::KEY => Term::constant('statement')]);

        self::assertSame(Record::EXECUTE, Record::kindOf($record));
    }

    public function testExpressionWritesEachFieldIntoTheMarkedArray(): void
    {
        $sql = Expression::parameter('p0');
        $expression = Record::expression(Record::STATEMENT, ['sql' => $sql]);

        self::assertSame(ExpressionKind::ArraySet, $expression->operation);
        [$base, $key, $value] = $expression->operands;
        self::assertSame(['@sql-catalog' => 'statement'], $base->constant?->native());
        self::assertSame('sql', $key->constant?->literal);
        self::assertSame($sql, $value);
    }

    public function testExpressionWithoutFieldsIsTheMarkedArray(): void
    {
        $expression = Record::expression(Record::COMPOSE, []);

        self::assertSame(ExpressionKind::Constant, $expression->operation);
        self::assertSame(['@sql-catalog' => 'compose'], $expression->constant?->native());
    }

    public function testAppendWritesUnderTheAppendKey(): void
    {
        $list = Expression::state(Record::BOUND);
        $value = Expression::parameter('p1');
        $expression = Record::append($list, $value);

        self::assertSame(ExpressionKind::ArraySet, $expression->operation);
        self::assertSame($list, $expression->operands[0]);
        self::assertSame(TermKind::Append, $expression->operands[1]->constant?->kind);
        self::assertSame($value, $expression->operands[2]);
    }

    public function testSetWritesTheValueUnderTheKey(): void
    {
        $array = Expression::state(Record::BOUND);
        $key = Expression::parameter('p0');
        $value = Expression::parameter('p1');
        $expression = Record::set($array, $key, $value);

        self::assertSame(ExpressionKind::ArraySet, $expression->operation);
        self::assertSame([$array, $key, $value], $expression->operands);
    }

    public function testAtListsTheFileOffsetAndLine(): void
    {
        self::assertSame(['a.php', 42, 3], Record::at('a.php', 42, 3)->native());
    }

    public function testHandleIsAnObjectOfTheClassHoldingTheStatement(): void
    {
        $statement = Record::term(Record::STATEMENT, ['sql' => Term::constant('SELECT ?')]);
        $handle = Record::handle('PDOStatement', $statement, 'a.php', 42);

        self::assertSame(TermKind::Object, $handle->kind);
        self::assertSame('sql-catalog:handle:42:a.php', $handle->literal);
        self::assertSame('PDOStatement', $handle->attributes['class']);
        self::assertSame('PDOStatement', $handle->attributes['type']);
        self::assertSame($statement, $handle->operands['prepared']);
    }

    public function testPreparedReadsTheStatementAHandleHolds(): void
    {
        $statement = Record::term(Record::STATEMENT, ['sql' => Term::constant('SELECT ?')]);

        self::assertSame($statement, Record::prepared(Record::handle('PDOStatement', $statement, 'a.php', 1)));
    }

    #[DataProvider('providerNotHandles')]
    public function testPreparedIsNullForAValueThatIsNotAHandle(Term $value): void
    {
        self::assertNull(Record::prepared($value));
    }

    /**
     * @return array<string, array{Term}>
     */
    public static function providerNotHandles(): array
    {
        return [
            'a record' => [Record::term(Record::STATEMENT, [])],
            'another object' => [new Term(TermKind::Object, 'sql-catalog:global:db', ['prepared' => Term::constant('x')])],
            'an object without identity' => [new Term(TermKind::Object)],
            'a string' => [Term::constant('sql-catalog:handle:1:a.php')],
        ];
    }

    public function testKindOfReadsTheMarker(): void
    {
        self::assertSame(Record::MODEL, Record::kindOf(Record::term(Record::MODEL, [])));
    }

    #[DataProvider('providerNotRecords')]
    public function testKindOfIsNullForAValueThatIsNotARecord(Term $value): void
    {
        self::assertNull(Record::kindOf($value));
    }

    /**
     * @return array<string, array{Term}>
     */
    public static function providerNotRecords(): array
    {
        return [
            'a string' => [Term::constant('statement')],
            'an array without the marker' => [Term::array(['sql' => Term::constant('SELECT 1')])],
            'a marker that is not a constant' => [Term::array([Record::KEY => Term::parameter('kind')])],
            'a marker that is not a string' => [Term::array([Record::KEY => Term::constant(1)])],
        ];
    }

    public function testFieldReadsOneFieldOrNull(): void
    {
        $record = Record::term(Record::STATEMENT, ['sql' => Term::constant('SELECT 1')]);

        self::assertSame('SELECT 1', Record::field($record, 'sql')?->literal);
        self::assertNull(Record::field($record, 'values'));
    }

    public function testSiteReadsWhereTheCallIs(): void
    {
        self::assertSame(['a.php', 42, 3], Record::site(Record::term(Record::STATEMENT, ['at' => Record::at('a.php', 42, 3)])));
    }

    #[DataProvider('providerNoSite')]
    public function testSiteIsNullWhenTheRecordDoesNotSay(Term $record): void
    {
        self::assertNull(Record::site($record));
    }

    /**
     * @return array<string, array{Term}>
     */
    public static function providerNoSite(): array
    {
        return [
            'no field' => [Record::term(Record::STATEMENT, [])],
            'null' => [Record::term(Record::STATEMENT, ['at' => Term::constant(null)])],
            'not concrete' => [Record::term(Record::STATEMENT, ['at' => Term::parameter('at')])],
            'a line that is not a number' => [Record::term(Record::STATEMENT, ['at' => Term::fromNative(['a.php', 42, '3'])])],
            'a missing line' => [Record::term(Record::STATEMENT, ['at' => Term::fromNative(['a.php', 42])])],
            'a file that is not a string' => [Record::term(Record::STATEMENT, ['at' => Term::fromNative([1, 42, 3])])],
        ];
    }
}
