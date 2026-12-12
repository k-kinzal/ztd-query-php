<?php

declare(strict_types=1);

namespace Tests\Unit\MySql\Generation\Rewrite\Transaction;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlFaker\Generation\Derivation\DerivationTrace;
use SqlFaker\Grammar\Model\NonTerminal;
use SqlFaker\Grammar\Model\Production;
use SqlFaker\Grammar\Model\Terminal;
use SqlFaker\MySql\Generation\Rewrite\Transaction\XidRule;

#[CoversClass(XidRule::class)]
#[UsesClass(DerivationTrace::class)]
#[UsesClass(NonTerminal::class)]
#[UsesClass(Production::class)]
#[UsesClass(Terminal::class)]
#[UsesClass(\SqlFaker\Generation\Token\ProductionOccurrence::class)]
#[UsesClass(\SqlFaker\Generation\Token\TerminalOccurrence::class)]
#[UsesClass(\SqlFaker\Generation\Token\TerminalSequence::class)]
final class XidRuleTest extends TestCase
{
    public function testRewriteBoundsEveryQuotedIdentifierPart(): void
    {
        $trace = new DerivationTrace('xid');
        $trace->expand(0, new Production([new NonTerminal('text_string'), new Terminal(','), new NonTerminal('text_string')]), 1);
        $trace->expand(0, new Production([new NonTerminal('TEXT_STRING_literal')]), 0);
        $trace->expand(0, new Production([new Terminal('TEXT_STRING')]), 0);
        $trace->expand(2, new Production([new NonTerminal('TEXT_STRING_literal')]), 0);
        $trace->expand(2, new Production([new Terminal('TEXT_STRING')]), 0);
        $input = $trace->terminals();

        $result = (new XidRule())->rewrite($input);

        self::assertSame(['XID_TEXT_STRING', ',', 'XID_TEXT_STRING'], $result->names());
        self::assertSame($input->original, $result->original);
        self::assertSame($input->productions, $result->productions);
    }

    public function testRewriteKeepsNumericIdentifierParts(): void
    {
        $trace = new DerivationTrace('xid');
        $trace->expand(0, new Production([new NonTerminal('text_string'), new Terminal(','), new NonTerminal('text_string')]), 1);
        $trace->expand(0, new Production([new Terminal('HEX_NUM')]), 1);
        $trace->expand(2, new Production([new Terminal('BIN_NUM')]), 2);
        $input = $trace->terminals();

        self::assertSame(['HEX_NUM', ',', 'BIN_NUM'], (new XidRule())->rewrite($input)->names());
    }

    /**
     * @return list<array{string, string}>
     */
    public static function providerFormatIdentifiers(): array
    {
        return [
            ['NUM', 'NUM'],
            ['HEX_NUM', 'HEX_NUM'],
            ['LONG_NUM', 'LONG_NUM'],
            ['ULONGLONG_NUM', 'NUM'],
            ['DECIMAL_NUM', 'NUM'],
            ['FLOAT_NUM', 'NUM'],
        ];
    }

    #[DataProvider('providerFormatIdentifiers')]
    public function testRewriteKeepsTheFormatIdentifierWithinLongMax(string $number, string $expected): void
    {
        $trace = new DerivationTrace('xid');
        $trace->expand(0, new Production([new NonTerminal('text_string'), new Terminal(','), new NonTerminal('text_string'), new Terminal(','), new NonTerminal('ulong_num')]), 2);
        $trace->expand(0, new Production([new Terminal('HEX_NUM')]), 1);
        $trace->expand(2, new Production([new Terminal('BIN_NUM')]), 2);
        $trace->expand(4, new Production([new Terminal($number)]), 0);

        self::assertSame(['HEX_NUM', ',', 'BIN_NUM', ',', $expected], (new XidRule())->rewrite($trace->terminals())->names());
    }

    public function testRewriteLeavesStringsOutsideTransactionIdentifiers(): void
    {
        $trace = new DerivationTrace('text_string');
        $trace->expand(0, new Production([new NonTerminal('TEXT_STRING_literal')]), 0);
        $trace->expand(0, new Production([new Terminal('TEXT_STRING')]), 0);
        $input = $trace->terminals();

        self::assertSame($input, (new XidRule())->rewrite($input));
    }
}
