<?php

declare(strict_types=1);

namespace Tests\Unit\MySql\Generation\Rewrite\Name;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlFaker\Generation\Token\TerminalOccurrence;
use SqlFaker\Generation\Token\TerminalSequence;
use SqlFaker\MySql\Generation\Rewrite\Name\AccountHostRule;

#[CoversClass(AccountHostRule::class)]
#[UsesClass(TerminalOccurrence::class)]
#[UsesClass(TerminalSequence::class)]
final class AccountHostRuleTest extends TestCase
{
    /**
     * @param list<string> $names
     * @param list<string> $expected
     */
    #[DataProvider('providerAccounts')]
    public function testRewriteGivesOnlyTheHostPartTheDomainWithoutAnAtSign(string $rule, array $names, array $expected): void
    {
        $tokens = array_map(static fn (string $name, int $id): TerminalOccurrence => new TerminalOccurrence($name, $id, [0], ['grant', $rule]), $names, array_keys($names));
        $input = new TerminalSequence($tokens, $tokens);
        $result = (new AccountHostRule())->rewrite($input);

        self::assertSame($expected, $result->names());
        self::assertSame(array_keys($names), array_column($result->terminals, 'id'));
        self::assertSame($result, (new AccountHostRule())->rewrite($result));
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>}>
     */
    public static function providerAccounts(): iterable
    {
        yield "user@'host'" => ['user_ident_or_text', ['IDENT', '@', 'TEXT_STRING'], ['IDENT', '@', 'ACCOUNT_HOST_STRING']];
        yield "'user'@'host'" => ['user', ['TEXT_STRING', '@', 'TEXT_STRING'], ['TEXT_STRING', '@', 'ACCOUNT_HOST_STRING']];
        yield "role@'host'" => ['role', ['IDENT', '@', 'TEXT_STRING'], ['IDENT', '@', 'ACCOUNT_HOST_STRING']];
        yield "role@'host' as a privilege" => ['role_or_privilege', ['IDENT', '@', 'TEXT_STRING'], ['IDENT', '@', 'ACCOUNT_HOST_STRING']];
        yield 'user@host' => ['user_ident_or_text', ['IDENT', '@', 'LEX_HOSTNAME'], ['IDENT', '@', 'LEX_HOSTNAME']];
        yield "@'variable'" => ['simple_expr', ['@', 'TEXT_STRING'], ['@', 'TEXT_STRING']];
        yield "@@'variable' in an account rule" => ['user', ['@', '@', 'TEXT_STRING'], ['@', '@', 'TEXT_STRING']];
    }

    public function testIsHostAcceptsOnlyAQuotedStringAfterASingleAtSign(): void
    {
        $tokens = [
            new TerminalOccurrence('IDENT', 0, [0], ['user']),
            new TerminalOccurrence('@', 1, [0], ['user']),
            new TerminalOccurrence('TEXT_STRING', 2, [0], ['user']),
        ];
        $input = new TerminalSequence($tokens, $tokens);

        self::assertTrue((new AccountHostRule())->isHost($input, 2));
        self::assertFalse((new AccountHostRule())->isHost($input, 0));
        self::assertFalse((new AccountHostRule())->isHost($input, 3));
    }
}
