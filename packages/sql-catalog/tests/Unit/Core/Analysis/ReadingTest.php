<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Analysis\BindingSet;
use SqlCatalog\Core\Analysis\Reading;
use SqlCatalog\Core\Analysis\StatementRecord;
use SqlCatalog\Core\Evaluation\Domain;
use SqlCatalog\Core\Evaluation\LiteralTerm;

#[CoversClass(Reading::class)]
#[UsesClass(BindingSet::class)]
#[UsesClass(Domain::class)]
#[UsesClass(LiteralTerm::class)]
final class ReadingTest extends TestCase
{
    public function testTheTextIsKeptApartFromTheValues(): void
    {
        $values = new BindingSet([Domain::literal(7)], []);
        $reading = new Reading('pdo.prepare', Domain::literal('SELECT * FROM t WHERE id = ?'), $values, StatementRecord::STYLE_SQL, ['a.php', 10, 2]);

        self::assertSame('pdo.prepare', $reading->sink);
        self::assertSame('SELECT * FROM t WHERE id = ?', $reading->sql->soleLiteral()?->value);
        self::assertSame($values, $reading->bindings);
        self::assertSame(['a.php', 10, 2], $reading->at);
    }

    public function testTheDefaultsAreAnUncutReadingOfSqlPlaceholders(): void
    {
        $reading = new Reading('pdo.query', Domain::literal('SELECT 1'), null);

        self::assertNull($reading->bindings);
        self::assertSame(StatementRecord::STYLE_SQL, $reading->style);
        self::assertNull($reading->at);
        self::assertFalse($reading->truncated);
        self::assertFalse($reading->combined);
    }
}
