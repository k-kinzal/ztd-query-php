<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Platform\PostgreSql\Contract\AnalysisContext;
use SqlSemantics\Platform\PostgreSql\Semantics;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;

#[CoversClass(AnalysisContext::class)]
final class AnalysisContextTest extends TestCase
{
    public function testWithTablesRegistersDeclarationsImmutably(): void
    {
        $semantics = new Semantics();
        $ctx = $semantics->context([]);
        $decl = new TableDeclaration(new QualifiedName('public', 'users'), RelationKind::BaseTable, []);
        $next = $ctx->withTables($decl);

        self::assertSame(TableResolutionKind::Declared, $next->catalog->resolve(new QualifiedName(null, 'users'))->kind);
        self::assertSame(TableResolutionKind::Missing, $ctx->catalog->resolve(new QualifiedName(null, 'users'))->kind);
    }

    public function testApplyEffectsUpdatesCatalog(): void
    {
        $semantics = new Semantics();
        $ctx = $semantics->context([]);
        $decl = new TableDeclaration(new QualifiedName('public', 'items'), RelationKind::BaseTable, []);
        $create = new SchemaEffect(new Span(0, 10), SchemaEffectKind::CreateTable, $decl->name, $decl);
        $drop = new SchemaEffect(new Span(0, 10), SchemaEffectKind::DropTable, $decl->name);

        $created = $ctx->applyEffects($create);
        self::assertSame(TableResolutionKind::Declared, $created->catalog->resolve(new QualifiedName(null, 'items'))->kind);

        $dropped = $created->applyEffects($drop);
        self::assertSame(TableResolutionKind::Missing, $dropped->catalog->resolve(new QualifiedName(null, 'items'))->kind);
    }
}
