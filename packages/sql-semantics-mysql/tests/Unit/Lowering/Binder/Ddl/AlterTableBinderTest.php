<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder\Ddl;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\AlterTableBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\AlterTableChanges;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Scope;
use SqlSemantics\Platform\MySql\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\MySql\Platform;
use SqlSemantics\Platform\MySql\Semantics;
use SqlSemantics\QualifiedName;
use SqlSemantics\Span;
use SqlSemantics\StatementKind;

#[CoversClass(AlterTableBinder::class)]
final class AlterTableBinderTest extends TestCase
{
    public function testBindRecordsTheEffectAndTheTablesTheStatementNames(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql847);
        $items = (new Semantics('8.4.7'))->analyze('CREATE TABLE items (id INT PRIMARY KEY, value INT)');
        $stmt = DdlBinder::findDescendant($platform->parser($profile)->parse('ALTER TABLE items ADD CONSTRAINT fk FOREIGN KEY (value) REFERENCES parents (id)'), ['alter_table_stmt']);
        self::assertNotNull($stmt);
        $builder = new StatementAnalysisBuilder();
        $selectBinder = new SelectBinder($builder);

        (new AlterTableBinder($builder, $selectBinder->exprBinder(), new DdlBinder($builder, $selectBinder)))->bind($stmt, new Scope($platform->context($profile, null, $items->declarations(), true)->catalog));

        self::assertSame(StatementKind::AlterTable, $builder->statementKind);
        self::assertSame(['fk'], array_map(static fn ($key): ?string => $key->name, $builder->build()->schemaEffects[0]->addedForeignKeys));
        self::assertSame([['items', TableResolutionKind::Declared], ['parents', TableResolutionKind::Missing]], array_map(static fn ($ref): array => [$ref->name->name, $ref->resolution], $builder->tables));
        self::assertSame([], $builder->diagnostics);
    }

    public function testBindColumnsBindsBeforeAndAfterTheStatementAndReportsDuplicates(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql847);
        $items = (new Semantics('8.4.7'))->analyze('CREATE TABLE items (id INT PRIMARY KEY, value INT)')->declarations()[0];
        $tree = $platform->parser($profile)->parse('ALTER TABLE items DROP COLUMN value, ADD COLUMN id INT');
        $changes = new AlterTableChanges();
        $changes->droppedColumns = ['value'];
        $changes->addedColumns = [$items->columns[0]];
        $changes->existingColumns = [[DdlBinder::findAllDescendants($tree, ['ident'])[1], true]];
        $builder = new StatementAnalysisBuilder();
        $selectBinder = new SelectBinder($builder);
        $binder = new AlterTableBinder($builder, $selectBinder->exprBinder(), new DdlBinder($builder, $selectBinder));

        $binder->bindColumns($changes, $changes->effect(new Span(0, 10), new QualifiedName(null, 'items')), $items, new Scope($platform->context($profile, null, [$items], true)->catalog));

        self::assertSame(['value'], array_map(static fn ($ref): ?string => $ref->column?->name, $builder->columns));
        self::assertSame(["Duplicate column name 'id'."], array_map(static fn ($diagnostic): string => $diagnostic->message, $builder->diagnostics));
    }
}
