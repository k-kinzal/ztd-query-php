<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\TableResolutionKind;
use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\RelationKind;
use SqlSemantics\Overlay\Schema\Catalog;
use SqlSemantics\Overlay\Schema\ColumnDeclaration;
use SqlSemantics\Overlay\Schema\SchemaEffect;
use SqlSemantics\Overlay\Schema\SchemaEffectKind;
use SqlSemantics\Overlay\Schema\TableDeclaration;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Overlay\TypeHint;
use SqlSemantics\Platform\Sqlite\Contract\AnalysisContext;
use SqlSemantics\Platform\Sqlite\Contract\GrammarRelease;
use SqlSemantics\Platform\Sqlite\Contract\LanguageProfile;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;

#[CoversClass(AnalysisContext::class)]
final class AnalysisContextTest extends TestCase
{
    public function testWithTablesAddsTablesImmutably(): void
    {
        $profile = new LanguageProfile(GrammarRelease::Sqlite3472, ParameterStyle::Native);
        $ctx = new AnalysisContext($profile, new Catalog([], ['main'], true, true, 'main'));
        $users = new TableDeclaration(new QualifiedName('main', 'users'), RelationKind::BaseTable, [new ColumnDeclaration('id', TypeHint::unknown())]);

        $next = $ctx->withTables($users);
        self::assertSame(TableResolutionKind::Missing, $ctx->catalog->resolve(new QualifiedName(null, 'users'))->kind);
        self::assertSame(TableResolutionKind::Declared, $next->catalog->resolve(new QualifiedName(null, 'users'))->kind);
    }

    public function testApplyEffectsUpdatesCatalog(): void
    {
        $profile = new LanguageProfile(GrammarRelease::Sqlite3472, ParameterStyle::Native);
        $ctx = new AnalysisContext($profile, new Catalog([], ['main'], true, true, 'main'));
        $users = new TableDeclaration(new QualifiedName('main', 'users'), RelationKind::BaseTable, [new ColumnDeclaration('id', TypeHint::unknown())]);

        $next = $ctx->applyEffects(new SchemaEffect(new Span(0, 10), SchemaEffectKind::CreateTable, $users->name, $users));
        self::assertSame(TableResolutionKind::Declared, $next->catalog->resolve(new QualifiedName(null, 'users'))->kind);
    }
}
