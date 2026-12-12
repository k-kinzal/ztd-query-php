<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Upsert;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\Parser\Node;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Span;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Upsert\UpsertExpressions;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\Mutation\UpsertColumnSource;
use ZtdQuery\Shadow\Mutation\UpsertExpression;
use ZtdQuery\Shadow\Mutation\UpsertExpressionKind;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(UpsertExpressions::class)]
#[UsesClass(MySqlSchemaParser::class)]
#[UsesClass(SessionCatalog::class)]
#[UsesClass(StatementTokens::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Schema\MySqlColumnTypeMapper::class)]
final class UpsertExpressionsTest extends TestCase
{
    public function testAtReadsArithmeticOverTheExistingAndIncomingRows(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20), score INT)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = "INSERT INTO users VALUES (1, 'a', 2) ON DUPLICATE KEY UPDATE score = score + VALUES(score), name = 'x', id = -id";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $upsert = $insert->upsert;
        self::assertNotNull($upsert);
        $expressions = new UpsertExpressions($statement, $upsert, 'users', $sql);

        self::assertEquals(
            UpsertExpression::binary(
                UpsertExpressionKind::Add,
                UpsertExpression::column(UpsertColumnSource::Existing, 'score'),
                UpsertExpression::column(UpsertColumnSource::Incoming, 'score'),
            ),
            $expressions->at($upsert->assignments[0]->valueSpan),
        );
        self::assertEquals(UpsertExpression::literal('x'), $expressions->at($upsert->assignments[1]->valueSpan));
        self::assertEquals(
            UpsertExpression::unary(UpsertExpressionKind::UnaryMinus, UpsertExpression::column(UpsertColumnSource::Existing, 'id')),
            $expressions->at($upsert->assignments[2]->valueSpan),
        );
    }

    public function testAtReadsTheRowAliasAndItsColumnsAsTheIncomingRow(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20), score INT)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = "INSERT INTO users VALUES (1, 'a', 2) AS n (i, nm, sc) ON DUPLICATE KEY UPDATE score = n.score * 2, name = nm";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $upsert = $insert->upsert;
        self::assertNotNull($upsert);
        $expressions = new UpsertExpressions($statement, $upsert, 'users', $sql);

        self::assertEquals(
            UpsertExpression::binary(
                UpsertExpressionKind::Multiply,
                UpsertExpression::column(UpsertColumnSource::Incoming, 'score'),
                UpsertExpression::literal(2),
            ),
            $expressions->at($upsert->assignments[0]->valueSpan),
        );
        self::assertEquals(UpsertExpression::column(UpsertColumnSource::Incoming, 'name'), $expressions->at($upsert->assignments[1]->valueSpan));
    }

    public function testAtReadsParenthesesComparisonsAndLogic(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20), score INT)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = 'INSERT INTO users VALUES (1, NULL, 2) ON DUPLICATE KEY UPDATE score = (score > 5 AND NOT score = 3) OR users.score MOD 4 <= 1';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $upsert = $insert->upsert;
        self::assertNotNull($upsert);

        self::assertEquals(
            UpsertExpression::binary(
                UpsertExpressionKind::Or,
                UpsertExpression::binary(
                    UpsertExpressionKind::And,
                    UpsertExpression::binary(UpsertExpressionKind::Greater, UpsertExpression::column(UpsertColumnSource::Existing, 'score'), UpsertExpression::literal(5)),
                    UpsertExpression::unary(
                        UpsertExpressionKind::Not,
                        UpsertExpression::binary(UpsertExpressionKind::Equal, UpsertExpression::column(UpsertColumnSource::Existing, 'score'), UpsertExpression::literal(3)),
                    ),
                ),
                UpsertExpression::binary(
                    UpsertExpressionKind::LessOrEqual,
                    UpsertExpression::binary(UpsertExpressionKind::Modulo, UpsertExpression::column(UpsertColumnSource::Existing, 'score'), UpsertExpression::literal(4)),
                    UpsertExpression::literal(1),
                ),
            ),
            (new UpsertExpressions($statement, $upsert, 'users', $sql))->at($upsert->assignments[0]->valueSpan),
        );
    }

    public function testAtIsNullForAnExpressionZtdCannotEvaluate(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20), score INT)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = "INSERT INTO users VALUES (1, 'a', 2) ON DUPLICATE KEY UPDATE name = CONCAT(name, 'x'), score = score DIV 2, id = @next";
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $upsert = $insert->upsert;
        self::assertNotNull($upsert);
        $expressions = new UpsertExpressions($statement, $upsert, 'users', $sql);

        self::assertNull($expressions->at($upsert->assignments[0]->valueSpan));
        self::assertNull($expressions->at($upsert->assignments[1]->valueSpan));
        self::assertNull($expressions->at($upsert->assignments[2]->valueSpan));
        self::assertNull($expressions->at(new Span(0, 6)));
    }

    public function testExpressionReadsANodeOfTheStatement(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'INSERT INTO users (id, score) VALUES (1, 2) ON DUPLICATE KEY UPDATE score = score - 1.5';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $upsert = $insert->upsert;
        self::assertNotNull($upsert);
        $node = (new StatementTokens($statement))->nodeAt('expr', $upsert->assignments[0]->valueSpan);
        self::assertInstanceOf(Node::class, $node);

        self::assertEquals(
            UpsertExpression::binary(UpsertExpressionKind::Subtract, UpsertExpression::column(UpsertColumnSource::Existing, 'score'), UpsertExpression::literal(1.5)),
            (new UpsertExpressions($statement, $upsert, 'users', $sql))->expression($node),
        );
    }

    public function testExpressionRejectsAFunctionCall(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'INSERT INTO users (id, score) VALUES (1, 2) ON DUPLICATE KEY UPDATE score = ABS(score)';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $upsert = $insert->upsert;
        self::assertNotNull($upsert);
        $node = (new StatementTokens($statement))->nodeAt('expr', $upsert->assignments[0]->valueSpan);
        self::assertInstanceOf(Node::class, $node);

        self::expectException(UnsupportedSqlException::class);
        self::expectExceptionMessage('Unsupported UPSERT expression');

        (new UpsertExpressions($statement, $upsert, 'users', $sql))->expression($node);
    }

    public function testCompositeReadsABinaryOperation(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'INSERT INTO users (id, score) VALUES (1, 2) ON DUPLICATE KEY UPDATE score = score / 2';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $upsert = $insert->upsert;
        self::assertNotNull($upsert);
        $node = (new StatementTokens($statement))->nodeAt('bit_expr', $upsert->assignments[0]->valueSpan);
        self::assertInstanceOf(Node::class, $node);

        self::assertEquals(
            UpsertExpression::binary(UpsertExpressionKind::Divide, UpsertExpression::column(UpsertColumnSource::Existing, 'score'), UpsertExpression::literal(2)),
            (new UpsertExpressions($statement, $upsert, 'users', $sql))->composite(StatementTokens::children($node)),
        );
    }

    public function testCompositeIsNullForAShapeItDoesNotKnow(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'INSERT INTO users (id, score) VALUES (1, 2) ON DUPLICATE KEY UPDATE score = score DIV 2';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $upsert = $insert->upsert;
        self::assertNotNull($upsert);
        $node = (new StatementTokens($statement))->nodeAt('bit_expr', $upsert->assignments[0]->valueSpan);
        self::assertInstanceOf(Node::class, $node);
        $expressions = new UpsertExpressions($statement, $upsert, 'users', $sql);

        self::assertNull($expressions->composite(StatementTokens::children($node)));
        self::assertNull($expressions->composite([]));
    }

    public function testTernaryReadsABinaryOperationAndIsNullForAnUnknownOperator(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'INSERT INTO users (id, score) VALUES (1, 2) ON DUPLICATE KEY UPDATE score = score / 2';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $upsert = $insert->upsert;
        self::assertNotNull($upsert);
        $node = (new StatementTokens($statement))->nodeAt('bit_expr', $upsert->assignments[0]->valueSpan);
        self::assertInstanceOf(Node::class, $node);
        [$first, $second, $third] = StatementTokens::children($node);
        $expressions = new UpsertExpressions($statement, $upsert, 'users', $sql);

        self::assertEquals(
            UpsertExpression::binary(UpsertExpressionKind::Divide, UpsertExpression::column(UpsertColumnSource::Existing, 'score'), UpsertExpression::literal(2)),
            $expressions->ternary($first, $second, $third),
        );
        self::assertNull($expressions->ternary($first, $first, $third));
    }

    public function testLiteralDecodesStringsNumbersAndKeywords(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $sql = "INSERT INTO users (id, name) VALUES (1, 'a') ON DUPLICATE KEY UPDATE name = 'it''s', id = 42, score = NULL, active = FALSE";
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $upsert = $insert->upsert;
        self::assertNotNull($upsert);
        $tokens = new StatementTokens($statement);
        $expressions = new UpsertExpressions($statement, $upsert, 'users', $sql);

        self::assertEquals(UpsertExpression::literal("it's"), $expressions->literal($tokens->within($upsert->assignments[0]->valueSpan)[0]));
        self::assertEquals(UpsertExpression::literal(42), $expressions->literal($tokens->within($upsert->assignments[1]->valueSpan)[0]));
        self::assertEquals(UpsertExpression::literal(null), $expressions->literal($tokens->within($upsert->assignments[2]->valueSpan)[0]));
        self::assertEquals(UpsertExpression::literal(false), $expressions->literal($tokens->within($upsert->assignments[3]->valueSpan)[0]));
    }

    public function testLiteralRejectsATokenThatIsNotALiteral(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $sql = "INSERT INTO users (id, name) VALUES (1, 'a') ON DUPLICATE KEY UPDATE name = X'61'";
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $upsert = $insert->upsert;
        self::assertNotNull($upsert);
        $token = (new StatementTokens($statement))->within($upsert->assignments[0]->valueSpan)[0];

        self::expectException(UnsupportedSqlException::class);

        (new UpsertExpressions($statement, $upsert, 'users', $sql))->literal($token);
    }

    public function testColumnReadsTheTableQualifierAsTheExistingRow(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, score INT)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = 'INSERT INTO users VALUES (1, 2) AS n ON DUPLICATE KEY UPDATE score = users.Score, id = n.id';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $upsert = $insert->upsert;
        self::assertNotNull($upsert);
        $expressions = new UpsertExpressions($statement, $upsert, 'users', $sql);

        self::assertEquals(UpsertExpression::column(UpsertColumnSource::Existing, 'score'), $expressions->column($upsert->assignments[0]->valueSpan));
        self::assertEquals(UpsertExpression::column(UpsertColumnSource::Incoming, 'id'), $expressions->column($upsert->assignments[1]->valueSpan));
    }

    public function testColumnRejectsAnotherQualifierOrASpanWithoutAColumn(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'INSERT INTO users (id, score) VALUES (1, 2) ON DUPLICATE KEY UPDATE score = other.score, id = 5';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $upsert = $insert->upsert;
        self::assertNotNull($upsert);
        $expressions = new UpsertExpressions($statement, $upsert, 'users', $sql);

        self::assertNull($expressions->at($upsert->assignments[0]->valueSpan));
        self::expectException(UnsupportedSqlException::class);

        $expressions->column($upsert->assignments[1]->valueSpan);
    }

    public function testColumnNameReturnsTheColumnAReferenceBindsTo(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE users (id INT PRIMARY KEY, Score INT)');
        self::assertNotNull($definition);
        $registry->register('users', $definition);
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();
        $sql = 'INSERT INTO users VALUES (1, 2) ON DUPLICATE KEY UPDATE Score = score';
        $statement = $analyzer->analyze($sql, $context);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $upsert = $insert->upsert;
        self::assertNotNull($upsert);

        self::assertSame('Score', (new UpsertExpressions($statement, $upsert, 'users', $sql))->columnName($upsert->assignments[0]->valueSpan));
    }

    public function testColumnNameRejectsASpanWithoutAColumn(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'INSERT INTO users (id, score) VALUES (1, 2) ON DUPLICATE KEY UPDATE score = 3';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $upsert = $insert->upsert;
        self::assertNotNull($upsert);

        self::expectException(UnsupportedSqlException::class);

        (new UpsertExpressions($statement, $upsert, 'users', $sql))->columnName($upsert->assignments[0]->valueSpan);
    }

    public function testUnsupportedNamesTheStatement(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'INSERT INTO users (id) VALUES (1) ON DUPLICATE KEY UPDATE id = 2';
        $statement = $analyzer->analyze($sql);
        self::assertNotNull($statement);
        $insert = $statement->writeClauses()[0] ?? null;
        self::assertInstanceOf(InsertClause::class, $insert);
        $upsert = $insert->upsert;
        self::assertNotNull($upsert);

        $exception = (new UpsertExpressions($statement, $upsert, 'users', $sql))->unsupported();

        self::assertSame($sql, $exception->getSql());
        self::assertSame('Unsupported UPSERT expression', $exception->getCategory());
    }
}
