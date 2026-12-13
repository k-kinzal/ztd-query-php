<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Analysis;

use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Analysis\BindingSet;
use SqlCatalog\Core\Analysis\FunctionModel\Registry;
use SqlCatalog\Core\Analysis\Reading;
use SqlCatalog\Core\Analysis\Record;
use SqlCatalog\Core\Analysis\RecordReader;
use SqlCatalog\Core\Analysis\StatementRecord;
use SqlCatalog\Core\Analysis\Term\Domains;
use SqlCatalog\Core\Analysis\Term\Origins;
use SqlCatalog\Core\Catalog\ValueDomain;
use SqlCatalog\Core\Evaluation\ArrayEntry;
use SqlCatalog\Core\Evaluation\ArrayTerm;
use SqlCatalog\Core\Evaluation\Domain;
use SqlCatalog\Core\Evaluation\LiteralTerm;
use SqlCatalog\Core\Evaluation\ObjectTerm;
use SqlCatalog\Core\Evaluation\OpaqueTerm;
use SqlCatalog\Core\Evaluation\PatternTerm;
use SqlCatalog\Core\Extension\Model\QueryOutput;
use SqlCatalog\Core\Extension\Model\RecordCompilerInterface;
use SqlCatalog\Core\Text\LiteralText;
use SqlCatalog\Core\Text\Origin;
use SqlCatalog\Core\Text\TextGeneralization;
use SqlCatalog\Core\Text\TextHole;
use SqlCatalog\Core\Text\TextPattern;
use SqlCatalog\Core\Type\TypeShape;

#[CoversClass(RecordReader::class)]
#[UsesClass(BindingSet::class)]
#[UsesClass(Registry::class)]
#[UsesClass(Reading::class)]
#[UsesClass(Record::class)]
#[UsesClass(Domains::class)]
#[UsesClass(Origins::class)]
#[UsesClass(ValueDomain::class)]
#[UsesClass(ArrayEntry::class)]
#[UsesClass(ArrayTerm::class)]
#[UsesClass(Domain::class)]
#[UsesClass(LiteralTerm::class)]
#[UsesClass(ObjectTerm::class)]
#[UsesClass(OpaqueTerm::class)]
#[UsesClass(PatternTerm::class)]
#[UsesClass(QueryOutput::class)]
#[UsesClass(LiteralText::class)]
#[UsesClass(TextGeneralization::class)]
#[UsesClass(TextHole::class)]
#[UsesClass(TextPattern::class)]
#[UsesClass(TypeShape::class)]
final class RecordReaderTest extends TestCase
{
    public function testReadOfAStatementKeepsTheTextApartFromTheValues(): void
    {
        $id = new Term(TermKind::Reference, '$id', attributes: ['reason' => 'EXTERNAL_INPUT', 'type' => 'int']);
        $record = Record::term(Record::STATEMENT, [
            'sink' => Term::constant('db.query'),
            'at' => Record::at('a.php', 10, 2),
            'sql' => Term::constant('SELECT * FROM t WHERE id = ?'),
            'values' => Term::array([$id]),
        ]);

        $readings = (new RecordReader())->read($record);

        self::assertCount(1, $readings);
        self::assertSame('db.query', $readings[0]->sink);
        self::assertSame('SELECT * FROM t WHERE id = ?', $readings[0]->sql->soleLiteral()?->value);
        self::assertSame('int $id', ValueDomain::fromDomain($readings[0]->bindings->positional[0] ?? Domain::unknown())->display());
        self::assertSame(StatementRecord::STYLE_SQL, $readings[0]->style);
        self::assertNull($readings[0]->at);
    }

    public function testReadOfAStatementObjectReadsTheStatementItWasPreparedFrom(): void
    {
        $statement = Record::term(Record::STATEMENT, ['sink' => Term::constant('pdo.prepare'), 'sql' => Term::constant('SELECT ?')]);

        $readings = (new RecordReader())->read(Record::handle('PDOStatement', $statement, 'a.php', 10));

        self::assertSame(['pdo.prepare'], array_map(static fn (Reading $reading): string => $reading->sink, $readings));
        self::assertNull($readings[0]->bindings);
    }

    public function testReadOfARunReadsThePreparedTextWithTheValuesOfTheRun(): void
    {
        $prepared = Record::term(Record::STATEMENT, ['sink' => Term::constant('pdo.prepare'), 'at' => Record::at('a.php', 10, 2), 'sql' => Term::constant('SELECT * FROM t WHERE id = ?')]);
        $record = Record::term(Record::EXECUTE, ['sink' => Term::constant('pdo.statement.execute'), 'prepared' => $prepared, 'values' => Term::fromNative([7])]);

        $reading = (new RecordReader())->read($record)[0];

        self::assertSame(['SELECT * FROM t WHERE id = ?', 'pdo.prepare', ['a.php', 10, 2], 7], [$reading->sql->patterns()[0]->display(), $reading->sink, $reading->at, $reading->bindings?->positional[0]->soleLiteral()?->value]);
    }

    public function testReadOfAModelRecordCompilesIt(): void
    {
        $compiler = new class () implements RecordCompilerInterface {
            public function statements(Domain $payload): array
            {
                return [new QueryOutput(Domain::literal('SELECT * FROM ')->concat($payload->soleArray()?->positional()[0] ?? Domain::unknown()), Domain::literal(null))];
            }
        };
        $record = Record::term(Record::MODEL, ['sink' => Term::constant('app.find'), 'model' => Term::constant('app'), 'payload' => Term::fromNative(['users'])]);

        $readings = (new RecordReader(new Domains(), ['app' => $compiler]))->read($record);

        self::assertSame(['SELECT * FROM users'], array_map(static fn (Reading $reading): mixed => $reading->sql->soleLiteral()?->value, $readings));
    }

    #[DataProvider('providerNotRecords')]
    public function testReadOfAValueThatIsNotARecordIsEmpty(Term $value): void
    {
        self::assertSame([], (new RecordReader())->read($value));
    }

    /**
     * @return array<string, array{Term}>
     */
    public static function providerNotRecords(): array
    {
        return [
            'a string' => [Term::constant('SELECT 1')],
            'an array' => [Term::fromNative(['SELECT 1'])],
            'a composition read on its own' => [Record::term(Record::COMPOSE, ['sql' => Term::constant('SELECT %d')])],
            'an object' => [new Term(TermKind::Object, 'sql-catalog:global:db')],
        ];
    }

    public function testStatementWithoutValuesBindsNothing(): void
    {
        $reading = (new RecordReader())->statement('pdo.query', Term::constant('SELECT 1'), Term::constant(null), ['a.php', 3, 1]);

        self::assertSame('SELECT 1', $reading->sql->soleLiteral()?->value);
        self::assertNull($reading->bindings);
        self::assertSame(['a.php', 3, 1], $reading->at);
    }

    public function testStatementWithoutTextIsNull(): void
    {
        self::assertNull((new RecordReader())->statement('pdo.query', null, null)->sql->soleLiteral()?->value);
    }

    public function testStatementCountsBoundPositionsFromTheBase(): void
    {
        $reading = (new RecordReader())->statement('pdo.prepare', Term::constant('SELECT ?, ?'), Term::fromNative([2 => 'b', 1 => 'a']), null, 1);

        self::assertSame([0 => 'a', 1 => 'b'], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $reading->bindings->positional ?? []));
    }

    public function testStatementReadsTheValuesALibraryFormatsIntoTheText(): void
    {
        $id = new Term(TermKind::Reference, '$id', attributes: ['reason' => 'EXTERNAL_INPUT', 'type' => 'int']);
        $compose = Record::term(Record::COMPOSE, ['sql' => Term::constant('SELECT * FROM t WHERE id = %d AND name = %s'), 'values' => Term::array([1 => $id, 2 => Term::constant('x')])]);

        $reading = (new RecordReader())->statement('wordpress.query', $compose, null);

        self::assertSame('SELECT * FROM t WHERE id = %d AND name = %s', $reading->sql->soleLiteral()?->value);
        self::assertSame(StatementRecord::STYLE_FORMAT, $reading->style);
        self::assertSame(['int $id', "'x'"], array_map(static fn (Domain $value): string => ValueDomain::fromDomain($value)->display(), $reading->bindings->positional ?? []));
        self::assertTrue($reading->bindings?->complete);
    }

    public function testStatementReadsTheElementsOfASingleArrayOfFormattedValues(): void
    {
        $compose = Record::term(Record::COMPOSE, ['sql' => Term::constant('SELECT %d, %s'), 'values' => Term::array([1 => Term::fromNative([5, 'y'])])]);

        $reading = (new RecordReader())->statement('wordpress.query', $compose, null);

        self::assertSame([5, 'y'], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $reading->bindings->positional ?? []));
    }

    public function testStatementOfFormattedValuesFromAnUnknownArrayListsNone(): void
    {
        $values = new Term(TermKind::Reference, '$values', attributes: ['reason' => 'EXTERNAL_INPUT', 'type' => 'array']);
        $compose = Record::term(Record::COMPOSE, ['sql' => Term::constant('SELECT %d, %s'), 'values' => Term::array([1 => $values])]);

        $reading = (new RecordReader())->statement('wordpress.query', $compose, null);

        self::assertSame(StatementRecord::STYLE_FORMAT, $reading->style);
        self::assertNotNull($reading->bindings);
        self::assertSame([], $reading->bindings->positional);
        self::assertFalse($reading->bindings->complete);
        self::assertSame('mixed $values[…]', ValueDomain::fromDomain($reading->bindings->unlisted ?? Domain::literal(null))->display());
    }

    public function testStatementPutsTheFormattedValuesBeforeTheValuesSentWithTheText(): void
    {
        $compose = Record::term(Record::COMPOSE, ['sql' => Term::constant('SELECT * FROM t WHERE a = %d AND b = ?'), 'values' => Term::fromNative([1 => 1])]);

        $reading = (new RecordReader())->statement('db.query', new Term(TermKind::Concat, operands: [$compose]), Term::fromNative([2, 'id' => 3]));

        self::assertSame([1, 2], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $reading->bindings->positional ?? []));
        self::assertSame(['id' => 3], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $reading->bindings->named ?? []));
        self::assertSame(StatementRecord::STYLE_FORMAT, $reading->style);
    }

    public function testExecuteUsesTheValuesBoundBeforeARunWithoutValues(): void
    {
        $prepared = Record::term(Record::STATEMENT, ['sink' => Term::constant('pdo.prepare'), 'sql' => Term::constant('SELECT * FROM t WHERE a = ? AND b = :b')]);
        $record = Record::term(Record::EXECUTE, ['sink' => Term::constant('pdo.statement.execute'), 'prepared' => Record::handle('PDOStatement', $prepared, 'a.php', 1), 'values' => Term::constant(null), 'bound' => Term::fromNative([1 => 'a', ':b' => 'b'])]);

        $reading = (new RecordReader())->execute($record);

        self::assertSame([0 => 'a'], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $reading->bindings->positional ?? []));
        self::assertSame(['b' => 'b'], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $reading->bindings->named ?? []));
    }

    public function testExecuteWithoutAnyValuesSendsAnEmptySet(): void
    {
        $prepared = Record::term(Record::STATEMENT, ['sink' => Term::constant('pdo.prepare'), 'sql' => Term::constant('SELECT 1')]);

        $reading = (new RecordReader())->execute(Record::term(Record::EXECUTE, ['prepared' => $prepared]));

        self::assertNotNull($reading->bindings);
        self::assertSame(0, $reading->bindings->count());
        self::assertTrue($reading->bindings->complete);
    }

    public function testExecuteOfAStatementNotPreparedHereIsAGap(): void
    {
        $statement = new Term(TermKind::Reference, '$statement', attributes: ['reason' => 'EXTERNAL_INPUT', 'type' => 'PDOStatement']);
        $record = Record::term(Record::EXECUTE, ['sink' => Term::constant('pdo.statement.execute'), 'prepared' => $statement, 'values' => Term::fromNative([1])]);

        $reading = (new RecordReader())->execute($record);

        self::assertSame('pdo.statement.execute', $reading->sink);
        self::assertSame('{$}', $reading->sql->patterns()[0]->display());
        self::assertSame(Origin::Parameter, $reading->sql->patterns()[0]->holes()[0]->origin);
        self::assertSame(1, $reading->bindings?->positional[0]->soleLiteral()?->value);
    }

    public function testModelWithoutACompilerIsUnknown(): void
    {
        $record = Record::term(Record::MODEL, ['sink' => Term::constant('app.find'), 'model' => Term::constant('missing'), 'payload' => Term::fromNative([1])]);

        $readings = (new RecordReader())->model($record);

        self::assertCount(1, $readings);
        self::assertSame('app.find', $readings[0]->sink);
        self::assertFalse($readings[0]->sql->isExact());
        self::assertSame('No compiler is registered for this call', $readings[0]->sql->patterns()[0]->holes()[0]->expression);
        self::assertNull($readings[0]->bindings);
    }

    public function testModelReadsTheBindingsAndFlagsOfEachCompiledStatement(): void
    {
        $compiler = new class () implements RecordCompilerInterface {
            public function statements(Domain $payload): array
            {
                return [new QueryOutput(Domain::literal('SELECT * FROM t WHERE id = ?'), $payload, true, true)];
            }
        };
        $record = Record::term(Record::MODEL, ['sink' => Term::constant('app.find'), 'model' => Term::constant('app'), 'payload' => Term::fromNative([9])]);

        $reading = (new RecordReader(new Domains(), ['app' => $compiler]))->model($record)[0];

        self::assertSame(9, $reading->bindings?->positional[0]->soleLiteral()?->value);
        self::assertTrue($reading->truncated);
        self::assertTrue($reading->combined);
        self::assertNull($reading->at);
    }

    public function testBindingsOfAKnownArrayListEachValue(): void
    {
        $values = Domain::of(new ArrayTerm([new ArrayEntry(null, Domain::literal('a')), new ArrayEntry(Domain::literal(':id'), Domain::literal(7))], false));

        $set = (new RecordReader())->bindings($values);

        self::assertSame([0 => 'a'], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $set->positional));
        self::assertSame(['id' => 7], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $set->named));
        self::assertFalse($set->complete);
    }

    public function testBindingsOfAnArrayKnownInPartKeepTheRestAsTheValuesNotListed(): void
    {
        $values = Domain::of(new ArrayTerm([new ArrayEntry(null, Domain::literal('a'))], false, Domain::opaque(TypeShape::unknown(), Origin::Parameter, '$ids[…]')));

        $set = (new RecordReader())->bindings($values);

        self::assertSame([0 => 'a'], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $set->positional));
        self::assertSame('mixed $ids[…]', ValueDomain::fromDomain($set->unlisted ?? Domain::literal(null))->display());
        self::assertNull((new RecordReader())->bindings(Domain::of(new ArrayTerm([], true, Domain::literal('ignored'))))->unlisted);
    }

    public function testBindingsOfAnUnknownArrayListNothing(): void
    {
        $set = (new RecordReader())->bindings(Domain::opaque(TypeShape::of(['array']), Origin::Parameter, '$values'));

        self::assertSame(0, $set->count());
        self::assertFalse($set->complete);
        self::assertSame('mixed $values[…]', ValueDomain::fromDomain($set->value(null, 3) ?? Domain::literal(null))->display());
    }

    public function testElementIsAnUnknownValueFromTheSamePlaceAsTheArray(): void
    {
        $reader = new RecordReader();

        $element = $reader->element(Domain::opaque(TypeShape::of(['array']), Origin::External, '$_POST'));
        self::assertSame(Origin::External, $element->patterns()[0]->holes()[0]->origin);
        self::assertSame('$_POST[…]', $element->patterns()[0]->holes()[0]->expression);

        $known = $reader->element(Domain::literal('not an array'));
        self::assertSame(Origin::Unresolved, $known->patterns()[0]->holes()[0]->origin);
        self::assertNull($known->patterns()[0]->holes()[0]->expression);
    }

    public function testElementOfEitherOfTwoArraysCanComeFromEither(): void
    {
        $values = Domain::opaque(TypeShape::of(['array']), Origin::Parameter, '$a')->union(Domain::opaque(TypeShape::of(['array']), Origin::Property, '$this->b'));

        $element = (new RecordReader())->element($values);

        self::assertSame(['$a[…]', '$this->b[…]'], ValueDomain::fromDomain($element)->expressions);
    }

    #[DataProvider('providerAbsent')]
    public function testAbsentTellsWhetherNoValuesAreGiven(?Term $values, bool $expected): void
    {
        self::assertSame($expected, (new RecordReader())->absent($values));
    }

    /**
     * @return array<string, array{Term|null, bool}>
     */
    public static function providerAbsent(): array
    {
        return [
            'no field' => [null, true],
            'null' => [Term::constant(null), true],
            'an empty array' => [Term::array([]), false],
            'false' => [Term::constant(false), false],
            'an unknown value' => [new Term(TermKind::Reference, '$values'), false],
        ];
    }

    public function testSinkReadsTheSinkTheRecordNames(): void
    {
        $reader = new RecordReader();

        self::assertSame('pdo.query', $reader->sink(Record::term(Record::STATEMENT, ['sink' => Term::constant('pdo.query')])));
        self::assertSame('unknown', $reader->sink(Record::term(Record::STATEMENT, [])));
        self::assertSame('unknown', $reader->sink(Record::term(Record::STATEMENT, ['sink' => Term::constant(1)])));
    }
}
