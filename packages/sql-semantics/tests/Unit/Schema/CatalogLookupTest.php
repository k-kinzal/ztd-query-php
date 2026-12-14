<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\CatalogLookup;
use SqlSemantics\Schema\TableDeclaration;

#[CoversClass(CatalogLookup::class)]
#[UsesClass(QualifiedName::class)]
#[UsesClass(TableDeclaration::class)]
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
