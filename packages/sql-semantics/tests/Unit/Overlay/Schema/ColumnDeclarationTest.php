<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\Schema\ColumnDeclaration;
use SqlSemantics\Overlay\TypeHint;

#[CoversClass(ColumnDeclaration::class)]
#[Small]
final class ColumnDeclarationTest extends TestCase
{
    public function testExposesColumnMetadata(): void
    {
        $col = new ColumnDeclaration('id', TypeHint::fromDeclaredType('INT'), Nullability::NonNull, false, false, true);

        self::assertSame('id', $col->name);
        self::assertTrue($col->primaryKey);
    }
}
