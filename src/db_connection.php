
<?php
declare(strict_types=1);

function getDatabaseConnection(): PDO
{
    $host = getenv('DB_HOST');
    $port = getenv('DB_PORT') ?: '5432';
    $database = getenv('DB_NAME');
    $username = getenv('DB_USER');
    $password = getenv('DB_PASSWORD');

    if (!$host || !$database || !$username || $password === false) {
        throw new RuntimeException(
            'Database environment variables are missing.'
        );
    }

    $dsn = "pgsql:host={$host};port={$port};dbname={$database}";

    return new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false
    ]);
}
