<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\DeclaredTypeParser;
use SqlSemantics\Nullability;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(TableDeclaration::class)]
#[UsesClass(QualifiedName::class)]
#[UsesClass(DeclaredTypeParser::class)]
#[UsesClass(ColumnDeclaration::class)]
#[UsesClass(TypeCategory::class)]
#[UsesClass(TypeHint::class)]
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
