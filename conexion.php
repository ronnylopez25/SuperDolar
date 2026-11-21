<?php
declare(strict_types=1);

$databaseHost = getenv('DB_HOST') ?: 'localhost';
$databasePort = getenv('DB_PORT') ?: '5432';
$databaseName = getenv('DB_NAME') ?: 'postgres';
$databaseUser = getenv('DB_USER') ?: 'postgres';
$databasePassword = getenv('DB_PASSWORD') ?: '';

$dsn = sprintf(
    'pgsql:host=%s;port=%s;dbname=%s;sslmode=require',
    $databaseHost,
    $databasePort,
    $databaseName
);

try {
    $pdo = new PDO($dsn, $databaseUser, $databasePassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (PDOException $exception) {
    error_log('SuperDolar: error de conexión PostgreSQL: ' . $exception->getMessage());
    http_response_code(500);
    if (!empty($GLOBALS['superdolar_api_request'])) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'authorized' => false,
            'status' => 'error',
            'error_code' => 'DATABASE_ERROR',
            'message' => 'SuperDolar no pudo conectarse a la base de datos.',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    exit('SuperDolar no pudo conectarse a la base de datos.');
}
