<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Analysis\Term;

use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Analysis\Term\Origins;
use SqlCatalog\Core\Text\Origin;

#[CoversClass(Origins::class)]
final class OriginsTest extends TestCase
{
    #[DataProvider('providerOrigin')]
    public function testOriginPrefersTheDependencyThatMattersMost(Term $term, Origin $expected): void
    {
        self::assertSame($expected, (new Origins())->origin($term));
    }

    /**
     * @return array<string, array{Term, Origin}>
     */
    public static function providerOrigin(): array
    {
        $get = new Term(TermKind::ArrayRead, operands: [new Term(TermKind::Reference, 'global:_GET', attributes: ['reason' => 'EXTERNAL_INPUT']), Term::constant('id')]);
        $id = new Term(TermKind::Reference, '$id', attributes: ['reason' => 'EXTERNAL_INPUT']);
        $property = new Term(TermKind::Reference, 'this->table', attributes: ['reason' => 'UNINITIALIZED_PROPERTY']);
        $call = new Term(TermKind::Call, 'table_name', attributes: ['reason' => 'MISSING_SOURCE']);

        return [
            'a request parameter' => [$get, Origin::External],
            'a parameter' => [$id, Origin::Parameter],
            'external input beside a parameter' => [new Term(TermKind::Concat, operands: [Term::constant('a'), $id, $get]), Origin::External],
            'a parameter beside a property' => [new Term(TermKind::Concat, operands: [$property, $id]), Origin::Parameter],
            'a property beside a call' => [new Term(TermKind::Concat, operands: [$call, $property]), Origin::Property],
            'a number made of external input' => [new Term(TermKind::Cast, 'int', [$get]), Origin::Call],
            'text made of external input' => [new Term(TermKind::Cast, 'string', [$get]), Origin::External],
            'nothing known' => [new Term(TermKind::Concat, operands: [Term::constant('a')]), Origin::Unresolved],
        ];
    }

    #[DataProvider('providerOwn')]
    public function testOwnReadsTheOriginATermStates(Term $term, ?Origin $expected): void
    {
        self::assertSame($expected, (new Origins())->own($term));
    }

    /**
     * @return array<string, array{Term, Origin|null}>
     */
    public static function providerOwn(): array
    {
        return [
            'a superglobal' => [new Term(TermKind::Reference, 'global:_POST'), Origin::External],
            'another global' => [new Term(TermKind::Reference, 'global:config'), Origin::Unresolved],
            'an input function' => [new Term(TermKind::Call, '\\GETENV'), Origin::External],
            'an input intrinsic' => [new Term(TermKind::Intrinsic, 'intrinsic:file_get_contents'), Origin::External],
            'a parameter' => [new Term(TermKind::Reference, '$id', attributes: ['reason' => 'EXTERNAL_INPUT']), Origin::Parameter],
            'external input that is not a variable' => [new Term(TermKind::Reference, 'input', attributes: ['reason' => 'EXTERNAL_INPUT']), null],
            'a recurrence' => [new Term(TermKind::Recurrence), Origin::Loop],
            'a loop dependency' => [new Term(TermKind::Reference, '$i', attributes: ['reason' => 'LOOP_DEPENDENCY']), Origin::Loop],
            'an uninitialized property' => [new Term(TermKind::Reference, 'this->a', attributes: ['reason' => 'UNINITIALIZED_PROPERTY']), Origin::Property],
            'external state' => [new Term(TermKind::Reference, 'x', attributes: ['reason' => 'EXTERNAL_STATE']), Origin::Property],
            'a missing source' => [new Term(TermKind::Operation, 'f', attributes: ['reason' => 'MISSING_SOURCE']), Origin::Call],
            'an unresolved dispatch' => [new Term(TermKind::Opaque, attributes: ['reason' => 'UNRESOLVED_DISPATCH']), Origin::Call],
            'a missing constant' => [new Term(TermKind::Opaque, attributes: ['reason' => 'MISSING_CONSTANT']), Origin::Call],
            'a depth limit' => [new Term(TermKind::Opaque, attributes: ['reason' => 'DEPTH_LIMIT']), Origin::Budget],
            'a cycle' => [new Term(TermKind::Opaque, attributes: ['reason' => 'CYCLE']), Origin::Budget],
            'deferred state' => [new Term(TermKind::Opaque, attributes: ['reason' => 'DEFERRED_STATE']), Origin::Budget],
            'a call without a reason' => [new Term(TermKind::Call, 'helper'), Origin::Call],
            'a concatenation' => [new Term(TermKind::Concat, operands: [Term::constant('a')]), null],
        ];
    }

    #[DataProvider('providerCastsAway')]
    public function testCastsAwayTellsAConversionToANumberOrBoolean(Term $term, bool $expected): void
    {
        self::assertSame($expected, (new Origins())->castsAway($term));
    }

    /**
     * @return array<string, array{Term, bool}>
     */
    public static function providerCastsAway(): array
    {
        return [
            'int' => [new Term(TermKind::Cast, 'int'), true],
            'float' => [new Term(TermKind::Cast, 'float'), true],
            'bool' => [new Term(TermKind::Cast, 'bool'), true],
            'string' => [new Term(TermKind::Cast, 'string'), false],
            'not a cast' => [new Term(TermKind::Reference, 'int'), false],
        ];
    }

    #[DataProvider('providerExpression')]
    public function testExpressionSpellsWhereTheValueComesFrom(Term $term, ?string $expected): void
    {
        self::assertSame($expected, (new Origins())->expression($term));
    }

    /**
     * @return array<string, array{Term, string|null}>
     */
    public static function providerExpression(): array
    {
        $get = new Term(TermKind::Reference, 'global:_GET');
        $id = new Term(TermKind::Reference, '$id');

        return [
            'a superglobal' => [$get, '$_GET'],
            'a variable' => [$id, '$id'],
            'a reference without a name' => [new Term(TermKind::Reference, ''), null],
            'an element' => [new Term(TermKind::ArrayRead, operands: [$get, Term::constant('id')]), "\$_GET['id']"],
            'an element under a number' => [new Term(TermKind::ArrayRead, operands: [$id, Term::constant(0)]), '$id[0]'],
            'an element under an unknown key' => [new Term(TermKind::ArrayRead, operands: [$get, $id]), '$_GET[…]'],
            'an element of something unnamed' => [new Term(TermKind::ArrayRead, operands: [Term::constant('x'), Term::constant(0)]), null],
            'a call' => [new Term(TermKind::Call, '\\App\\table'), 'App\\table()'],
            'an intrinsic' => [new Term(TermKind::Intrinsic, 'intrinsic:strlen'), 'strlen()'],
            'a call without a name' => [new Term(TermKind::Call, ''), null],
            'a cast' => [new Term(TermKind::Cast, 'int', [$id]), '(int) $id'],
            'a concatenation' => [new Term(TermKind::Concat, operands: [Term::constant('a'), $id, $get]), '$id'],
            'a constant' => [Term::constant('a'), null],
        ];
    }

    #[DataProvider('providerVariable')]
    public function testVariableIsTheVariableAValueWasReadFrom(Term $term, ?string $expected): void
    {
        self::assertSame($expected, (new Origins())->variable($term));
    }

    /**
     * @return array<string, array{Term, string|null}>
     */
    public static function providerVariable(): array
    {
        return [
            'a variable' => [new Term(TermKind::Reference, '$id'), '$id'],
            'a superglobal' => [new Term(TermKind::Reference, 'global:_GET'), '$_GET'],
            'an element' => [new Term(TermKind::ArrayRead, operands: [new Term(TermKind::Reference, '$ids'), Term::constant(0)]), null],
            'a call' => [new Term(TermKind::Call, 'f'), null],
            'a constant' => [Term::constant('$id'), null],
        ];
    }

    #[DataProvider('providerFunctionName')]
    public function testFunctionNameIsTheFunctionAsWritten(Term $term, string $expected): void
    {
        self::assertSame($expected, (new Origins())->functionName($term));
    }

    /**
     * @return array<string, array{Term, string}>
     */
    public static function providerFunctionName(): array
    {
        return [
            'a function' => [new Term(TermKind::Call, 'Sprintf'), 'Sprintf'],
            'a qualified function' => [new Term(TermKind::Call, '\\App\\table'), 'App\\table'],
            'an intrinsic' => [new Term(TermKind::Intrinsic, 'intrinsic:implode'), 'implode'],
            'no name' => [new Term(TermKind::Call, 1), ''],
        ];
    }

    public function testElementWritesTheKeyOrAnEllipsis(): void
    {
        $origins = new Origins();
        $ids = new Term(TermKind::Reference, '$ids');

        self::assertSame("\$ids['a']", $origins->element(new Term(TermKind::ArrayRead, operands: [$ids, Term::constant('a')])));
        self::assertSame('$ids[…]', $origins->element(new Term(TermKind::ArrayRead, operands: [$ids])));
        self::assertNull($origins->element(new Term(TermKind::ArrayRead)));
    }

    public function testCastExpressionWritesTheCastBeforeTheValue(): void
    {
        $origins = new Origins();
        $id = new Term(TermKind::Reference, '$id');

        self::assertSame('(string) $id', $origins->castExpression(new Term(TermKind::Cast, 'string', [$id])));
        self::assertSame('(mixed) $id', $origins->castExpression(new Term(TermKind::Cast, null, [$id])));
        self::assertNull($origins->castExpression(new Term(TermKind::Cast, 'int', [Term::constant(1)])));
        self::assertNull($origins->castExpression(new Term(TermKind::Cast, 'int')));
    }

    public function testFirstExpressionIsTheFirstOperandThatHasOne(): void
    {
        $origins = new Origins();
        $term = new Term(TermKind::Concat, operands: [Term::constant('SELECT '), new Term(TermKind::Reference, '$a'), new Term(TermKind::Reference, '$b')]);

        self::assertSame('$a', $origins->firstExpression($term));
        self::assertNull($origins->firstExpression(new Term(TermKind::Concat, operands: [Term::constant('a')])));
    }
}
