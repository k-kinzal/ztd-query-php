<?php

declare(strict_types=1);

namespace Fuzz\Target;

use PDO;
use PDOException;

/**
 * The MySQL account the equivalence target runs statements as, with rights on a database of its own only.
 */
final class MySqlFuzzUser
{
    /**
     * @param string $dsn PDO data source name of the MySQL server under test, without a database
     * @param string $rootPassword Password of the root account that creates the fuzz user
     */
    public function __construct(
        private readonly string $dsn,
        private readonly string $rootPassword,
    ) {
    }

    /**
     * Recreates the fuzz user with rights on its own database and opens a connection as that user.
     *
     * The run ends when the root account cannot do so, because the server is then gone.
     */
    public function connect(): PDO
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false];
        $user = MySqlEquivalence::USER;
        try {
            $root = new PDO($this->dsn, 'root', $this->rootPassword, $options);
            $root->exec("DROP USER IF EXISTS '{$user}'@'%'");
            $root->exec("CREATE USER '{$user}'@'%' IDENTIFIED BY '{$user}'");
            $root->exec("GRANT ALL ON `{$user}`.* TO '{$user}'@'%'");
            $pdo = new PDO($this->dsn, $user, $user, $options);
            $pdo->exec('SET SESSION max_execution_time = 2000');
            return $pdo;
        } catch (PDOException $failure) {
            fwrite(STDERR, "MySQL connection failed: {$failure->getMessage()}\n");
            exit(2);
        }
    }
}
