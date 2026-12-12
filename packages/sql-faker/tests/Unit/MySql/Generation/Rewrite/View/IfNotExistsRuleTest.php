<?php

declare(strict_types=1);

namespace Tests\Unit\MySql\Generation\Rewrite\View;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlFaker\Generation\Derivation\DerivationTrace;
use SqlFaker\Grammar\Model\NonTerminal;
use SqlFaker\Grammar\Model\Production;
use SqlFaker\Grammar\Model\Terminal;
use SqlFaker\MySql\Generation\Rewrite\View\IfNotExistsRule;

#[CoversClass(IfNotExistsRule::class)]
#[UsesClass(DerivationTrace::class)]
#[UsesClass(NonTerminal::class)]
#[UsesClass(Production::class)]
#[UsesClass(Terminal::class)]
#[UsesClass(\SqlFaker\Generation\Token\ProductionOccurrence::class)]
#[UsesClass(\SqlFaker\Generation\Token\TerminalOccurrence::class)]
#[UsesClass(\SqlFaker\Generation\Token\TerminalSequence::class)]
final class IfNotExistsRuleTest extends TestCase
{
    public function testRewriteRemovesIfNotExistsFromAlterView(): void
    {
        $trace = new DerivationTrace('alter_view_stmt');
        $trace->expand(0, new Production([new Terminal('ALTER'), new NonTerminal('view_tail')]), 1);
        $trace->expand(1, new Production([new Terminal('VIEW_SYM'), new NonTerminal('opt_if_not_exists'), new Terminal('IDENT'), new Terminal('AS')]), 0);
        $trace->expand(2, new Production([new Terminal('IF'), new Terminal('NOT_SYM'), new Terminal('EXISTS')]), 1);
        $input = $trace->terminals();

        $result = (new IfNotExistsRule())->rewrite($input);

        self::assertSame(['ALTER', 'VIEW_SYM', 'IDENT', 'AS'], $result->names());
        self::assertSame($input->original, $result->original);
    }

    /**
     * @return list<array{list<string>, list<string>}>
     */
    public static function providerCreateModes(): array
    {
        return [
            [['OR_SYM', 'REPLACE_SYM'], ['CREATE', 'OR_SYM', 'REPLACE_SYM', 'VIEW_SYM', 'IDENT']],
            [['ALGORITHM_SYM'], ['CREATE', 'ALGORITHM_SYM', 'VIEW_SYM', 'IF', 'NOT_SYM', 'EXISTS', 'IDENT']],
        ];
    }

    /**
     * @param list<string> $mode
     * @param list<string> $expected
     */
    #[DataProvider('providerCreateModes')]
    public function testRewriteRemovesIfNotExistsOnlyWhenTheViewIsReplaced(array $mode, array $expected): void
    {
        $trace = new DerivationTrace('create');
        $trace->expand(0, new Production([new Terminal('CREATE'), new NonTerminal('view_or_trigger_or_sp_or_event')]), 0);
        $trace->expand(1, new Production([new NonTerminal('view_replace_or_algorithm'), new NonTerminal('view_tail')]), 2);
        $trace->expand(1, new Production(array_map(static fn (string $name): Terminal => new Terminal($name), $mode)), 0);
        $trace->expand(1 + count($mode), new Production([new Terminal('VIEW_SYM'), new NonTerminal('opt_if_not_exists'), new Terminal('IDENT')]), 0);
        $trace->expand(2 + count($mode), new Production([new Terminal('IF'), new Terminal('NOT_SYM'), new Terminal('EXISTS')]), 1);

        self::assertSame($expected, (new IfNotExistsRule())->rewrite($trace->terminals())->names());
    }

    public function testReplacesTellsAlteredAndReplacedViewsFromCreatedOnes(): void
    {
        $alter = new DerivationTrace('alter_view_stmt');
        $alter->expand(0, new Production([new Terminal('ALTER'), new NonTerminal('view_tail')]), 1);
        $alter->expand(1, new Production([new Terminal('VIEW_SYM')]), 0);
        $create = new DerivationTrace('view_or_trigger_or_sp_or_event');
        $create->expand(0, new Production([new NonTerminal('view_replace_or_algorithm'), new NonTerminal('view_tail')]), 2);
        $create->expand(0, new Production([new Terminal('ALGORITHM_SYM')]), 2);
        $create->expand(1, new Production([new Terminal('VIEW_SYM')]), 0);
        $rule = new IfNotExistsRule();

        self::assertTrue($rule->replaces($alter->terminals(), 1));
        self::assertFalse($rule->replaces($create->terminals(), 1));
        self::assertFalse($rule->replaces($create->terminals(), 0));
    }

    public function testRewriteKeepsAViewWithoutIfNotExists(): void
    {
        $trace = new DerivationTrace('alter_view_stmt');
        $trace->expand(0, new Production([new Terminal('ALTER'), new NonTerminal('view_tail')]), 1);
        $trace->expand(1, new Production([new Terminal('VIEW_SYM'), new NonTerminal('opt_if_not_exists'), new Terminal('IDENT')]), 0);
        $trace->expand(2, new Production([]), 0);
        $input = $trace->terminals();

        self::assertSame($input, (new IfNotExistsRule())->rewrite($input));
    }
}
