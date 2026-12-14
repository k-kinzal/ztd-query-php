<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Platform\MySql\Contract\AnalysisContext;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
use SqlSemantics\Platform\MySql\Contract\SearchPath;
use SqlSemantics\Platform\MySql\Platform;
use SqlSemantics\Platform\MySql\Semantics;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;

#[CoversClass(AnalysisContext::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(SearchPath::class)]
#[UsesClass(Platform::class)]
#[UsesClass(Semantics::class)]
final class AnalysisContextTest extends TestCase
{
    public function testWithTablesRegistersDeclarationsImmutably(): void
    {
        $semantics = new Semantics();
        $empty = $semantics->context([]);
        $table = new TableDeclaration(new QualifiedName('(current)', 'users'), RelationKind::BaseTable, []);

        $updated = $empty->withTables($table);

        self::assertSame(TableResolutionKind::Missing, $empty->catalog->resolve(new QualifiedName(null, 'users'))->kind);
        self::assertSame(TableResolutionKind::Declared, $updated->catalog->resolve(new QualifiedName(null, 'users'))->kind);
    }

    public function testApplyEffectsAppliesDropToCatalog(): void
    {
        $semantics = new Semantics();
        $table = new TableDeclaration(new QualifiedName('(current)', 'users'), RelationKind::BaseTable, []);
        $ctx = $semantics->context([])->withTables($table);
        $dropped = $ctx->applyEffects(new SchemaEffect(new Span(0, 10), SchemaEffectKind::DropTable, $table->name));

        self::assertSame(TableResolutionKind::Missing, $dropped->catalog->resolve(new QualifiedName(null, 'users'))->kind);
        self::assertSame(TableResolutionKind::Declared, $ctx->catalog->resolve(new QualifiedName(null, 'users'))->kind);
    }
}
