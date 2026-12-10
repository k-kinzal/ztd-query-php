<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\TableResolutionKind;
use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\RelationKind;
use SqlSemantics\Overlay\Schema\SchemaEffect;
use SqlSemantics\Overlay\Schema\SchemaEffectKind;
use SqlSemantics\Overlay\Schema\TableDeclaration;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Platform\PostgreSql\Contract\AnalysisContext;
use SqlSemantics\Platform\PostgreSql\Semantics;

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
