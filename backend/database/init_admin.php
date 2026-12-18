<?php
declare(strict_types=1);

/**
 * P0-005: 首次生产部署安全初始化超级管理员 CLI 脚本
 * 用法: php backend/database/init_admin.php --username=admin --email=ops@company.com
 * 特性: 自动生成 20 位高强度随机初始密码并强制首次登录修改密码 (must_change_password=1)
 */

require dirname(__DIR__) . '/vendor/autoload.php';
\app\common\EnvLoader::load();

$opts = getopt('', ['username::', 'email::', 'password::']);
$username = trim((string)($opts['username'] ?? getenv('INIT_ADMIN_USERNAME') ?: 'tide_admin'));
$email = strtolower(trim((string)($opts['email'] ?? getenv('INIT_ADMIN_EMAIL') ?: 'admin@example.com')));
$password = (string)($opts['password'] ?? getenv('INIT_ADMIN_PASSWORD') ?: '');

if ($password === '') {
    $password = 'Tide!' . bin2hex(random_bytes(8)) . '@9';
}
if (strlen($password) < 12) {
    fwrite(STDERR, "[InitAdmin] ERROR: Initial admin password must be at least 12 characters.\n");
    exit(1);
}

$host = \app\common\EnvLoader::get('DB_HOST', '127.0.0.1');
$port = \app\common\EnvLoader::get('DB_PORT', '3306');
$dbName = \app\common\EnvLoader::get('DB_DATABASE', 'tide_ai');
$user = \app\common\EnvLoader::get('DB_USERNAME', 'root');
$pass = \app\common\EnvLoader::get('DB_PASSWORD', 'root');

$pdo = new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$hash = password_hash($password, PASSWORD_BCRYPT);
$stmt = $pdo->prepare('SELECT id FROM sys_user WHERE username = ? OR email = ? LIMIT 1');
$stmt->execute([$username, $email]);
$existing = $stmt->fetch(PDO::FETCH_ASSOC);

if ($existing && \app\common\SecurityConfig::isProduction()) {
    throw new RuntimeException('Production admin identity already exists; use documented account recovery, not init script');
}
if ($existing) {
    $upd = $pdo->prepare('UPDATE sys_user SET password_hash = ?, must_change_password = 1, is_super_admin = 1, status = 1, updated_at = NOW() WHERE id = ?');
    $upd->execute([$hash, $existing['id']]);
    echo "[InitAdmin] Updated super admin '{$username}' (id={$existing['id']}) with must_change_password=1.\n";
} else {
    $ins = $pdo->prepare(
        'INSERT INTO sys_user (tenant_id, username, email, password_hash, nickname, is_super_admin, must_change_password, status, created_at, updated_at)
         VALUES (1, ?, ?, ?, ?, 1, 1, 1, NOW(), NOW())'
    );
    $ins->execute([$username, $email, $hash, 'Platform Super Admin']);
    $uid = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT IGNORE INTO sys_tenant_user (tenant_id,user_id,is_owner,member_role,status) VALUES (1,?,1,\'owner\',1)')->execute([$uid]);
    $pdo->prepare('INSERT IGNORE INTO sys_user_role (user_id, role_id, created_at) VALUES (?, 1, NOW())')->execute([$uid]);
    echo "[InitAdmin] Created super admin '{$username}' (id={$uid}) with must_change_password=1.\n";
}

echo "[InitAdmin] Temporary Initial Password (please change immediately upon first login): {$password}\n";
