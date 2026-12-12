<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Nullability;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\TypeCategory;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\TableDeclarations;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinition;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(SessionCatalog::class)]
#[UsesClass(MySqlStatementAnalyzer::class)]
#[UsesClass(MySqlSchemaParser::class)]
#[UsesClass(TableDeclarations::class)]
#[UsesClass(ShadowRelations::class)]
final class SessionCatalogTest extends TestCase
{
    public function testKnowsRelationsIsFalseForAnEmptySession(): void
    {
        self::assertFalse((new SessionCatalog(new MySqlStatementAnalyzer(), new TableDefinitionRegistry(), new ShadowStore(), new ViewDefinitionSet()))->knowsRelations());
    }

    public function testKnowsRelationsWithARegisteredTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);

        self::assertTrue((new SessionCatalog(new MySqlStatementAnalyzer(), $registry, new ShadowStore(), new ViewDefinitionSet()))->knowsRelations());
    }

    public function testKnowsRelationsWithShadowRows(): void
    {
        $shadowStore = new ShadowStore();
        $shadowStore->set('orders', [['id' => 1]]);

        self::assertTrue((new SessionCatalog(new MySqlStatementAnalyzer(), new TableDefinitionRegistry(), $shadowStore, new ViewDefinitionSet()))->knowsRelations());
    }

    public function testKnowsRelationsWithARemovedTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE gone (id INT)');
        self::assertNotNull($definition);
        $registry->register('gone', $definition);
        $registry->markRemoved('gone');

        self::assertTrue((new SessionCatalog(new MySqlStatementAnalyzer(), $registry, new ShadowStore(), new ViewDefinitionSet()))->knowsRelations());
    }

    public function testContextOfASessionWhoseOnlyTableWasDroppedIsCompleteAndEmpty(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE gone (id INT)');
        self::assertNotNull($definition);
        $registry->register('gone', $definition);
        $registry->markRemoved('gone');

        $context = (new SessionCatalog(new MySqlStatementAnalyzer(), $registry, new ShadowStore(), new ViewDefinitionSet()))->context();

        self::assertNotNull($context);
        self::assertTrue($context->catalog->complete);
        self::assertSame([], $context->catalog->tables);
    }

    public function testKnowsRelationsWithAView(): void
    {
        $views = new ViewDefinitionSet();
        $views->register('v', new ViewDefinition('SELECT 1 AS one', []));

        self::assertTrue((new SessionCatalog(new MySqlStatementAnalyzer(), new TableDefinitionRegistry(), new ShadowStore(), $views))->knowsRelations());
    }

    public function testContextAlsoDeclaresTheTablesInTheGivenDatabases(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);

        $context = (new SessionCatalog(new MySqlStatementAnalyzer(), $registry, new ShadowStore(), new ViewDefinitionSet()))->context(['app']);

        self::assertNotNull($context);
        self::assertSame(
            [[null, 'users'], ['app', 'users']],
            array_map(static fn (TableDeclaration $table): array => [$table->name->schema, $table->name->name], $context->catalog->tables),
        );
    }

    public function testDatabasesOfAreTheQualifiersOfHeldTablesWithoutACurrentDatabase(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $catalog = new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet());
        $statement = $analyzer->analyze('SELECT 1 FROM app.users, App.users AS u, app.orders, users', $catalog->context());
        self::assertNotNull($statement);

        self::assertSame(['app'], $catalog->databasesOf($statement));
        self::assertSame([], (new SessionCatalog(new MySqlStatementAnalyzer(null, null, 'test'), $registry, new ShadowStore(), new ViewDefinitionSet()))->databasesOf($statement));
    }

    public function testHoldsATableShadowRowsOrAView(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $shadowStore = new ShadowStore();
        $shadowStore->set('rows', [['id' => 1]]);
        $views = new ViewDefinitionSet();
        $views->register('names', new ViewDefinition('SELECT 1 AS id', []));
        $catalog = new SessionCatalog(new MySqlStatementAnalyzer(), $registry, $shadowStore, $views);

        self::assertSame([true, true, true, false], [$catalog->holds('users'), $catalog->holds('rows'), $catalog->holds('names'), $catalog->holds('other')]);
    }

    public function testInDatabaseNamesTheDeclarationInTheDatabase(): void
    {
        $table = new TableDeclaration(new \SqlSemantics\QualifiedName(null, 'users'), RelationKind::BaseTable, [new ColumnDeclaration('id', (new TableDeclarations())->type('INT'), Nullability::NonNull)], primaryKey: ['id']);

        $moved = SessionCatalog::inDatabase($table, 'app');

        self::assertSame(['app', 'users', ['id']], [$moved->name->schema, $moved->name->name, $moved->primaryKey]);
        self::assertSame($table->columns, $moved->columns);
    }

    public function testContextIsNullForAnEmptySession(): void
    {
        self::assertNull((new SessionCatalog(new MySqlStatementAnalyzer(), new TableDefinitionRegistry(), new ShadowStore(), new ViewDefinitionSet()))->context());
    }

    public function testContextDeclaresTablesShadowRowsAndViewsInACompleteCatalog(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20) NOT NULL)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $shadowStore = new ShadowStore();
        $shadowStore->set('orders', [['id' => 1, 'total' => 3], ['id' => 2, 'note' => 'x']]);
        $shadowStore->set('USERS', [['id' => 1, 'name' => 'a']]);
        $views = new ViewDefinitionSet();
        $views->register('v', new ViewDefinition('SELECT id, name AS n FROM users', ['users']));
        $views->register('w', new ViewDefinition('SELECT n FROM v', ['v']));

        $context = (new SessionCatalog(new MySqlStatementAnalyzer(), $registry, $shadowStore, $views))->context();

        self::assertNotNull($context);
        self::assertTrue($context->catalog->complete);
        self::assertSame(
            [
                ['users', RelationKind::BaseTable, true, [['id', TypeCategory::Integer, Nullability::NonNull], ['name', TypeCategory::Text, Nullability::NonNull]]],
                ['orders', RelationKind::BaseTable, false, [['id', TypeCategory::Unknown, Nullability::Nullable], ['total', TypeCategory::Unknown, Nullability::Nullable], ['note', TypeCategory::Unknown, Nullability::Nullable]]],
                ['v', RelationKind::View, true, [['id', TypeCategory::Integer, Nullability::NonNull], ['n', TypeCategory::Text, Nullability::NonNull]]],
                ['w', RelationKind::View, true, [['n', TypeCategory::Text, Nullability::NonNull]]],
            ],
            array_map(static fn (TableDeclaration $table): array => [
                $table->name->name,
                $table->kind,
                $table->complete,
                array_map(static fn (ColumnDeclaration $column): array => [$column->name, $column->type->category, $column->nullability], $table->columns),
            ], $context->catalog->tables),
        );
    }

    public function testContextKeepsATableOverAViewOfTheSameName(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $views = new ViewDefinitionSet();
        $views->register('Users', new ViewDefinition('SELECT 1 AS one', []));

        $context = (new SessionCatalog(new MySqlStatementAnalyzer(), $registry, new ShadowStore(), $views))->context();

        self::assertNotNull($context);
        self::assertSame(
            [['users', RelationKind::BaseTable]],
            array_map(static fn (TableDeclaration $table): array => [$table->name->name, $table->kind], $context->catalog->tables),
        );
    }

    public function testContextReadsEnumMembersUnderTheSessionMode(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse("CREATE TABLE t (e ENUM('a\\\\b'))");
        self::assertNotNull($definition);
        $registry->register('t', $definition);
        $analyzer = new MySqlStatementAnalyzer(null, \SqlSemantics\Platform\MySql\Mode::fromString('NO_BACKSLASH_ESCAPES'));

        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();

        self::assertNotNull($context);
        self::assertSame(['a\\\\b'], $context->catalog->tables[0]->columns[0]->type->enumValues);
    }

    public function testViewDeclaresTheResultColumnsOfItsQuery(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $analyzer = new MySqlStatementAnalyzer();
        $catalog = new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet());
        $context = $catalog->context();
        self::assertNotNull($context);

        $view = $catalog->view(new TableDeclarations(), 'v', 'SELECT name, id + 1 FROM users', $context);

        self::assertSame('v', $view->name->name);
        self::assertSame(RelationKind::View, $view->kind);
        self::assertTrue($view->complete);
        self::assertSame(
            [['name', TypeCategory::Text, Nullability::Nullable], ['id + 1', TypeCategory::Integer, Nullability::Unknown]],
            array_map(static fn (ColumnDeclaration $column): array => [$column->name, $column->type->category, $column->nullability], $view->columns),
        );
    }

    public function testViewOfAQueryThatDoesNotParseIsAnIncompleteViewWithoutColumns(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $catalog = new SessionCatalog($analyzer, new TableDefinitionRegistry(), new ShadowStore(), new ViewDefinitionSet());

        $view = $catalog->view(new TableDeclarations(), 'v', 'SELEC 1', $analyzer->semantics()->context());

        self::assertSame('v', $view->name->name);
        self::assertFalse($view->complete);
        self::assertSame([], $view->columns);
    }
}
