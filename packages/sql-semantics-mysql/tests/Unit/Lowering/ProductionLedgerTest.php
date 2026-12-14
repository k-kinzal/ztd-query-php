<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SqlParser\Parser\Node;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
use SqlSemantics\Platform\MySql\Lowering\ProductionLedger;
use SqlSemantics\Platform\MySql\Lowering\Productions;
use SqlSemantics\Platform\MySql\Platform;

#[CoversClass(ProductionLedger::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(Productions::class)]
#[UsesClass(Platform::class)]
final class ProductionLedgerTest extends TestCase
{
    public function testAllReturnsCompleteDeduplicatedProductionSignatures(): void
    {
        $all = ProductionLedger::all();

        self::assertGreaterThan(4000, count($all));
        self::assertSame(array_values(array_unique($all)), $all);
    }

    public function testIsClaimedRecognizesShippedSignatureAndRejectsUnknown(): void
    {
        self::assertTrue(ProductionLedger::isClaimed('start_entry: sql_statement'));
        self::assertFalse(ProductionLedger::isClaimed('unknown_nonterminal: fake_production'));
    }

    public function testVerifyTreeAcceptsParsedMySqlTree(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $tree = $parser->parse('SELECT 1');
        $path = dirname(__DIR__, 3) . '/resources/productions/' . GrammarRelease::MySql8044->value . '.php';
        $productions = Productions::load($path);

        ProductionLedger::verifyTree($tree, $productions);

        self::assertSame('start_entry', $tree->name);
    }

    public function testVerifyTreeRejectsUnclaimedProduction(): void
    {
        $productions = new Productions(
            ['fake_nonterminal: fake_rhs'],
            ['fake_nonterminal' => ['fake_nonterminal: fake_rhs']],
        );
        $node = new Node('fake_nonterminal', 0, []);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unclaimed MySQL grammar production');

        ProductionLedger::verifyTree($node, $productions);
    }
}
