<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Platform\Postgres\Rewrite\Shadow\ShadowCtes;
use ZtdQuery\Platform\Postgres\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\Postgres\Sql\Analysis\PgSqlStatementAnalyzer;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;

#[CoversClass(ShadowCtes::class)]
final class ShadowCtesTest extends TestCase
{
    public function testForDefinesTheReadRelationsDependenciesFirst(): void
    {
        $ctes = new ShadowCtes(self::relations(), new PgSqlStatementAnalyzer());

        self::assertSame([
            '"users" AS MATERIALIZED (SELECT CAST(\'7\' AS INTEGER) AS "id")',
            '"names" AS MATERIALIZED (SELECT id FROM users)',
        ], $ctes->for(AnalyzedSql::statement('SELECT * FROM names')));
        self::assertSame([], $ctes->for(AnalyzedSql::statement('WITH users AS (SELECT 1) SELECT * FROM users'), ['users']));
    }

    public function testResolveAddsADefinitionAfterItsDependencies(): void
    {
        $definitions = [];

        (new ShadowCtes(self::relations(), new PgSqlStatementAnalyzer()))->resolve('names', $definitions);

        self::assertSame(['users', 'names'], array_keys($definitions));
    }

    public function testReferencedNamesListsTheShadowedRelationsAStatementReads(): void
    {
        $ctes = new ShadowCtes(self::relations(), new PgSqlStatementAnalyzer());

        self::assertSame(['users', 'names'], $ctes->referencedNames(AnalyzedSql::statement('SELECT * FROM users, names, other')));
    }

    public function testDefinitionRendersRowsAndViews(): void
    {
        $ctes = new ShadowCtes(self::relations(), new PgSqlStatementAnalyzer());
        $pending = [];

        self::assertSame('"names" AS MATERIALIZED (SELECT id FROM users)', $ctes->definition('names', $pending));
        self::assertSame(['users'], $pending);
        self::assertNull($ctes->definition('missing', $pending));
        self::assertNull((new ShadowCtes(new ShadowRelations(['e' => ['rows' => [], 'columns' => [], 'columnTypes' => []]]), new PgSqlStatementAnalyzer()))->definition('e', $pending));
    }

    public function testBodyRewritesAViewQueryToReadTheShadow(): void
    {
        $ctes = new ShadowCtes(self::relations(), new PgSqlStatementAnalyzer(), AnalyzedSql::context(AnalyzedSql::users()));
        $pending = [];

        self::assertSame('SELECT users.id FROM users', $ctes->body('SELECT public.users.id FROM public.users;', $pending));
        self::assertSame(['users'], $pending);
        self::assertSame('NOT SQL', $ctes->body('NOT SQL', $pending));
    }

    /**
     * Returns the shadow of `users` with one row and the view `names` over it.
     */
    public static function relations(): ShadowRelations
    {
        return new ShadowRelations([
            'users' => ['rows' => [['id' => 7]], 'columns' => ['id'], 'columnTypes' => ['id' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INTEGER')]],
            'names' => ['viewSql' => 'SELECT id FROM users'],
        ]);
    }

}
