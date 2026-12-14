<?php

declare(strict_types=1);

namespace Tests\Fake;

use Container\Endpoint;
use Container\MySqlRelease;
use PDO;
use PDOStatement;
use RuntimeException;
use ZtdQuery\Adapter\Pdo\Driver\PdoConnection;
use ZtdQuery\Config\ZtdConfig;
use ZtdQuery\Platform\Sqlite\SqlitePlatform;
use ZtdQuery\QueryExecutor;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;
use ZtdQuery\Schema\TableDefinition;

/**
 * The MySQL table the column metadata tests read, and what getColumnMeta() reports for a read of it.
 */
final class ColumnMetas
{
    /**
     * A table with a column of every type whose metadata ZTD describes, its keys and its defaults.
     */
    public static function table(): string
    {
        return <<<'SQL'
            CREATE TABLE meta (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(50) NOT NULL,
                qty INT NOT NULL DEFAULT 0,
                price DECIMAL(8,2) NULL,
                weight DOUBLE NULL,
                active BOOLEAN NOT NULL DEFAULT TRUE,
                tiny TINYINT,
                small SMALLINT UNSIGNED,
                medium MEDIUMINT,
                big BIGINT UNSIGNED NOT NULL DEFAULT 0,
                amount DECIMAL(5) UNSIGNED,
                ratio FLOAT,
                bits BIT(8),
                born DATE,
                seen DATETIME(3),
                stamp TIMESTAMP NULL,
                changed TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                span TIME,
                yr YEAR,
                code CHAR(10),
                latin VARCHAR(20) CHARACTER SET latin1,
                raw BINARY(4),
                vraw VARBINARY(8),
                note TINYTEXT,
                body TEXT NOT NULL,
                story MEDIUMTEXT,
                book LONGTEXT,
                data BLOB,
                mood ENUM('happy', 'sad'),
                tags SET('a', 'bb', 'ccc'),
                doc JSON,
                email VARCHAR(100) NOT NULL,
                UNIQUE KEY (email),
                UNIQUE KEY (code, born)
            )
            SQL;
    }

    /**
     * The rows the table holds.
     */
    public static function rows(): string
    {
        return "INSERT INTO meta (name, body, email) VALUES ('a', 'b', 'a@example.com'), ('b', 'c', 'b@example.com')";
    }

    /**
     * Connect to the MySQL server of the environment in the character set, with prepares emulated or not.
     */
    public static function connect(string $charset, bool $emulated): PDO
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $endpoint->host, $endpoint->port, $endpoint->database, $charset);

        return new PDO($dsn, $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => $emulated]);
    }

    /**
     * Run the read with query(), or with prepare() and execute(), and answer what getColumnMeta() reports for each
     * column of its result.
     *
     * @return list<array<string, mixed>|false>
     *
     * @throws RuntimeException When the read does not run
     */
    public static function of(PDO $connection, string $query, bool $prepared): array
    {
        $statement = $prepared ? $connection->prepare($query) : $connection->query($query);
        if (!$statement instanceof PDOStatement || ($prepared && !$statement->execute())) {
            throw new RuntimeException(sprintf('The read did not run: %s', $query));
        }
        $meta = [];
        for ($column = 0; $column < $statement->columnCount(); $column++) {
            $meta[] = $statement->getColumnMeta($column);
        }

        return $meta;
    }

    /**
     * A session, on an SQLite connection, whose table meta has an AUTO_INCREMENT primary key id INT, a name
     * VARCHAR(50) NOT NULL and an active TINYINT(1).
     */
    public static function session(): QueryExecutor
    {
        $executor = new QueryExecutor(new PdoConnection(new PDO('sqlite::memory:')), new SqlitePlatform(), ZtdConfig::default());
        $executor->session()->registry()->register('meta', new TableDefinition(
            ['id', 'name', 'active'],
            ['id' => 'INT', 'name' => 'VARCHAR(50)', 'active' => 'TINYINT(1)'],
            ['id'],
            ['id', 'name'],
            [],
            identityStrategies: ['id' => IdentityGenerationStrategy::MaxValue],
        ));

        return $executor;
    }
}
