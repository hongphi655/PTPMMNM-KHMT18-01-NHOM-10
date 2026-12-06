<?php
declare(strict_types=1);

function loadEnv(string $envPath): array
{
    $vars = [];
    if (!is_file($envPath)) {
        return $vars;
    }
    $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }
        [$key, $val] = array_pad(explode('=', $trimmed, 2), 2, '');
        $vars[trim($key)] = trim($val);
    }
    return $vars;
}

$env = loadEnv(dirname(__DIR__, 2) . '/.env');

define('DB_HOST', $env['DB_HOST'] ?? '172.21.208.1');
define('DB_PORT', $env['DB_PORT'] ?? '5432');
define('DB_NAME', $env['DB_NAME'] ?? 'fit4111_qg');
define('DB_USER', $env['DB_USER'] ?? 'postgres');
define('DB_PASS', $env['DB_PASS'] ?? '123456');
define('PYTHON_SERVICE_URL', rtrim($env['PYTHON_SERVICE_URL'] ?? 'http://127.0.0.1:8000', '/'));

function getDbConnection(): PDO
{
    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', DB_HOST, DB_PORT, DB_NAME);
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    return $pdo;
}
