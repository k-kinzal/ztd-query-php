<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Catalog;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Catalog\ParameterSet;
use SqlCatalog\Core\Catalog\ValueDomain;

#[CoversClass(ParameterSet::class)]
#[UsesClass(ValueDomain::class)]
final class ParameterSetTest extends TestCase
{
    #[DataProvider('providerDisplay')]
    public function testDisplayWritesTheValuesAsATuple(ParameterSet $set, string $expected): void
    {
        self::assertSame($expected, $set->display());
    }

    /**
     * @return array<string, array{ParameterSet, string}>
     */
    public static function providerDisplay(): array
    {
        $admin = new ValueDomain('string', ['admin'], true, []);
        $id = new ValueDomain('int', [], false, ['parameter'], ['$id']);

        return [
            'no placeholders' => [new ParameterSet([]), '()'],
            'one known value' => [new ParameterSet([$admin]), "('admin')"],
            'a known and an unknown value' => [new ParameterSet([$admin, $id]), "('admin', int \$id)"],
            'a placeholder nothing is bound to' => [new ParameterSet([null, $id]), '(∅, int $id)'],
            'values only partly known' => [new ParameterSet([$id], false), '(int $id, …)'],
            'nothing known' => [new ParameterSet([], false), '(…)'],
        ];
    }

    public function testDisplayDoesNotWriteTheValuesSentBeyondThePlaceholders(): void
    {
        $set = new ParameterSet([new ValueDomain('int', [1], true, [])], true, 2);

        self::assertSame('(1)', $set->display());
        self::assertSame(2, $set->extra);
    }
}
