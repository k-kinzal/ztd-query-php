<?php

declare(strict_types=1);

namespace Tests\Unit\MySql\Generation\Rewrite\Partition;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlFaker\Generation\Token\ProductionOccurrence;
use SqlFaker\Generation\Token\TerminalOccurrence;
use SqlFaker\Generation\Token\TerminalSequence;
use SqlFaker\MySql\Generation\Rewrite\Partition\LocalNameRule;

#[CoversClass(LocalNameRule::class)]
#[UsesClass(ProductionOccurrence::class)]
#[UsesClass(TerminalOccurrence::class)]
#[UsesClass(TerminalSequence::class)]
final class LocalNameRuleTest extends TestCase
{
    /**
     * @param list<string> $expected
     */
    #[DataProvider('providerStatements')]
    public function testRewriteQuotesALocalNameOnlyWhereTheOptionWasOmitted(TerminalSequence $input, array $expected): void
    {
        $result = (new LocalNameRule())->rewrite($input);

        self::assertSame($expected, $result->names());
        self::assertSame(array_column($input->terminals, 'id'), array_column($result->terminals, 'id'));
        self::assertSame($result, (new LocalNameRule())->rewrite($result));
    }

    /**
     * @return iterable<string, array{TerminalSequence, list<string>}>
     */
    public static function providerStatements(): iterable
    {
        $operation = new TerminalOccurrence('REBUILD_SYM', 0, [0], ['alter_commands']);
        $partition = new TerminalOccurrence('PARTITION_SYM', 1, [0], ['alter_commands']);
        $local = new TerminalOccurrence('LOCAL_SYM', 2, [0, 1], ['alter_commands', 'opt_no_write_to_binlog']);
        $binlog = new TerminalOccurrence('NO_WRITE_TO_BINLOG', 2, [0, 1], ['alter_commands', 'opt_no_write_to_binlog']);
        $localName = new TerminalOccurrence('LOCAL_SYM', 3, [0, 2], ['alter_commands', 'all_or_alt_part_name_list']);
        $name = new TerminalOccurrence('IDENT', 3, [0, 2], ['alter_commands', 'all_or_alt_part_name_list']);
        $omitted = [
            new ProductionOccurrence(0, null, 'alter_commands', 0),
            new ProductionOccurrence(1, 0, 'opt_no_write_to_binlog', 0),
            new ProductionOccurrence(2, 0, 'all_or_alt_part_name_list', 1),
        ];
        $given = [
            new ProductionOccurrence(0, null, 'alter_commands', 0),
            new ProductionOccurrence(1, 0, 'opt_no_write_to_binlog', 1),
            new ProductionOccurrence(2, 0, 'all_or_alt_part_name_list', 1),
        ];

        yield 'REBUILD PARTITION LOCAL' => [
            new TerminalSequence([$operation, $partition, $localName], [$operation, $partition, $localName], productions: $omitted),
            ['REBUILD_SYM', 'PARTITION_SYM', 'IDENT_QUOTED'],
        ];
        yield 'REBUILD PARTITION LOCAL LOCAL' => [
            new TerminalSequence([$operation, $partition, $local, $localName], [$operation, $partition, $local, $localName], productions: $given),
            ['REBUILD_SYM', 'PARTITION_SYM', 'LOCAL_SYM', 'LOCAL_SYM'],
        ];
        yield 'REBUILD PARTITION NO_WRITE_TO_BINLOG LOCAL' => [
            new TerminalSequence([$operation, $partition, $binlog, $localName], [$operation, $partition, $binlog, $localName], productions: $given),
            ['REBUILD_SYM', 'PARTITION_SYM', 'NO_WRITE_TO_BINLOG', 'LOCAL_SYM'],
        ];
        yield 'REBUILD PARTITION p' => [
            new TerminalSequence([$operation, $partition, $name], [$operation, $partition, $name], productions: $omitted),
            ['REBUILD_SYM', 'PARTITION_SYM', 'IDENT'],
        ];
    }

    public function testFollowsOmittedOptionIgnoresAStatementWithoutTheOption(): void
    {
        $tokens = [
            new TerminalOccurrence('TRUNCATE', 0, [0], ['alter_commands']),
            new TerminalOccurrence('PARTITION_SYM', 1, [0], ['alter_commands']),
            new TerminalOccurrence('LOCAL_SYM', 2, [0, 1], ['alter_commands', 'all_or_alt_part_name_list']),
        ];
        $input = new TerminalSequence($tokens, $tokens, productions: [
            new ProductionOccurrence(0, null, 'alter_commands', 0),
            new ProductionOccurrence(1, 0, 'all_or_alt_part_name_list', 1),
        ]);
        $name = new TerminalOccurrence('LOCAL_SYM', 2, [0, 2], ['alter_commands', 'all_or_alt_part_name_list']);
        $omitted = new TerminalSequence([$tokens[0], $tokens[1], $name], [$tokens[0], $tokens[1], $name], productions: [
            new ProductionOccurrence(0, null, 'alter_commands', 0),
            new ProductionOccurrence(1, 0, 'opt_no_write_to_binlog', 0),
            new ProductionOccurrence(2, 0, 'all_or_alt_part_name_list', 1),
        ]);

        self::assertFalse((new LocalNameRule())->followsOmittedOption($input, 2));
        self::assertTrue((new LocalNameRule())->followsOmittedOption($omitted, 2));
        self::assertFalse((new LocalNameRule())->followsOmittedOption($omitted, 7));
    }
}
