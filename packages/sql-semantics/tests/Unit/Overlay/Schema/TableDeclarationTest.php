<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\RelationKind;
use SqlSemantics\Overlay\Schema\ColumnDeclaration;
use SqlSemantics\Overlay\Schema\TableDeclaration;
use SqlSemantics\Overlay\TypeHint;

#[CoversClass(TableDeclaration::class)]
#[Small]
final class TableDeclarationTest extends TestCase
{
    public function testFindColumnsLooksUpByNameWithCaseRules(): void
    {
        $id = new ColumnDeclaration('id', TypeHint::fromDeclaredType('INT'), Nullability::NonNull);
        $table = new TableDeclaration(new QualifiedName(null, 'users'), RelationKind::BaseTable, [$id], true, null, ['rowid']);

        self::assertSame([$id], $table->findColumns('ID', true));
        self::assertSame([], $table->findColumns('ID', false));
    }

    public function testHasImplicitColumnChecksSystemColumns(): void
    {
        $table = new TableDeclaration(new QualifiedName(null, 'users'), RelationKind::BaseTable, [], true, null, ['rowid']);

        self::assertTrue($table->hasImplicitColumn('ROWID', true));
        self::assertFalse($table->hasImplicitColumn('oid', true));
    }
}
