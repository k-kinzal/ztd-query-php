<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use function dirname;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Platform\PostgreSql\Lowering\Productions;

#[CoversClass(Productions::class)]
final class ProductionsTest extends TestCase
{
    public function testLoadLoadsShippedProductionTable(): void
    {
        $productions = Productions::load(dirname(__DIR__, 3) . '/resources/productions/pg-17.2.php');
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('SELECT 1');

        self::assertStringContainsString(':', $productions->signature($tree));
    }

    public function testSignatureResolvesParsedNodeProduction(): void
    {
        $productions = Productions::load(dirname(__DIR__, 3) . '/resources/productions/pg-16.6.php');
        $tree = (new PostgreSqlParser('pg-16.6'))->parse('SELECT 1');

        self::assertStringStartsWith('parse_toplevel:', $productions->signature($tree));
    }
}
