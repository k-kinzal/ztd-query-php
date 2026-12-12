<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering\Binder;

use function in_array;

use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\TypeMapper;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Schema\CatalogLookup;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\TableDeclaration;

/**
 * Resolves the schema tables every SQLite database has, whether or not the context declares them.
 *
 * Each schema holds one schema table (https://sqlite.org/schematab.html). In `main` and in an attached schema it is
 * `sqlite_schema`, also named `sqlite_master`; in `temp` it is `sqlite_temp_schema`, also named `sqlite_temp_master`,
 * and `temp.sqlite_schema` and `temp.sqlite_master` name it too. An unqualified `sqlite_schema` is the one of `main`.
 * A declaration in the context comes first, as a table SQLite finds by name comes before the schema table.
 *
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class SchemaTables
{
    /**
     * The columns of a schema table with their declared types: `type`, `name`, `tbl_name`, `rootpage` and `sql`.
     */
    public const COLUMNS = ['type' => 'TEXT', 'name' => 'TEXT', 'tbl_name' => 'TEXT', 'rootpage' => 'INT', 'sql' => 'TEXT'];

    /**
     * Resolves a relation name against the catalog, and then against the schema tables.
     */
    public static function resolve(Catalog $catalog, QualifiedName $name): CatalogLookup
    {
        $lookup = $catalog->resolve($name);
        if ($lookup->kind === TableResolutionKind::Declared || $lookup->kind === TableResolutionKind::Ambiguous) {
            return $lookup;
        }
        $schema = self::schemaOf($catalog, $name);
        if ($schema === null) {
            return $lookup;
        }
        $table = self::declaration($schema);

        return new CatalogLookup(TableResolutionKind::Declared, $table, [$table]);
    }

    /**
     * Returns the schema whose schema table the name denotes, or null when it denotes none.
     */
    public static function schemaOf(Catalog $catalog, QualifiedName $name): ?string
    {
        $table = NameCodec::normalize($name->name);
        $main = in_array($table, ['sqlite_schema', 'sqlite_master'], true);
        $temp = in_array($table, ['sqlite_temp_schema', 'sqlite_temp_master'], true);
        if ($name->schema === null) {
            return $main ? 'main' : ($temp ? 'temp' : null);
        }
        $schema = NameCodec::normalize($name->schema);
        if ($schema === 'temp') {
            return $main || $temp ? 'temp' : null;
        }
        if (!$main) {
            return null;
        }
        foreach ($catalog->searchPath as $known) {
            if (NameCodec::normalize($known) === $schema) {
                return $schema;
            }
        }

        return null;
    }

    /**
     * Builds the declaration of the schema table of a schema, under the name SQLite stores it by.
     */
    public static function declaration(string $schema): TableDeclaration
    {
        $columns = [];
        foreach (self::COLUMNS as $column => $type) {
            $columns[] = new ColumnDeclaration($column, TypeMapper::fromDeclaredType($type));
        }

        return new TableDeclaration(
            new QualifiedName($schema, $schema === 'temp' ? 'sqlite_temp_master' : 'sqlite_master'),
            RelationKind::BaseTable,
            $columns,
            true,
            implicitColumns: TableDefinitionBinder::buildImplicitColumns($columns, false),
        );
    }
}
