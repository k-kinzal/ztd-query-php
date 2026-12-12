<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Fuzz\Target\OracleTarget;

$dsn = getenv('PG_DSN') ?: 'pgsql:host=127.0.0.1;port=5432;dbname=postgres';
$user = getenv('PG_USER') ?: 'postgres';
$password = getenv('PG_PASSWORD') ?: 'postgres';
$version = getenv('PG_VERSION') ?: null;

$pdo = new PDO($dsn, $user, $password, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$result = OracleTarget::forVersion($pdo, $version)->run();
echo sprintf(
    "PostgreSQL oracle passed (%d valid, %d invalid queries matched server).\n",
    $result['valid'],
    $result['invalid'],
);
