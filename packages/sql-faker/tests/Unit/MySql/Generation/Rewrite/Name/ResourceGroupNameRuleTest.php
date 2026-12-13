<?php

declare(strict_types=1);

namespace Tests\Unit\MySql\Generation\Rewrite\Name;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlFaker\Generation\Token\ProductionOccurrence;
use SqlFaker\Generation\Token\TerminalOccurrence;
use SqlFaker\Generation\Token\TerminalSequence;
use SqlFaker\MySql\Generation\Rewrite\Name\ResourceGroupNameRule;

#[CoversClass(ResourceGroupNameRule::class)]
#[UsesClass(ProductionOccurrence::class)]
#[UsesClass(TerminalOccurrence::class)]
#[UsesClass(TerminalSequence::class)]
final class ResourceGroupNameRuleTest extends TestCase
{
    /**
     * @param list<string> $expected
     */
    #[DataProvider('providerNames')]
    public function testRewriteLimitsOnlyTheQuotedResourceGroupName(string $statement, string $name, array $expected): void
    {
        $tokens = [
            new TerminalOccurrence('DROP', 0, [0], [$statement]),
            new TerminalOccurrence('RESOURCE_SYM', 1, [0], [$statement]),
            new TerminalOccurrence('GROUP_SYM', 2, [0], [$statement]),
            new TerminalOccurrence($name, 3, [0, 1], [$statement, 'ident']),
        ];
        $input = new TerminalSequence($tokens, $tokens, productions: [
            new ProductionOccurrence(0, null, $statement, 0),
            new ProductionOccurrence(1, 0, 'ident', 1),
        ]);
        $result = (new ResourceGroupNameRule())->rewrite($input);

        self::assertSame($expected, $result->names());
        self::assertSame([0, 1, 2, 3], array_column($result->terminals, 'id'));
        self::assertSame($result, (new ResourceGroupNameRule())->rewrite($result));
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function providerNames(): iterable
    {
        yield 'DROP RESOURCE GROUP `name`' => ['drop_resource_group_stmt', 'IDENT_QUOTED', ['DROP', 'RESOURCE_SYM', 'GROUP_SYM', 'RESOURCE_GROUP_IDENT_QUOTED']];
        yield 'CREATE RESOURCE GROUP `name`' => ['create_resource_group_stmt', 'IDENT_QUOTED', ['DROP', 'RESOURCE_SYM', 'GROUP_SYM', 'RESOURCE_GROUP_IDENT_QUOTED']];
        yield 'SET RESOURCE GROUP `name`' => ['set_resource_group_stmt', 'IDENT_QUOTED', ['DROP', 'RESOURCE_SYM', 'GROUP_SYM', 'RESOURCE_GROUP_IDENT_QUOTED']];
        yield 'DROP RESOURCE GROUP name' => ['drop_resource_group_stmt', 'IDENT', ['DROP', 'RESOURCE_SYM', 'GROUP_SYM', 'IDENT']];
        yield 'DROP TABLE `name`' => ['drop_table_stmt', 'IDENT_QUOTED', ['DROP', 'RESOURCE_SYM', 'GROUP_SYM', 'IDENT_QUOTED']];
    }
}
