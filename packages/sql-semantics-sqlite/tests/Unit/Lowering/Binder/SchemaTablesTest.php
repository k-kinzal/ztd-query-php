<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\SchemaTables;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\TableDefinitionBinder;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\TypeMapper;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(SchemaTables::class)]
#[UsesClass(TableDefinitionBinder::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(TypeMapper::class)]
final class SchemaTablesTest extends TestCase
{
    /**
     * @return array<string, array{?string, string, ?string}>
     */
    public static function providerNames(): array
    {
        return [
            'schema table' => [null, 'sqlite_schema', 'main'],
            'legacy name in another case' => [null, 'SQLITE_MASTER', 'main'],
            'temp schema table' => [null, 'sqlite_temp_schema', 'temp'],
            'legacy temp name' => [null, 'sqlite_temp_master', 'temp'],
            'schema table of main' => ['main', 'sqlite_master', 'main'],
            'schema table of an attached schema' => ['Aux', 'sqlite_schema', 'aux'],
            'schema table of an unknown schema' => ['other', 'sqlite_schema', null],
            'temp schema table in main' => ['main', 'sqlite_temp_master', null],
            'temp under the main name' => ['temp', 'sqlite_master', 'temp'],
            'temp under the temp name' => ['TEMP', 'sqlite_temp_schema', 'temp'],
            'other table in temp' => ['temp', 'users', null],
            'other table' => [null, 'sqlite_sequence', null],
        ];
    }

    #[DataProvider('providerNames')]
    public function testSchemaOfFollowsHowSqliteFindsTheSchemaTable(?string $schema, string $name, ?string $expected): void
    {
        $catalog = new Catalog([], ['temp', 'main', 'aux'], true, true, 'main');

        self::assertSame($expected, SchemaTables::schemaOf($catalog, new QualifiedName($schema, $name)));
    }

    public function testResolveDeclaresTheSchemaTableTheCatalogLacks(): void
    {
        $lookup = SchemaTables::resolve(new Catalog([], ['temp', 'main'], true, true, 'main'), new QualifiedName('temp', 'sqlite_schema'));

        self::assertSame(TableResolutionKind::Declared, $lookup->kind);
        self::assertSame('temp.sqlite_temp_master', $lookup->declaration?->name->toString());
    }

    public function testResolvePrefersTheCatalogDeclaration(): void
    {
        $declared = new TableDeclaration(new QualifiedName(null, 'sqlite_master'), RelationKind::BaseTable, [new ColumnDeclaration('x', TypeHint::unknown())]);
        $lookup = SchemaTables::resolve(new Catalog([$declared], ['temp', 'main'], true, true, 'main'), new QualifiedName(null, 'sqlite_master'));

        self::assertSame($declared, $lookup->declaration);
    }

    public function testResolveLeavesOtherNamesToTheCatalog(): void
    {
        $lookup = SchemaTables::resolve(new Catalog([], ['temp', 'main'], true, true, 'main'), new QualifiedName(null, 'users'));

        self::assertSame(TableResolutionKind::Missing, $lookup->kind);
    }

    public function testDeclarationHasTheColumnsAndTypesSqliteDeclares(): void
    {
        $table = SchemaTables::declaration('main');

        self::assertSame(['type', 'name', 'tbl_name', 'rootpage', 'sql'], array_map(static fn (ColumnDeclaration $c): string => $c->name, $table->columns));
        self::assertSame(
            [TypeCategory::Text, TypeCategory::Text, TypeCategory::Text, TypeCategory::Integer, TypeCategory::Text],
            array_map(static fn (ColumnDeclaration $c): TypeCategory => $c->type->category, $table->columns),
        );
        self::assertSame(['rowid', '_rowid_', 'oid'], $table->implicitColumns);
    }
}
