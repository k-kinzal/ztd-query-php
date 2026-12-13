<?php

declare(strict_types=1);

namespace Tests\Unit\MySql\Generation\Rewrite\Partition;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlFaker\Generation\Token\TerminalOccurrence;
use SqlFaker\Generation\Token\TerminalSequence;
use SqlFaker\MySql\Generation\Rewrite\Partition\SubpartitionNameRule;

#[CoversClass(SubpartitionNameRule::class)]
#[UsesClass(TerminalOccurrence::class)]
#[UsesClass(TerminalSequence::class)]
final class SubpartitionNameRuleTest extends TestCase
{
    /**
     * @param list<string> $names
     * @param list<string> $expected
     */
    #[DataProvider('providerDefinitions')]
    public function testRewriteLimitsOnlyAStringSubpartitionName(string $rule, array $names, array $expected): void
    {
        $tokens = array_map(static fn (string $name, int $id): TerminalOccurrence => new TerminalOccurrence($name, $id, [0], [$rule]), $names, array_keys($names));
        $input = new TerminalSequence($tokens, $tokens);
        $result = (new SubpartitionNameRule())->rewrite($input);

        self::assertSame($expected, $result->names());
        self::assertSame(array_keys($names), array_column($result->terminals, 'id'));
        self::assertSame($result, (new SubpartitionNameRule())->rewrite($result));
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>}>
     */
    public static function providerDefinitions(): iterable
    {
        yield "SUBPARTITION 'name'" => ['sub_part_definition', ['SUBPARTITION_SYM', 'TEXT_STRING'], ['SUBPARTITION_SYM', 'PARTITION_NAME_STRING']];
        yield 'SUBPARTITION name' => ['sub_part_definition', ['SUBPARTITION_SYM', 'IDENT'], ['SUBPARTITION_SYM', 'IDENT']];
        yield "COMMENT 'text'" => ['sub_part_definition', ['SUBPARTITION_SYM', 'IDENT', 'COMMENT_SYM', 'TEXT_STRING'], ['SUBPARTITION_SYM', 'IDENT', 'COMMENT_SYM', 'TEXT_STRING']];
        yield "SUBPARTITION 'name' outside a definition" => ['part_definition', ['SUBPARTITION_SYM', 'TEXT_STRING'], ['SUBPARTITION_SYM', 'TEXT_STRING']];
    }
}
