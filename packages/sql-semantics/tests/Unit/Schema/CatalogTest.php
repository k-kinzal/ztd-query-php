<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\DeclaredTypeParser;
use SqlSemantics\Nullability;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Schema\CatalogLookup;
use SqlSemantics\Schema\CatalogReducer;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\ConstraintAlteration;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(Catalog::class)]
#[UsesClass(QualifiedName::class)]
#[UsesClass(CatalogLookup::class)]
#[UsesClass(CatalogReducer::class)]
#[UsesClass(TableDeclaration::class)]
#[UsesClass(DeclaredTypeParser::class)]
#[UsesClass(ColumnDeclaration::class)]
#[UsesClass(ConstraintAlteration::class)]
#[UsesClass(SchemaEffect::class)]
#[UsesClass(Span::class)]
#[UsesClass(TypeCategory::class)]
#[UsesClass(TypeHint::class)]
#[Small]
final class CatalogTest extends TestCase
{
    public function testResolveUsesSearchPathAndCaseRules(): void
    {
        $users = new TableDeclaration(new QualifiedName(null, 'users'), RelationKind::BaseTable, []);
        $catalog = new Catalog([$users], ['temp', 'main'], true, true, 'main');

        self::assertSame($users, $catalog->resolve(new QualifiedName(null, 'USERS'))->declaration);
        self::assertSame($users, $catalog->resolve(new QualifiedName('main', 'users'))->declaration);
        self::assertSame(TableResolutionKind::Missing, $catalog->resolve(new QualifiedName(null, 'orders'))->kind);
    }

    public function testWithAppendsDeclarations(): void
    {
        $users = new TableDeclaration(new QualifiedName(null, 'users'), RelationKind::BaseTable, []);
        $orders = new TableDeclaration(new QualifiedName(null, 'orders'), RelationKind::BaseTable, []);
        $catalog = (new Catalog([$users], ['main'], true, true, 'main'))->with($orders);

        self::assertSame($orders, $catalog->resolve(new QualifiedName(null, 'orders'))->declaration);
    }

    public function testApplyFoldsDdlEffects(): void
    {
        $id = new ColumnDeclaration('id', TypeHint::fromDeclaredType('INTEGER'), Nullability::NonNull, false, false, true);
        $name = new ColumnDeclaration('name', TypeHint::fromDeclaredType('TEXT'), Nullability::Nullable);
        $users = new TableDeclaration(new QualifiedName(null, 'users'), RelationKind::BaseTable, [$id, $name], true, null, ['rowid']);
        $catalog = new Catalog([$users], ['main'], true, true, 'main');

        $email = new ColumnDeclaration('email', TypeHint::fromDeclaredType('TEXT'));
        $altered = $catalog->apply(
            new SchemaEffect(new Span(0, 10), SchemaEffectKind::AlterTable, new QualifiedName(null, 'users'), null, false, new QualifiedName(null, 'accounts'), [$email], ['name'], ['id' => 'account_id']),
        );
        $accounts = $altered->resolve(new QualifiedName(null, 'accounts'))->declaration;
        self::assertNotNull($accounts);
        self::assertSame(['account_id', 'email'], array_map(static fn (ColumnDeclaration $c): string => $c->name, $accounts->columns));

        $dropped = $altered->apply(new SchemaEffect(new Span(0, 10), SchemaEffectKind::DropTable, new QualifiedName(null, 'accounts')));
        self::assertSame(TableResolutionKind::Missing, $dropped->resolve(new QualifiedName(null, 'accounts'))->kind);
    }
}
