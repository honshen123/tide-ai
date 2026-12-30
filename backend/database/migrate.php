<?php
declare(strict_types=1);

/**
 * TIDE 潮汐 AI - 数据库自动迁移与初始化脚本
 * 用法: php database/migrate.php [--fresh]
 */

$envFile = dirname(__DIR__, 2) . '/.env';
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
$production = strtolower((string)(getenv('APP_ENV') ?: ($env['APP_ENV'] ?? 'development'))) === 'production';
if (!preg_match('/^[A-Za-z0-9_]+$/', $dbName)) {
    throw new RuntimeException('Invalid database name');
}
if ($fresh && $production) {
    throw new RuntimeException('--fresh is forbidden in production');
}

echo "[Migrate] Connecting to MySQL {$host}:{$port} (db={$dbName})...\n";
$pdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

if ($fresh) {
    echo "[Migrate] --fresh specified: dropping database `{$dbName}`...\n";
    $pdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
}

if (!$production || $fresh) {
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
}
$pdo->exec("USE `{$dbName}`");

$runSqlFile = static function (PDO $pdo, string $path, bool $productionSeed = false): void {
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
                // On a fresh production install only the platform tenant and non-demo catalog are seeded.
                if ($productionSeed && preg_match('/^INSERT(?: IGNORE)? INTO `(sys_user|sys_tenant_user|sys_user_role|credit_account|system_notice)`/i', $stmt)) {
                    $buffer = '';
                    continue;
                }
                if ($productionSeed && preg_match('/^INSERT INTO `sys_tenant`/i', $stmt)) {
                    $stmt = preg_replace('/,\n\(2,.*?\)\nON DUPLICATE KEY/s', "\nON DUPLICATE KEY", $stmt);
                }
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

if ($pdo->query("SELECT GET_LOCK('tide_schema_migrate', 30)")->fetchColumn() != 1) {
    throw new RuntimeException('Could not acquire migration lock');
}
$pdo->exec("CREATE TABLE IF NOT EXISTS tide_schema_migration (filename VARCHAR(160) PRIMARY KEY, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)");
$applied = static function (string $name) use ($pdo): bool {
    $stmt = $pdo->prepare("SELECT 1 FROM tide_schema_migration WHERE filename = ?");
    $stmt->execute([$name]);
    return (bool)$stmt->fetchColumn();
};
$record = static function (string $name) use ($pdo): void {
    $pdo->prepare("INSERT INTO tide_schema_migration (filename) VALUES (?)")->execute([$name]);
};
if (!$applied('schema.sql')) {
    $runSqlFile($pdo, __DIR__ . '/schema.sql');
    $record('schema.sql');
}
// Never replay seeds over real tenants/configuration. Legacy databases already have plans.
if (!$applied('seeds.sql')) {
    if ((int)$pdo->query("SELECT COUNT(*) FROM membership_plan")->fetchColumn() === 0) {
        $pdo->beginTransaction();
        try {
            $runSqlFile($pdo, __DIR__ . '/seeds.sql', $production);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
    $record('seeds.sql');
}

$migrationFiles = glob(__DIR__ . '/migrations/*.sql') ?: [];
sort($migrationFiles);
foreach ($migrationFiles as $mf) {
    if (str_ends_with($mf, '_rollback.sql')) {
        continue;
    }
    $name = basename($mf);
    if (!$applied($name)) {
        $runSqlFile($pdo, $mf);
        $record($name);
    }
}

if ($production) {
    // Disable the two shipped demo accounts on legacy deployments; never reset a real password.
    $legacy = $pdo->query("SELECT id,username,password_hash FROM sys_user WHERE (username='admin' AND email='admin@tide-ai.com') OR (username='merchant' AND email='merchant@tide-ai.com')")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($legacy as $userRow) {
        $default = $userRow['username'] === 'admin' ? 'Admin@123456' : 'Merchant@123456';
        if (password_verify($default, $userRow['password_hash'])) {
            $pdo->prepare('UPDATE sys_user SET status=0 WHERE id=?')->execute([$userRow['id']]);
        }
    }
    $pdo->exec("UPDATE payment_channel SET is_enabled=0,is_default=0 WHERE is_sandbox=1 OR driver NOT IN ('stripe_checkout')");
    $pdo->exec("UPDATE system_config SET config_value='false' WHERE config_key='sandbox_enabled'");
}
$pdo->query("SELECT RELEASE_LOCK('tide_schema_migrate')");
$tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
echo "[Migrate] Done! Total tables in `{$dbName}`: " . count($tables) . "\n";
