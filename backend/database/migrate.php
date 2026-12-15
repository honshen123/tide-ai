<?php
declare(strict_types=1);

/**
 * TIDE 潮汐 AI - 数据库自动迁移与初始化脚本
 * 用法: php database/migrate.php [--fresh]
 */

$envFile = dirname(__DIR__, 2) . '/.env';
if (!file_exists($envFile)) {
    $envFile = dirname(__DIR__, 2) . '/.env.example';
}
$env = [];
if (file_exists($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $env[trim($k)] = trim($v);
    }
}

$host = getenv('DB_HOST') ?: ($env['DB_HOST'] ?? '127.0.0.1');
$port = getenv('DB_PORT') ?: ($env['DB_PORT'] ?? '3306');
$dbName = getenv('DB_DATABASE') ?: ($env['DB_DATABASE'] ?? 'tide_ai');
$user = getenv('DB_USERNAME') ?: ($env['DB_USERNAME'] ?? 'root');
$pass = getenv('DB_PASSWORD') ?: ($env['DB_PASSWORD'] ?? 'root');
$fresh = in_array('--fresh', $argv ?? [], true);

echo "[Migrate] Connecting to MySQL {$host}:{$port} (db={$dbName})...\n";
$pdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

if ($fresh) {
    echo "[Migrate] --fresh specified: dropping database `{$dbName}`...\n";
    $pdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
}

$pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `{$dbName}`");

$runSqlFile = static function (PDO $pdo, string $path): void {
    $sql = file_get_contents($path);
    if ($sql === false) {
        throw new RuntimeException("Cannot read SQL file: {$path}");
    }
    $sql = str_replace(["\r\n", "\r"], "\n", $sql);
    $lines = explode("\n", $sql);
    $buffer = '';
    $count = 0;
    foreach ($lines as $line) {
        $trimmed = ltrim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '--')) {
            continue;
        }
        $buffer .= $line . "\n";
        if (str_ends_with(rtrim($line), ';')) {
            $stmt = trim($buffer);
            if ($stmt !== '') {
                $pdo->exec($stmt);
                $count++;
            }
            $buffer = '';
        }
    }
    if (trim($buffer) !== '') {
        $pdo->exec(trim($buffer));
        $count++;
    }
    echo "[Migrate] Executed {$count} statements from " . basename($path) . "\n";
};

$runSqlFile($pdo, __DIR__ . '/schema.sql');
$runSqlFile($pdo, __DIR__ . '/seeds.sql');

$migrationFiles = glob(__DIR__ . '/migrations/*.sql') ?: [];
sort($migrationFiles);
foreach ($migrationFiles as $mf) {
    if (str_ends_with($mf, '_rollback.sql')) {
        continue;
    }
    $runSqlFile($pdo, $mf);
}

$tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
echo "[Migrate] Done! Total tables in `{$dbName}`: " . count($tables) . "\n";
