<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Analysis\Term;

use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Analysis\FunctionModel\BuiltinCallModel;
use SqlCatalog\Core\Analysis\FunctionModel\Registry;
use SqlCatalog\Core\Analysis\Record;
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
use SqlCatalog\Core\Text\LiteralText;
use SqlCatalog\Core\Text\Origin;
use SqlCatalog\Core\Text\TextGeneralization;
use SqlCatalog\Core\Text\TextHole;
use SqlCatalog\Core\Text\TextPattern;
use SqlCatalog\Core\Type\TypeShape;

#[CoversClass(Domains::class)]
#[UsesClass(BuiltinCallModel::class)]
#[UsesClass(Registry::class)]
#[UsesClass(Record::class)]
#[UsesClass(Origins::class)]
#[UsesClass(ValueDomain::class)]
#[UsesClass(ArrayEntry::class)]
#[UsesClass(ArrayTerm::class)]
#[UsesClass(Domain::class)]
#[UsesClass(LiteralTerm::class)]
#[UsesClass(ObjectTerm::class)]
#[UsesClass(OpaqueTerm::class)]
#[UsesClass(PatternTerm::class)]
#[UsesClass(LiteralText::class)]
#[UsesClass(TextGeneralization::class)]
#[UsesClass(TextHole::class)]
#[UsesClass(TextPattern::class)]
#[UsesClass(TypeShape::class)]
final class DomainsTest extends TestCase
{
    public function testRecurrenceListsTheValueForEachPassUpToTheLimit(): void
    {
        $self = new Term(TermKind::Recursive, 'sql');
        $loop = new Term(TermKind::Recurrence, operands: [Term::constant('SELECT 0'), new Term(TermKind::Concat, operands: [$self, Term::constant(' UNION SELECT 1')]), $self]);

        self::assertSame(
            ['SELECT 0', 'SELECT 0 UNION SELECT 1', 'SELECT 0 UNION SELECT 1 UNION SELECT 1'],
            array_map(static fn (TextPattern $pattern): string => $pattern->display(), (new Domains())->recurrence($loop)->patterns()),
        );
        self::assertSame(['SELECT 0'], array_map(static fn (TextPattern $pattern): string => $pattern->display(), (new Domains(passes: 0))->recurrence($loop)->patterns()));
    }

    public function testRecurrenceWithoutAStepIsTheValueBeforeTheLoop(): void
    {
        $loop = new Term(TermKind::Recurrence, operands: [Term::constant('SELECT 0')]);

        self::assertSame('SELECT 0', (new Domains())->recurrence($loop)->soleLiteral()?->value);
        self::assertNull((new Domains())->recurrence(new Term(TermKind::Recurrence))->soleLiteral()?->value);
    }

    public function testSubstituteReplacesOnlyTheRecursiveTermOfTheLoop(): void
    {
        $step = new Term(TermKind::Concat, operands: [new Term(TermKind::Recursive, 'a'), Term::constant(' AND '), new Term(TermKind::Recursive, 'b')]);

        $result = (new Domains())->substitute($step, 'a', Term::constant('x = 1'));

        self::assertSame('x = 1', $result->operands[0]->literal);
        self::assertSame(TermKind::Recursive, $result->operands[2]->kind);
        self::assertSame('b', $result->operands[2]->literal);
    }

    public function testSubstituteLeavesATermWithoutOperandsAsItIs(): void
    {
        $constant = Term::constant('x');

        self::assertSame($constant, (new Domains())->substitute($constant, 'a', Term::constant('y')));
    }

    #[DataProvider('providerDomain')]
    public function testDomainReadsEachKindOfValue(Term $term, string $expected): void
    {
        self::assertSame($expected, ValueDomain::fromDomain((new Domains(Registry::withBuiltins()))->domain($term))->display());
    }

    /**
     * @return array<string, array{Term, string}>
     */
    public static function providerDomain(): array
    {
        $id = new Term(TermKind::Reference, '$id', attributes: ['reason' => 'EXTERNAL_INPUT', 'type' => 'int']);

        return [
            'a constant' => [Term::constant(7), '7'],
            'a concatenation' => [new Term(TermKind::Concat, operands: [Term::constant('a'), Term::constant('b')]), "'ab'"],
            'a cast to string' => [new Term(TermKind::Cast, 'string', [Term::constant('x')]), "'x'"],
            'a type refinement' => [new Term(TermKind::TypeRefinement, 'int', [Term::constant(3)]), '3'],
            'a refinement of nothing' => [new Term(TermKind::TypeRefinement, 'int'), 'mixed'],
            'an array key' => [new Term(TermKind::ArrayKey, operands: [Term::constant('k')]), "'k'"],
            'an element' => [new Term(TermKind::ArrayRead, operands: [Term::fromNative(['a' => 'x']), Term::constant('a')]), "'x'"],
            'a choice' => [new Term(TermKind::Choice, operands: [Term::constant('a'), new Term(TermKind::Alternative, operands: [Term::constant('b')])]), "'a'|'b'"],
            'a modelled call' => [new Term(TermKind::Call, 'strtoupper', [Term::constant('users')]), "'USERS'"],
            'an operation without a model' => [new Term(TermKind::Operation, 'array_map', attributes: ['type' => 'array']), 'array array_map()'],
            'a parameter' => [$id, 'int $id'],
        ];
    }

    public function testDomainKeepsTheStructureOfAnArrayAndAnObject(): void
    {
        $domains = new Domains();

        self::assertSame(['a' => 1], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $domains->domain(Term::fromNative(['a' => 1]))->soleArray()?->named() ?? []));
        self::assertSame('PDO', $domains->domain(new Term(TermKind::Object, 'sql-catalog:global:db', attributes: ['class' => 'PDO']))->soleObject()?->className);
        self::assertSame(1, $domains->domain(new Term(TermKind::ArraySet, operands: [Term::array([]), new Term(TermKind::Append), Term::constant(1)]))->soleArray()?->positional()[0]->soleLiteral()?->value);
    }

    public function testTextCollectsTheValuesAComposingCallFormatsIn(): void
    {
        $compose = Record::term(Record::COMPOSE, ['sql' => Term::constant('id = %d'), 'values' => Term::fromNative([1 => 5])]);
        $term = new Term(TermKind::Concat, operands: [Term::constant('SELECT * FROM t WHERE '), new Term(TermKind::Cast, 'string', [$compose])]);
        $values = [];
        $unlisted = null;

        $text = (new Domains())->text($term, $values, $unlisted);

        self::assertSame('SELECT * FROM t WHERE id = %d', $text->soleLiteral()?->value);
        self::assertSame([5], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $values));
        self::assertNull($unlisted);
    }

    public function testTextReadsTheElementsOfASingleArrayOfValues(): void
    {
        $compose = Record::term(Record::COMPOSE, ['sql' => Term::constant('%d, %s'), 'values' => Term::array([1 => Term::fromNative([1, 'a'])])]);
        $values = [];

        (new Domains())->text($compose, $values);

        self::assertSame([1, 'a'], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $values));
    }

    public function testTextHandsBackAnArrayOfValuesThatIsNotKnown(): void
    {
        $array = new Term(TermKind::Reference, '$values', attributes: ['reason' => 'EXTERNAL_INPUT', 'type' => 'array']);
        $compose = Record::term(Record::COMPOSE, ['sql' => Term::constant('%d, %s'), 'values' => Term::array([1 => $array])]);
        $values = [];
        $unlisted = null;

        (new Domains())->text($compose, $values, $unlisted);

        self::assertSame([], $values);
        self::assertSame('array $values', ValueDomain::fromDomain($unlisted ?? Domain::literal(null))->display());
    }

    public function testTextOfASingleUnknownValueThatIsNotAnArrayListsIt(): void
    {
        $id = new Term(TermKind::Reference, '$id', attributes: ['reason' => 'EXTERNAL_INPUT', 'type' => 'int']);
        $compose = Record::term(Record::COMPOSE, ['sql' => Term::constant('%d'), 'values' => Term::array([1 => $id])]);
        $values = [];
        $unlisted = null;

        (new Domains())->text($compose, $values, $unlisted);

        self::assertSame(['int $id'], array_map(static fn (Domain $value): string => ValueDomain::fromDomain($value)->display(), $values));
        self::assertNull($unlisted);
    }

    public function testTextOfPlainTextIsItsDomain(): void
    {
        $values = [];

        self::assertSame('SELECT 1', (new Domains())->text(Term::constant('SELECT 1'), $values)->soleLiteral()?->value);
        self::assertSame([], $values);
    }

    public function testListReadsTheElementsOfAKnownList(): void
    {
        $domains = new Domains();

        self::assertSame(['a', 'b'], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $domains->list(Term::fromNative(['a', 'b']))));
        self::assertSame([], $domains->list(null));
        self::assertSame([], $domains->list(new Term(TermKind::Reference, '$list')));
    }

    public function testArrayIsOpenWhenMoreKeysMayExist(): void
    {
        $domains = new Domains();

        self::assertTrue($domains->array(Term::array(['a' => Term::constant(1)]))->complete);
        self::assertFalse($domains->array(Term::array(['a' => Term::constant(1)], true))->complete);
        self::assertSame('a', $domains->array(Term::array(['a' => Term::constant(1)]))->entries[0]->scalarKey());
    }

    public function testElementSelectsTheElementUnderAKnownKey(): void
    {
        $read = new Term(TermKind::ArrayRead, operands: [Term::fromNative(['users', 'orders']), Term::constant(1)]);

        self::assertSame('orders', (new Domains())->element($read)->soleLiteral()?->value);
    }

    public function testElementUnderAnUnknownKeyIsEveryElement(): void
    {
        $key = new Term(TermKind::Reference, '$i', attributes: ['reason' => 'EXTERNAL_INPUT']);
        $read = new Term(TermKind::ArrayRead, operands: [Term::fromNative(['users', 'orders']), $key]);

        self::assertSame(['users', 'orders'], ValueDomain::fromDomain((new Domains())->element($read))->values);
    }

    public function testElementOfAnUnknownArrayIsAGapNamingTheElement(): void
    {
        $read = new Term(TermKind::ArrayRead, operands: [new Term(TermKind::Reference, 'global:_GET'), Term::constant('id')]);

        $hole = (new Domains())->element($read)->patterns()[0]->holes()[0];

        self::assertSame(Origin::External, $hole->origin);
        self::assertSame("\$_GET['id']", $hole->expression);
    }

    public function testElementOfAnArrayThatIsNotKnownIsAnElementOfTheExpressionItComesFrom(): void
    {
        $element = (new Domains())->elementOf(Domain::opaque(TypeShape::of(['array']), Origin::External, '$ids'));

        self::assertEquals(Domain::opaque(TypeShape::unknown(), Origin::External, '$ids[…]'), $element);
    }

    public function testElementOfAValueWithoutAnExpressionIsAnUnresolvedGap(): void
    {
        self::assertEquals(Domain::opaque(TypeShape::unknown(), Origin::Unresolved), (new Domains())->elementOf(Domain::literal('not an array')));
    }

    public function testElementOfEitherOfTwoArraysIsAnElementOfEither(): void
    {
        $arrays = Domain::opaque(TypeShape::of(['array']), Origin::Parameter, '$a')->union(Domain::opaque(TypeShape::of(['array']), Origin::Property, '$this->b'));

        self::assertSame(['$a[…]', '$this->b[…]'], ValueDomain::fromDomain((new Domains())->elementOf($arrays))->expressions);
    }

    public function testElementOfNothingIsUnknown(): void
    {
        self::assertEquals(Domain::unknown(), (new Domains())->elementOf(Domain::fromTerms([])));
    }

    public function testMergeRenumbersTheElementsAndLetsALaterStringKeyReplaceAnEarlierOne(): void
    {
        $merge = new Term(TermKind::ArrayMerge, operands: [Term::fromNative([5 => 'a', 'k' => 'x']), Term::fromNative([7 => 'b', 'k' => 'y'])]);

        $array = (new Domains())->merge($merge)->soleArray();

        self::assertNotNull($array);
        self::assertSame(['a', 'b'], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $array->positional()));
        self::assertSame(['k' => 'y'], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $array->named()));
        self::assertSame([null, 'k', null], array_map(static fn (ArrayEntry $entry): mixed => $entry->scalarKey(), $array->entries));
        self::assertTrue($array->complete);
        self::assertNull($array->rest);
    }

    public function testMergeStopsListingAtAnArrayThatIsNotKnown(): void
    {
        $ids = new Term(TermKind::Reference, '$ids', attributes: ['reason' => 'EXTERNAL_INPUT', 'type' => 'array']);

        $array = (new Domains())->merge(new Term(TermKind::ArrayMerge, operands: [Term::fromNative([1]), $ids, Term::fromNative([2])]))->soleArray();

        self::assertNotNull($array);
        self::assertSame([1], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $array->positional()));
        self::assertFalse($array->complete);
        self::assertSame('2|mixed $ids[…]', ValueDomain::fromDomain($array->rest ?? Domain::literal(null))->display());
    }

    public function testMergeOfAnArrayKnownOnlyInPartKeepsWhatItsElementsCanBe(): void
    {
        $merge = new Term(TermKind::ArrayMerge, operands: [Term::fromNative(['a']), Term::array([Term::constant('b')], true)]);

        $array = (new Domains())->merge($merge)->soleArray();

        self::assertNotNull($array);
        self::assertSame(['a'], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $array->positional()));
        self::assertFalse($array->complete);
        self::assertSame('literal:string:b|opaque:mixed:unresolved', $array->rest?->signature());
    }

    public function testMergeIsHowTheDomainOfAnArrayMergeIsRead(): void
    {
        $merge = new Term(TermKind::ArrayMerge, operands: [Term::fromNative([1]), new Term(TermKind::Reference, '$ids', attributes: ['type' => 'array'])]);
        $domains = new Domains();

        self::assertSame($domains->merge($merge)->signature(), $domains->domain($merge)->signature());
    }

    public function testRestOfAnArrayThatIsNotKnownIsAnElementOfIt(): void
    {
        $ids = Domain::opaque(TypeShape::of(['array']), Origin::Parameter, '$ids');

        self::assertEquals(Domain::opaque(TypeShape::unknown(), Origin::Parameter, '$ids[…]'), (new Domains())->restOf(null, null, $ids));
    }

    public function testRestOfAddsToTheRestAlreadyKept(): void
    {
        $rest = (new Domains())->restOf(Domain::literal(1), null, Domain::opaque(TypeShape::of(['array']), Origin::Parameter, '$ids'));

        self::assertSame('1|mixed $ids[…]', ValueDomain::fromDomain($rest)->display());
    }

    public function testRestOfAnArrayKnownInPartIsAnyOfItsElementsOrAGap(): void
    {
        $array = new ArrayTerm([new ArrayEntry(null, Domain::literal('a'))], false);

        self::assertSame('literal:string:a|opaque:mixed:unresolved', (new Domains())->restOf(null, $array, Domain::of($array))->signature());
    }

    public function testRestOfAnArrayKnownInPartKeepsTheRestItKnows(): void
    {
        $array = new ArrayTerm([new ArrayEntry(null, Domain::literal('a'))], false, Domain::literal('b'));

        self::assertSame('literal:string:a|literal:string:b', (new Domains())->restOf(null, $array, Domain::of($array))->signature());
    }

    public function testRestOfAnEmptyArrayKnownInPartFallsBackToAnElementOfTheValue(): void
    {
        $array = new ArrayTerm([], false);

        self::assertEquals(Domain::opaque(TypeShape::unknown(), Origin::Unresolved), (new Domains())->restOf(null, $array, Domain::of($array)));
    }

    public function testArraySetWritesAnElementUnderItsKey(): void
    {
        $set = new Term(TermKind::ArraySet, operands: [Term::fromNative(['a' => 1, 'b' => 2]), Term::constant('a'), Term::constant(3)]);

        $array = (new Domains())->arraySet($set)->soleArray();

        self::assertSame(['b' => 2, 'a' => 3], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $array?->named() ?? []));
        self::assertTrue($array?->complete);
    }

    public function testArraySetAppendsAfterTheLastPosition(): void
    {
        $set = new Term(TermKind::ArraySet, operands: [Term::fromNative(['a', 'b']), new Term(TermKind::Append), Term::constant('c')]);

        $array = (new Domains())->arraySet($set)->soleArray();

        self::assertSame(['a', 'b', 'c'], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $array?->positional() ?? []));
    }

    public function testArraySetUnderAnUnknownKeyLeavesTheArrayOpen(): void
    {
        $set = new Term(TermKind::ArraySet, operands: [Term::fromNative(['a' => 1]), new Term(TermKind::Reference, '$key'), Term::constant(2)]);

        self::assertFalse((new Domains())->arraySet($set)->soleArray()?->complete);
    }

    public function testArraySetAppendingToAnUnknownArrayKeepsTheValueAmongTheUnlistedElements(): void
    {
        $set = new Term(TermKind::ArraySet, operands: [new Term(TermKind::Reference, '$values'), new Term(TermKind::Append), Term::constant(3)]);

        $array = (new Domains())->arraySet($set)->soleArray();

        self::assertNotNull($array);
        self::assertFalse($array->complete);
        self::assertSame([], $array->entries);
        self::assertNotNull($array->rest);
        self::assertSame(['opaque', 'literal:3'], array_map(static fn (\SqlCatalog\Core\Evaluation\Term $term): string => $term instanceof LiteralTerm ? 'literal:' . var_export($term->value, true) : ($term instanceof OpaqueTerm ? 'opaque' : 'other'), $array->rest->terms));
    }

    public function testArraySetWritingAKeyOfAnUnknownArrayKnowsOnlyTheElementWritten(): void
    {
        $set = new Term(TermKind::ArraySet, operands: [new Term(TermKind::Reference, '$values'), Term::constant('x'), Term::constant(3)]);

        $array = (new Domains())->arraySet($set)->soleArray();

        self::assertNotNull($array);
        self::assertFalse($array->complete);
        self::assertCount(1, $array->entries);
        self::assertSame('x', $array->entries[0]->scalarKey());
        self::assertSame(3, $array->entries[0]->value->soleLiteral()?->value);
    }

    public function testConcatJoinsTheOperandsInOrder(): void
    {
        $id = new Term(TermKind::Reference, '$id', attributes: ['reason' => 'EXTERNAL_INPUT', 'type' => 'int']);

        self::assertSame('SELECT * FROM t WHERE id = {$}', (new Domains())->concat([Term::constant('SELECT * FROM t WHERE id = '), $id])->patterns()[0]->display());
        self::assertSame('', (new Domains())->concat([])->soleLiteral()?->value);
    }

    #[DataProvider('providerCast')]
    public function testCastConvertsAKnownValue(Term $cast, mixed $expected): void
    {
        self::assertSame($expected, (new Domains())->cast($cast)->soleLiteral()?->value);
    }

    /**
     * @return array<string, array{Term, mixed}>
     */
    public static function providerCast(): array
    {
        return [
            'to int' => [new Term(TermKind::Cast, 'int', [Term::constant('42')]), 42],
            'to float' => [new Term(TermKind::Cast, 'float', [Term::constant('1.5')]), 1.5],
            'to bool' => [new Term(TermKind::Cast, 'bool', [Term::constant('')]), false],
            'to string' => [new Term(TermKind::Cast, 'string', [Term::constant('x')]), 'x'],
        ];
    }

    public function testCastOfAnUnknownValueIsAGap(): void
    {
        $id = new Term(TermKind::Reference, '$id', attributes: ['reason' => 'EXTERNAL_INPUT']);

        $hole = (new Domains())->cast(new Term(TermKind::Cast, 'int', [$id], ['type' => 'int']))->patterns()[0]->holes()[0];

        self::assertSame(Origin::Call, $hole->origin);
        self::assertSame('(int) $id', $hole->expression);
        self::assertSame('int', $hole->type->display());
        self::assertFalse((new Domains())->cast(new Term(TermKind::Cast, 'array', [Term::constant(1)]))->isExact());
    }

    public function testObjectKeepsTheClassAndIdentity(): void
    {
        $domains = new Domains();

        $object = $domains->object(new Term(TermKind::Object, 'sql-catalog:handle:1:a.php', attributes: ['type' => 'PDOStatement']));
        self::assertSame(['PDOStatement', 'sql-catalog:handle:1:a.php'], [$object->className, $object->identity]);

        $object = $domains->object(new Term(TermKind::Object, 1, attributes: ['class' => 'PDO', 'type' => 'object']));
        self::assertSame(['PDO', null], [$object->className, $object->identity]);

        self::assertSame('object', $domains->object(new Term(TermKind::Object))->className);
    }

    public function testUnionListsEveryAlternative(): void
    {
        $domains = new Domains();
        $choice = new Term(TermKind::Choice, operands: [
            new Term(TermKind::Alternative, operands: [Term::constant('a')], attributes: ['guard:x' => true]),
            new Term(TermKind::Alternative, operands: [Term::constant('b')], attributes: ['guard:x' => false]),
            Term::constant('c'),
        ]);

        self::assertSame(['a', 'b', 'c'], ValueDomain::fromDomain($domains->union($choice))->values);
        self::assertSame(['a'], ValueDomain::fromDomain($domains->union(new Term(TermKind::Alternative, operands: [Term::constant('a')])))->values);
        self::assertSame([null], ValueDomain::fromDomain($domains->union(new Term(TermKind::Alternative)))->values);
        self::assertFalse($domains->union(new Term(TermKind::Choice))->isExact());
    }

    public function testCallEvaluatesACallAFunctionModelKnows(): void
    {
        $functions = new Registry();
        $functions->register('App\\table', static fn (array $arguments): Domain => Domain::literal('users'));

        self::assertSame('users', (new Domains($functions))->call(new Term(TermKind::Call, '\\App\\table'))?->soleLiteral()?->value);
        self::assertSame('IN (1, 2)', (new Domains(Registry::withBuiltins()))->call(new Term(TermKind::Intrinsic, 'intrinsic:sprintf', [Term::constant('IN (%d, %d)'), Term::constant(1), Term::constant(2)]))?->soleLiteral()?->value);
    }

    public function testCallSpreadsTheArrayOfASprintfOperation(): void
    {
        $call = new Term(TermKind::Operation, 'sprintf', [Term::constant('%s.%s'), Term::fromNative(['a', 'b'])]);

        self::assertSame('a.b', (new Domains(Registry::withBuiltins()))->call($call)?->soleLiteral()?->value);
    }

    public function testCallIsNullWhenNoModelKnowsIt(): void
    {
        $domains = new Domains(Registry::withBuiltins());

        self::assertNull($domains->call(new Term(TermKind::Call, 'array_map')));
        self::assertNull($domains->call(new Term(TermKind::Call, '')));
        self::assertNull($domains->call(new Term(TermKind::Call, 'array_fill', [Term::constant(0), Term::constant(2), Term::constant('x')])));
    }

    public function testGapRecordsTheTypeOriginAndExpression(): void
    {
        $id = new Term(TermKind::Reference, '$id', attributes: ['reason' => 'EXTERNAL_INPUT', 'type' => 'int|null']);

        $gap = (new Domains())->gap($id);
        $term = $gap->terms[0];

        self::assertInstanceOf(OpaqueTerm::class, $term);
        self::assertSame('int|null', $term->type->display());
        self::assertSame(Origin::Parameter, $term->origin);
        self::assertSame('$id', $term->expression);
        self::assertSame('$id', $term->variable);
        self::assertSame('mixed', (new Domains())->gap(new Term(TermKind::Opaque, attributes: ['type' => 1]))->type()->display());
    }
}
