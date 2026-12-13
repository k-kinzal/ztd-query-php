<?php

declare(strict_types=1);

namespace Tests\Unit\MySql\Generation\Rewrite\Routine;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlFaker\Generation\Token\ProductionOccurrence;
use SqlFaker\Generation\Token\TerminalOccurrence;
use SqlFaker\Generation\Token\TerminalSequence;
use SqlFaker\MySql\Generation\Rewrite\Routine\LoadRule;

#[CoversClass(LoadRule::class)]
#[UsesClass(ProductionOccurrence::class)]
#[UsesClass(TerminalOccurrence::class)]
#[UsesClass(TerminalSequence::class)]
final class LoadRuleTest extends TestCase
{
    /**
     * @param list<string> $rules
     * @param list<string> $expected
     */
    #[DataProvider('providerBodies')]
    public function testRewriteReplacesLoadOnlyInAStoredProgramBody(string $load, array $rules, array $expected): void
    {
        $tokens = array_map(
            static fn (string $name, int $id): TerminalOccurrence => new TerminalOccurrence($name, $id, [0, 1], [...$rules, $load]),
            ['LOAD', 'DATA_SYM', 'INFILE', 'TEXT_STRING', 'INTO', 'TABLE_SYM', 'IDENT'],
            range(0, 6),
        );
        $input = new TerminalSequence($tokens, $tokens, productions: [
            new ProductionOccurrence(0, null, $rules[0], 0),
            new ProductionOccurrence(1, 0, $load, 0),
        ]);
        $result = (new LoadRule())->rewrite($input);

        self::assertSame($expected, $result->names());
        self::assertSame($result, (new LoadRule())->rewrite($result));
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>}>
     */
    public static function providerBodies(): iterable
    {
        $statement = ['LOAD', 'DATA_SYM', 'INFILE', 'TEXT_STRING', 'INTO', 'TABLE_SYM', 'IDENT'];
        yield 'event body' => ['load_stmt', ['event_tail', 'sp_proc_stmt_statement'], ['DO_SYM', 'NUM']];
        yield 'routine body in MySQL 5.7' => ['load', ['sp_tail', 'sp_proc_stmt_statement'], ['DO_SYM', 'NUM']];
        yield 'top-level statement' => ['load_stmt', ['simple_statement'], $statement];
    }
}
