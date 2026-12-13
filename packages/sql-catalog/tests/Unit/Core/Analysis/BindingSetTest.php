<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Analysis\BindingSet;
use SqlCatalog\Core\Evaluation\Domain;
use SqlCatalog\Core\Evaluation\LiteralTerm;
use SqlCatalog\Core\Evaluation\OpaqueTerm;
use SqlCatalog\Core\Text\Origin;
use SqlCatalog\Core\Type\TypeShape;

#[CoversClass(BindingSet::class)]
#[UsesClass(Domain::class)]
#[UsesClass(LiteralTerm::class)]
#[UsesClass(OpaqueTerm::class)]
#[UsesClass(TypeShape::class)]
final class BindingSetTest extends TestCase
{
    public function testFromEntriesListsAListOfValuesByPosition(): void
    {
        $set = BindingSet::fromEntries([[0, Domain::literal('a')], [1, Domain::literal('b')]], true);

        self::assertSame([0 => 'a', 1 => 'b'], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $set->positional));
        self::assertSame([], $set->named);
        self::assertTrue($set->complete);
    }

    public function testFromEntriesAppendsValuesWithoutAKey(): void
    {
        $set = BindingSet::fromEntries([[null, Domain::literal('a')], [null, Domain::literal('b')]], false);

        self::assertSame([0 => 'a', 1 => 'b'], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $set->positional));
        self::assertFalse($set->complete);
    }

    public function testFromEntriesListsStringKeysByNameWithoutTheColon(): void
    {
        $set = BindingSet::fromEntries([[':id', Domain::literal(7)], ['name', Domain::literal('x')]], true);

        self::assertSame(['id' => 7, 'name' => 'x'], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $set->named));
        self::assertSame([], $set->positional);
    }

    public function testFromEntriesCountsPositionsFromTheBase(): void
    {
        $set = BindingSet::fromEntries([[2, Domain::literal('second')], ['1', Domain::literal('first')]], true, 1);

        self::assertSame([0 => 'first', 1 => 'second'], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $set->positional));
    }

    public function testFromEntriesAppendsAKeyBelowTheBase(): void
    {
        $set = BindingSet::fromEntries([[1, Domain::literal('a')], [0, Domain::literal('b')]], true, 1);

        self::assertSame([0 => 'a', 1 => 'b'], array_map(static fn (Domain $value): mixed => $value->soleLiteral()?->value, $set->positional));
    }

    public function testFromEntriesKeepsWhatTheValuesNotListedCanBe(): void
    {
        $set = BindingSet::fromEntries([[null, Domain::literal('a')]], false, 0, Domain::literal('b'));

        self::assertSame(['a', 'b', 'b'], array_map(static fn (?Domain $value): mixed => $value?->soleLiteral()?->value, [$set->value(null, 0), $set->value(null, 1), $set->value(null, 5)]));
        self::assertSame('b', $set->unlisted?->soleLiteral()?->value);
        self::assertNull(BindingSet::fromEntries([[null, Domain::literal('a')]], false)->unlisted);
    }

    public function testCountAddsPositionalAndNamedValues(): void
    {
        self::assertSame(3, (new BindingSet([Domain::literal(1), Domain::literal(2)], ['id' => Domain::literal(3)]))->count());
        self::assertSame(0, (new BindingSet([], []))->count());
    }

    #[DataProvider('providerValue')]
    public function testValueReadsByNameOrPosition(?string $name, int $position, mixed $expected): void
    {
        $set = new BindingSet([Domain::literal('first'), Domain::literal('second')], ['id' => Domain::literal('named')]);

        self::assertSame($expected, $set->value($name, $position)?->soleLiteral()?->value);
    }

    /**
     * @return array<string, array{string|null, int, string|null}>
     */
    public static function providerValue(): array
    {
        return [
            'by position' => [null, 1, 'second'],
            'past the last position' => [null, 2, null],
            'by name' => ['id', 0, 'named'],
            'an unknown name' => ['other', 0, null],
            'a numbered placeholder' => ['2', 0, 'second'],
            'a numbered placeholder past the last position' => ['3', 0, null],
        ];
    }

    public function testValueFallsBackToWhatAnUnlistedValueCanBe(): void
    {
        $unlisted = Domain::opaque(TypeShape::unknown(), Origin::Parameter, '$values[…]');
        $set = new BindingSet([], [], false, $unlisted);

        self::assertSame($unlisted, $set->value(null, 0));
        self::assertSame($unlisted, $set->value('id', 0));
        self::assertSame($unlisted, $set->value('1', 0));
    }

    public function testSignatureIsEqualForSetsSendingTheSameValues(): void
    {
        $one = new BindingSet([Domain::literal(1)], ['a' => Domain::literal('x'), 'b' => Domain::literal('y')]);
        $two = new BindingSet([Domain::literal(1)], ['b' => Domain::literal('y'), 'a' => Domain::literal('x')]);

        self::assertSame($one->signature(), $two->signature());
    }

    #[DataProvider('providerDistinctSets')]
    public function testSignatureTellsDifferentSetsApart(BindingSet $other): void
    {
        self::assertNotSame((new BindingSet([Domain::literal(1)], []))->signature(), $other->signature());
    }

    /**
     * @return array<string, array{BindingSet}>
     */
    public static function providerDistinctSets(): array
    {
        return [
            'another value' => [new BindingSet([Domain::literal(2)], [])],
            'another position' => [new BindingSet([1 => Domain::literal(1)], [])],
            'by name' => [new BindingSet([], ['id' => Domain::literal(1)])],
            'partly known' => [new BindingSet([Domain::literal(1)], [], false)],
            'with an unlisted value' => [new BindingSet([Domain::literal(1)], [], true, Domain::literal(9))],
        ];
    }
}
