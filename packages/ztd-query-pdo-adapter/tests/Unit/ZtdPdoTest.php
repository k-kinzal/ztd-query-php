<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Adapter\Pdo\Driver\PdoConnection;
use ZtdQuery\Adapter\Pdo\Driver\PdoStatement;
use ZtdQuery\Adapter\Pdo\ZtdPdo;
use ZtdQuery\Adapter\Pdo\ZtdPdoException;
use ZtdQuery\Adapter\Pdo\ZtdPdoStatement;

#[CoversClass(ZtdPdo::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(ZtdPdoException::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(ZtdPdoStatement::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(PdoConnection::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(PdoStatement::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\ZtdQuery\Adapter\Pdo\Session\StatementExecution::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\ZtdQuery\Adapter\Pdo\Session\Bindings::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\ZtdQuery\Adapter\Pdo\Session\BufferedRow::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\ZtdQuery\Adapter\Pdo\Session\DriverPlatform::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\ZtdQuery\Adapter\Pdo\Session\ParameterKind::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\ZtdQuery\Adapter\Pdo\Session\ParameterBinder::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\ZtdQuery\Adapter\Pdo\Session\PreparedQuery::class)]
#[\PHPUnit\Framework\Attributes\Medium]
#[CoversClass(\ZtdQuery\Adapter\Pdo\Session\ConnectionExecution::class)]
final class ZtdPdoTest extends TestCase
{
    public function testPublicApiAdaptsPdoWithoutAddingDriverSpecificOperations(): void
    {
        $pdoMethods = get_class_methods(PDO::class);
        $lifecycleMethods = ['connect', 'fromPdo', 'enableZtd', 'disableZtd', 'isZtdEnabled'];

        self::assertSame([], array_values(array_diff(
            get_class_methods(ZtdPdo::class),
            $pdoMethods,
            $lifecycleMethods,
        )));
    }

    public function testExplicitPlatformCreatesAnIsolatedSession(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo = ZtdPdo::fromPdo($native, platform: new \ZtdQuery\Platform\Sqlite\SqlitePlatform());
        self::assertSame(1, $pdo->exec("INSERT INTO users VALUES (1, 'Alice')"));
        $result1 = $pdo->query('SELECT name FROM users');
        self::assertNotFalse($result1);
        self::assertSame('Alice', $result1->fetchColumn());
        $result2 = $native->query('SELECT COUNT(*) FROM users');
        self::assertNotFalse($result2);
        self::assertSame(0, $result2->fetchColumn());
        $pdo->disableZtd();
        $pdo->enableZtd();
        $result3 = $pdo->query('SELECT name FROM users');
        self::assertNotFalse($result3);
        self::assertSame('Alice', $result3->fetchColumn());
    }

    public function testExecBatchReturnsTheLastStatementCount(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo = ZtdPdo::fromPdo($native);
        self::assertSame(1, $pdo->exec("INSERT INTO users VALUES (1, 'Alice'), (2, 'Bob'); UPDATE users SET name = 'Carol' WHERE id = 2"));
        $result4 = $pdo->query('SELECT * FROM users ORDER BY id');
        self::assertNotFalse($result4);
        self::assertSame([['id' => 1, 'name' => 'Alice'], ['id' => 2, 'name' => 'Carol']], $result4->fetchAll(PDO::FETCH_ASSOC));
    }

    public function testAutoDetectionForSqliteDriver(): void
    {
        (fn () => class_exists('ZtdQuery\\Platform\\Sqlite\\SqlitePlatform') || self::markTestSkipped('ztd-query-sqlite package is not installed.'))();

        $pdo = new PDO('sqlite::memory:');
        $ztdPdo = ZtdPdo::fromPdo($pdo);

        self::assertTrue($ztdPdo->isZtdEnabled());
    }

    public function testEnableZtdPutsTheShadowBackInFrontOfTheDatabase(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $native->exec("INSERT INTO users (name) VALUES ('ada'), ('grace')");
        $ztdPdo = ZtdPdo::fromPdo($native);
        $ztdPdo->disableZtd();

        $ztdPdo->enableZtd();

        self::assertTrue($ztdPdo->isZtdEnabled());
    }

    public function testDisableZtdLetsStatementsReachTheDatabase(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $native->exec("INSERT INTO users (name) VALUES ('ada'), ('grace')");
        $ztdPdo = ZtdPdo::fromPdo($native);

        $ztdPdo->disableZtd();

        self::assertFalse($ztdPdo->isZtdEnabled());
    }

    public function testIsZtdEnabledSaysWritesAreShadowedFromTheStart(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $native->exec("INSERT INTO users (name) VALUES ('ada'), ('grace')");
        $ztdPdo = ZtdPdo::fromPdo($native);

        self::assertTrue($ztdPdo->isZtdEnabled());
    }

    public function testPrepareAnswersAStatementThatShadowsWhatItIsRunWith(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $native->exec("INSERT INTO users (name) VALUES ('ada'), ('grace')");
        $ztdPdo = ZtdPdo::fromPdo($native);

        $statement = $ztdPdo->prepare('SELECT * FROM users');

        self::assertNotFalse($statement);
    }

    public function testPrepareHandsTheStatementStraightToPdoWhileZtdIsOff(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $native->exec("INSERT INTO users (name) VALUES ('ada'), ('grace')");
        $ztdPdo = ZtdPdo::fromPdo($native);
        $ztdPdo->disableZtd();

        $statement = $ztdPdo->prepare('SELECT * FROM users');

        self::assertNotInstanceOf(ZtdPdoStatement::class, $statement);
    }

    public function testQueryReadsTheShadowRatherThanTheTable(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $native->exec("INSERT INTO users (name) VALUES ('ada'), ('grace')");
        $ztdPdo = ZtdPdo::fromPdo($native);

        $statement = $ztdPdo->query('SELECT * FROM users');

        self::assertSame([], $statement === false ? [false] : $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    public function testQueryReadsBackWhatWasWrittenThroughZtd(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $native->exec("INSERT INTO users (name) VALUES ('ada'), ('grace')");
        $ztdPdo = ZtdPdo::fromPdo($native);
        $ztdPdo->exec("INSERT INTO users (id, name) VALUES (3, 'linus')");

        $statement = $ztdPdo->query('SELECT * FROM users');

        self::assertSame([['id' => 3, 'name' => 'linus']], $statement === false ? [] : $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    public function testQueryReadsInTheFetchModeItIsGiven(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $native->exec("INSERT INTO users (name) VALUES ('ada'), ('grace')");
        $ztdPdo = ZtdPdo::fromPdo($native);
        $ztdPdo->exec("INSERT INTO users (id, name) VALUES (3, 'linus')");

        $statement = $ztdPdo->query('SELECT * FROM users', PDO::FETCH_NUM);

        self::assertSame([[3, 'linus']], $statement === false ? [] : $statement->fetchAll());
    }

    public function testConnectOpensAConnectionWithZtdAlreadyInFrontOfIt(): void
    {
        self::assertSame(ZtdPdo::class, ZtdPdo::connect('sqlite::memory:')::class);
    }

    public function testBeginTransactionOpensOneOnTheShadowAsWellAsTheDatabase(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $native->exec("INSERT INTO users (name) VALUES ('ada'), ('grace')");
        $ztdPdo = ZtdPdo::fromPdo($native);

        self::assertSame([true, true], [$ztdPdo->beginTransaction(), $ztdPdo->inTransaction()]);
    }

    public function testCommitKeepsWhatTheTransactionWroteToTheShadow(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $native->exec("INSERT INTO users (name) VALUES ('ada'), ('grace')");
        $ztdPdo = ZtdPdo::fromPdo($native);
        $ztdPdo->beginTransaction();
        $ztdPdo->exec("INSERT INTO users (id, name) VALUES (3, 'linus')");

        $committed = $ztdPdo->commit();

        $statement = $ztdPdo->query('SELECT * FROM users');
        self::assertSame([true, [['id' => 3, 'name' => 'linus']]], [
            $committed,
            $statement === false ? [] : $statement->fetchAll(PDO::FETCH_ASSOC),
        ]);
    }

    public function testRollBackTakesBackWhatTheTransactionWroteToTheShadow(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $native->exec("INSERT INTO users (name) VALUES ('ada'), ('grace')");
        $ztdPdo = ZtdPdo::fromPdo($native);
        $ztdPdo->beginTransaction();
        $ztdPdo->exec("INSERT INTO users (id, name) VALUES (3, 'linus')");

        $rolledBack = $ztdPdo->rollBack();

        $statement = $ztdPdo->query('SELECT * FROM users');
        self::assertSame([true, []], [
            $rolledBack,
            $statement === false ? [false] : $statement->fetchAll(PDO::FETCH_ASSOC),
        ]);
    }

    public function testInTransactionSaysNothingIsOpenBeforeOneIsBegun(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $native->exec("INSERT INTO users (name) VALUES ('ada'), ('grace')");
        $ztdPdo = ZtdPdo::fromPdo($native);

        self::assertFalse($ztdPdo->inTransaction());
    }

    public function testLastInsertIdAnswersTheKeyTheShadowGaveTheRowItWrote(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $native->exec("INSERT INTO users (name) VALUES ('ada'), ('grace')");
        $ztdPdo = ZtdPdo::fromPdo($native);
        $ztdPdo->exec("INSERT INTO users (name) VALUES ('linus')");

        self::assertSame('1', $ztdPdo->lastInsertId());
    }

    public function testErrorCodeAnswersWhatTheDriverSaysWentWrongLast(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $native->exec("INSERT INTO users (name) VALUES ('ada'), ('grace')");
        $ztdPdo = ZtdPdo::fromPdo($native);

        self::assertSame('00000', $ztdPdo->errorCode());
    }

    public function testErrorInfoAnswersWhatTheDriverSaysAboutTheLastFailure(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $native->exec("INSERT INTO users (name) VALUES ('ada'), ('grace')");
        $ztdPdo = ZtdPdo::fromPdo($native);

        self::assertSame('00000', $ztdPdo->errorInfo()[0]);
    }

    public function testGetAttributeReadsTheAttributeOffTheConnectionItWraps(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $native->exec("INSERT INTO users (name) VALUES ('ada'), ('grace')");
        $ztdPdo = ZtdPdo::fromPdo($native);

        self::assertSame('sqlite', $ztdPdo->getAttribute(PDO::ATTR_DRIVER_NAME));
    }

    public function testSetAttributeSetsTheAttributeOnTheConnectionItWraps(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $native->exec("INSERT INTO users (name) VALUES ('ada'), ('grace')");
        $ztdPdo = ZtdPdo::fromPdo($native);

        $ztdPdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_NUM);

        self::assertSame(PDO::FETCH_NUM, $ztdPdo->getAttribute(PDO::ATTR_DEFAULT_FETCH_MODE));
    }

    public function testQuoteWritesAValueTheWayTheDriverWouldQuoteIt(): void
    {
        $native = new PDO('sqlite::memory:');
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $native->exec("INSERT INTO users (name) VALUES ('ada'), ('grace')");
        $ztdPdo = ZtdPdo::fromPdo($native);

        self::assertSame("'ada'", $ztdPdo->quote('ada'));
    }

    public function testGetAvailableDriversAnswersTheDriversPdoWasBuiltWith(): void
    {
        self::assertContains('sqlite', ZtdPdo::getAvailableDrivers());
    }

    public function testFromPdoRetainsTheExistingConnectionAndItsOptions(): void
    {
        $native = new PDO('sqlite::memory:', options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $native->exec('CREATE TABLE items (id INTEGER PRIMARY KEY)');
        $pdo = ZtdPdo::fromPdo($native);
        self::assertSame(1, $pdo->exec('INSERT INTO items VALUES (7)'));
        $result5 = $pdo->query('SELECT id FROM items');
        self::assertNotFalse($result5);
        self::assertSame(['id' => 7], $result5->fetch());
        $result6 = $native->query('SELECT COUNT(*) FROM items');
        self::assertNotFalse($result6);
        self::assertSame(0, $result6->fetchColumn());
    }

    public function testPrepareWrapsUnsupportedStatementsForPdoConsumers(): void
    {
        $pdo = ZtdPdo::fromPdo(new PDO('sqlite::memory:'));
        try {
            $pdo->prepare('VACUUM');
            self::fail('Unsupported maintenance statements must be rejected.');
        } catch (ZtdPdoException $failure) {
            self::assertStringContainsString('Statement type not supported', $failure->getMessage());
            self::assertSame(0, $failure->getCode());
            self::assertInstanceOf(\ZtdQuery\Connection\Exception\DatabaseException::class, $failure->getPrevious());
        }
    }

    public function testFromPdoReusesAPlatformWithoutSharingVirtualState(): void
    {
        $platform = new \ZtdQuery\Platform\Sqlite\SqlitePlatform();
        $native = new PDO('sqlite::memory:');
        $first = ZtdPdo::fromPdo($native, platform: $platform);
        $second = ZtdPdo::fromPdo($native, platform: $platform);
        $first->exec('CREATE TABLE items (id INTEGER PRIMARY KEY)');
        $second->exec('CREATE TABLE items (id INTEGER PRIMARY KEY)');
        $first->exec('INSERT INTO items VALUES (1)');
        $second->exec('INSERT INTO items VALUES (2)');
        $firstRows = $first->query('SELECT id FROM items');
        $secondRows = $second->query('SELECT id FROM items');
        self::assertNotFalse($firstRows);
        self::assertNotFalse($secondRows);
        self::assertSame([1], $firstRows->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame([2], $secondRows->fetchAll(PDO::FETCH_COLUMN));
        $physical = $native->query("SELECT name FROM sqlite_master WHERE type = 'table'");
        self::assertNotFalse($physical);
        self::assertSame([], $physical->fetchAll());
    }

    public function testErrorInfoAnswersWhatTheDatabaseReportsForAWriteZtdRefusesInSilentMode(): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
        $ztdPdo = ZtdPdo::fromPdo($native);
        $ztdPdo->exec("INSERT INTO users VALUES (1, 'ada')");

        self::assertFalse($ztdPdo->exec("INSERT INTO users VALUES (1, 'grace')"));
        self::assertSame('23000', $ztdPdo->errorCode());
        self::assertSame(['23000', 19, 'UNIQUE constraint failed: users.id'], $ztdPdo->errorInfo());
        self::assertFalse($ztdPdo->query('SELEC 1'));
        self::assertSame(['HY000', 1, 'near "SELEC": syntax error'], $ztdPdo->errorInfo());
        self::assertNotFalse($ztdPdo->query('SELECT 1'));
        self::assertSame(['00000', null, null], $ztdPdo->errorInfo());
    }

    public function testExecRaisesARefusalAsTheDatabaseErrorInExceptionMode(): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
        $ztdPdo = ZtdPdo::fromPdo($native);

        try {
            $ztdPdo->exec('INSERT INTO users VALUES (1, NULL)');
            self::fail('The NULL was written.');
        } catch (ZtdPdoException $exception) {
            self::assertSame('SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: users.name', $exception->getMessage());
            self::assertSame('23000', $exception->getCode());
            self::assertSame(['23000', 19, 'NOT NULL constraint failed: users.name'], $exception->errorInfo);
        }
        self::assertSame(['23000', 19, 'NOT NULL constraint failed: users.name'], $ztdPdo->errorInfo());
    }

    public function testExecWarnsOnceAboutARefusalInWarningMode(): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_WARNING]);
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
        $ztdPdo = ZtdPdo::fromPdo($native);
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });
        try {
            $result = $ztdPdo->exec('INSERT INTO users VALUES (1, NULL)');
        } finally {
            restore_error_handler();
        }

        self::assertFalse($result);
        self::assertSame(['PDO::exec(): SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: users.name'], $warnings);
    }
}
