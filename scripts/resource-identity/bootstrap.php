<?php
declare(strict_types=1);

use Dotenv\Dotenv;

define('BASE_PATH', dirname(__DIR__, 2));
define('CHECKOUTS', dirname(BASE_PATH));
require BASE_PATH . '/vendor/autoload.php';

function config(string $service, string $suffix = 'local'): array {
    $directory = CHECKOUTS . "/$service.elonn.$suffix";
    $originalEnv = $_ENV;
    $originalServer = $_SERVER;
    try {
        $_ENV = Dotenv::createArrayBacked($directory)->load();
        $_SERVER = [];
        return require "$directory/config/config.php";
    } finally {
        $_ENV = $originalEnv;
        $_SERVER = $originalServer;
    }
}
function developmentDatabase(array $config, bool $readOnly = true): PDO {
    return migrationDatabase($config, 'elonn_', $readOnly);
}

function migrationDatabase(array $config, string $prefix, bool $readOnly = true): PDO {
    $db = $config['database'];
    if (!in_array($db['host'], ['127.0.0.1', 'localhost'], true) || !str_starts_with($db['name'], $prefix)) {
        throw new RuntimeException('Expected a database local to the selected host');
    }
    $pdo = new PDO("mysql:host={$db['host']};port={$db['port']};dbname={$db['name']};charset=utf8mb4",
        $db['username'], $db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    if ($prefix === 'ljholida_elonn_') {
        // Match the UTC timestamps written by mariadb-dump during restore rehearsal.
        $pdo->exec("SET SESSION time_zone = '+00:00'");
    }
    if ($readOnly) {
        $pdo->exec('SET SESSION TRANSACTION READ ONLY');
        $pdo->beginTransaction();
    }
    return $pdo;
}
