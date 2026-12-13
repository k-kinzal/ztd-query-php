<?php

declare(strict_types=1);

namespace Tests\Unit\MySql\Generation\Rewrite\Replication;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlFaker\Generation\Derivation\DerivationTrace;
use SqlFaker\Grammar\Model\NonTerminal;
use SqlFaker\Grammar\Model\Production;
use SqlFaker\Grammar\Model\Terminal;
use SqlFaker\MySql\Generation\Rewrite\Replication\CredentialRule;

#[CoversClass(CredentialRule::class)]
#[UsesClass(DerivationTrace::class)]
#[UsesClass(NonTerminal::class)]
#[UsesClass(Production::class)]
#[UsesClass(Terminal::class)]
#[UsesClass(\SqlFaker\Generation\Token\ProductionOccurrence::class)]
#[UsesClass(\SqlFaker\Generation\Token\TerminalOccurrence::class)]
#[UsesClass(\SqlFaker\Generation\Token\TerminalSequence::class)]
final class CredentialRuleTest extends TestCase
{
    /**
     * @return list<array{string, string, string}>
     */
    public static function providerCredentials(): array
    {
        return [
            ['source_def', 'SOURCE_PASSWORD_SYM', 'REPLICATION_PASSWORD_STRING'],
            ['master_def', 'MASTER_PASSWORD_SYM', 'REPLICATION_PASSWORD_STRING'],
            ['group_replication_password', 'PASSWORD', 'REPLICATION_PASSWORD_STRING'],
            ['group_replication_user', 'USER', 'REPLICATION_USER_STRING'],
            ['source_def', 'SOURCE_USER_SYM', 'TEXT_STRING'],
            ['source_def', 'SOURCE_BIND_SYM', 'TEXT_STRING'],
        ];
    }

    #[DataProvider('providerCredentials')]
    public function testRewriteBoundsOnlyTheCheckedCredentials(string $rule, string $option, string $expected): void
    {
        $trace = new DerivationTrace($rule);
        $trace->expand(0, new Production([new Terminal($option), new Terminal('EQ'), new NonTerminal('TEXT_STRING_sys_nonewline')]), 0);
        $trace->expand(2, new Production([new NonTerminal('TEXT_STRING_sys')]), 0);
        $trace->expand(2, new Production([new Terminal('TEXT_STRING')]), 0);
        $input = $trace->terminals();

        $result = (new CredentialRule())->rewrite($input);

        self::assertSame([$option, 'EQ', $expected], $result->names());
        self::assertSame($input->original, $result->original);
    }

    public function testRewriteFindsThePasswordBehindTheReleaseSpelling(): void
    {
        $trace = new DerivationTrace('source_def');
        $trace->expand(0, new Production([new NonTerminal('change_replication_source_password'), new Terminal('EQ'), new NonTerminal('TEXT_STRING_sys_nonewline')]), 4);
        $trace->expand(0, new Production([new Terminal('MASTER_PASSWORD_SYM')]), 0);
        $trace->expand(2, new Production([new Terminal('TEXT_STRING')]), 0);

        self::assertSame(['MASTER_PASSWORD_SYM', 'EQ', 'REPLICATION_PASSWORD_STRING'], (new CredentialRule())->rewrite($trace->terminals())->names());
    }
}
