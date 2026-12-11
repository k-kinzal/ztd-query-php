<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Fuzz\Target\OracleTarget;

$dsn = getenv('MYSQL_DSN') ?: 'mysql:host=127.0.0.1;port=3306;dbname=test';
$user = getenv('MYSQL_USER') ?: 'root';
$password = getenv('MYSQL_PASSWORD') ?: 'root';
$version = getenv('MYSQL_VERSION') ?: null;

$pdo = new PDO($dsn, $user, $password, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$result = OracleTarget::forVersion($pdo, $version)->run();
echo sprintf(
    "MySQL oracle passed (%d valid, %d invalid queries matched server).\n",
    $result['valid'],
    $result['invalid'],
);
