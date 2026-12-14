<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Platform\Sqlite\Contract\AnalysisContext;
use SqlSemantics\Platform\Sqlite\Contract\GrammarRelease;
use SqlSemantics\Platform\Sqlite\Contract\LanguageProfile;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;
use SqlSemantics\TypeHint;

#[CoversClass(AnalysisContext::class)]
#[UsesClass(LanguageProfile::class)]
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
