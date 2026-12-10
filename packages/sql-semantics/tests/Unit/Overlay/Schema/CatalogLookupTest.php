<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\TableResolutionKind;
use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\RelationKind;
use SqlSemantics\Overlay\Schema\CatalogLookup;
use SqlSemantics\Overlay\Schema\TableDeclaration;

#[CoversClass(CatalogLookup::class)]
#[Small]
final class CatalogLookupTest extends TestCase
{
    public function testExposesLookupOutcome(): void
    {
        $table = new TableDeclaration(new QualifiedName(null, 'users'), RelationKind::BaseTable, []);
        $lookup = new CatalogLookup(TableResolutionKind::Declared, $table, [$table]);

        self::assertSame(TableResolutionKind::Declared, $lookup->kind);
        self::assertSame($table, $lookup->declaration);
        self::assertSame([$table], $lookup->candidates);
    }
}
