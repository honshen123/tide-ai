<?php
declare(strict_types=1);

/**
 * P1-021: 真实 MySQL 副本数据库迁移、向后兼容、幂等重跑与非破坏性回滚自动化验证脚本
 */

$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = getenv('DB_PORT') ?: '3306';
$user = getenv('DB_USERNAME') ?: 'root';
$pass = getenv('DB_PASSWORD') ?: 'root';
$replicaDb = 'tide_ai_p1021_replica_' . substr(bin2hex(random_bytes(3)), 0, 6);

$pdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$runSql = static function (PDO $pdo, string $path): int {
    $raw = file_get_contents($path);
    if ($raw === false) {
        throw new RuntimeException("Cannot read SQL: {$path}");
    }
    $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $raw));
    $buf = '';
    $cnt = 0;
    foreach ($lines as $line) {
        $trim = ltrim($line);
        if ($trim === '' || str_starts_with($trim, '--')) {
            continue;
        }
        $buf .= $line . "\n";
        if (str_ends_with(rtrim($line), ';')) {
            $stmt = trim($buf);
            if ($stmt !== '') {
                $pdo->exec($stmt);
                $cnt++;
            }
            $buf = '';
        }
    }
    if (trim($buf) !== '') {
        $pdo->exec(trim($buf));
        $cnt++;
    }
    return $cnt;
};

try {
    $pdo->exec("DROP DATABASE IF EXISTS `{$replicaDb}`");
    $pdo->exec("CREATE DATABASE `{$replicaDb}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("USE `{$replicaDb}`");

    $base = __DIR__;
    // 1. 模拟 V1.0 历史数据库 + 写入历史积分冻结业务数据
    $runSql($pdo, "{$base}/schema.sql");
    $runSql($pdo, "{$base}/seeds.sql");
    $pdo->exec(
        "INSERT INTO credit_freeze (freeze_no, tenant_id, user_id, task_no, frozen_amount, settled_amount, released_amount, status, created_at) " .
        "VALUES ('FRZ_LEGACY_001', 1, 1, 'TSK_LEGACY_001', 30, 30, 0, 'settled', NOW())"
    );

    // 2. 顺序执行全部增量迁移（V1.1 -> V1.4.3）
    $migrations = [
        "{$base}/migrations/20261215_v11_hardening.sql",
        "{$base}/migrations/20261215_v11_stage9_features.sql",
        "{$base}/migrations/20261216_v111_hardening.sql",
        "{$base}/migrations/20261217_v112_release_readiness.sql",
        "{$base}/migrations/20261218_payment_channels.sql",
        "{$base}/migrations/20261219_v12_commercial.sql",
        "{$base}/migrations/20261220_v131_visual_catalog.sql",
        "{$base}/migrations/20261221_v132_auth_invoice.sql",
        "{$base}/migrations/20261222_v133_safety_alerts.sql",
        "{$base}/migrations/20261223_v134_enterprise_leads.sql",
        "{$base}/migrations/20261224_v135_sora2_video.sql",
        "{$base}/migrations/20261225_v136_storage_mail_settings.sql",
        "{$base}/migrations/20261226_v137_storage_per_driver.sql",
        "{$base}/migrations/20261227_v138_recharge_package.sql",
        "{$base}/migrations/20261228_v139_admin_create_permissions.sql",
        "{$base}/migrations/20261229_v140_notice_read_state.sql",
        "{$base}/migrations/20261230_v141_dedup_and_enrich_templates.sql",
        "{$base}/migrations/20261231_v142_template_upgrade.sql",
        "{$base}/migrations/20270101_v143_pricing_safety_aigc_compliance.sql",
    ];
    foreach ($migrations as $mf) {
        $runSql($pdo, $mf);
    }

    // 验证历史冻结记录完整保留且回填了唯一 billing_batch_id
    $legacy = $pdo->query("SELECT freeze_no, billing_batch_id, frozen_amount FROM credit_freeze WHERE freeze_no='FRZ_LEGACY_001'")->fetch(PDO::FETCH_ASSOC);
    if (!$legacy || !str_starts_with((string)$legacy['billing_batch_id'], 'BAT_LEGACY_')) {
        throw new RuntimeException('Legacy credit_freeze compatibility check failed: ' . json_encode($legacy));
    }

    // 验证 P1-018: MySQL 中不存在冗余的 ai_worker_callback_outbox 表
    $hasOutbox = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='{$replicaDb}' AND TABLE_NAME='ai_worker_callback_outbox'")->fetchColumn();
    if ($hasOutbox !== 0) {
        throw new RuntimeException('Redundant MySQL ai_worker_callback_outbox table still exists!');
    }

    // Verify new additive catalog and batch tables survive repeat migration.
    $pdo->exec("INSERT INTO visual_brand_profile (tenant_id,name,style,platform,market,language,created_by,updated_by) VALUES (1,'Migration Canary','studio','china_market','CN','zh',1,1)");
    // 3. 重复执行全部迁移脚本验证严格幂等性
    foreach ($migrations as $mf) {
        $runSql($pdo, $mf);
    }

    if ((int)$pdo->query("SELECT COUNT(*) FROM visual_brand_profile WHERE name='Migration Canary'")->fetchColumn() !== 1) {
        throw new RuntimeException('Catalog repeat migration damaged existing data');
    }
    // 4. 在副本中执行 V1.1.2 / V1.3.2 / V1.3.8 / V1.3.9 / V1.4.2 / V1.4.3 非破坏性回滚脚本，验证业务数据零丢失
    $runSql($pdo, "{$base}/migrations/20261217_v112_release_readiness_rollback.sql");
    $afterRb = (int)$pdo->query("SELECT COUNT(*) FROM credit_freeze WHERE freeze_no='FRZ_LEGACY_001' AND billing_batch_id LIKE 'BAT_LEGACY_%'")->fetchColumn();
    if ($afterRb !== 1) {
        throw new RuntimeException('Rollback damaged legacy credit_freeze data!');
    }
    $runSql($pdo, "{$base}/migrations/20261221_v132_auth_invoice_rollback.sql");
    if ((int)$pdo->query("SELECT COUNT(*) FROM system_config WHERE config_group='auth' AND config_key='require_register_verification'")->fetchColumn() !== 0) {
        throw new RuntimeException('v132 rollback did not remove require_register_verification');
    }
    $runSql($pdo, "{$base}/migrations/20261227_v138_recharge_package_rollback.sql");
    if ((int)$pdo->query("SELECT COUNT(*) FROM recharge_package WHERE status=1 AND code IN ('pack_500','pack_2000','pack_6000','pack_20000')")->fetchColumn() !== 0) {
        throw new RuntimeException('v138 rollback did not disable default recharge packages');
    }
    $runSql($pdo, "{$base}/migrations/20261228_v139_admin_create_permissions_rollback.sql");
    if ((int)$pdo->query("SELECT COUNT(*) FROM sys_permission WHERE code IN ('admin:tenant:create','admin:user:create')")->fetchColumn() !== 0) {
        throw new RuntimeException('v139 rollback did not remove create permissions');
    }
    $runSql($pdo, "{$base}/migrations/20261231_v142_template_upgrade_rollback.sql");
    if ((int)$pdo->query("SELECT COUNT(*) FROM ai_prompt_template WHERE tenant_id IS NULL AND category='video' AND status=1")->fetchColumn() !== 0) {
        throw new RuntimeException('v142 rollback did not disable preset video templates');
    }
    $runSql($pdo, "{$base}/migrations/20270101_v143_pricing_safety_aigc_compliance_rollback.sql");
    $proAfterRb = (int)$pdo->query("SELECT monthly_credits FROM membership_plan WHERE code='pro'")->fetchColumn();
    if ($proAfterRb !== 8000) {
        throw new RuntimeException("v143 rollback failed, expected pro monthly_credits=8000, got {$proAfterRb}");
    }

    // 5. 再次前向应用全部已回滚迁移恢复目标状态
    $runSql($pdo, "{$base}/migrations/20261217_v112_release_readiness.sql");
    $runSql($pdo, "{$base}/migrations/20261221_v132_auth_invoice.sql");
    $runSql($pdo, "{$base}/migrations/20261227_v138_recharge_package.sql");
    $runSql($pdo, "{$base}/migrations/20261228_v139_admin_create_permissions.sql");
    $runSql($pdo, "{$base}/migrations/20261231_v142_template_upgrade.sql");
    $runSql($pdo, "{$base}/migrations/20270101_v143_pricing_safety_aigc_compliance.sql");
    $pdo->exec("UPDATE recharge_package SET status=1 WHERE code IN ('pack_500','pack_2000','pack_6000','pack_20000')");
    $pdo->exec("UPDATE ai_prompt_template SET status=1 WHERE tenant_id IS NULL AND category='video'");
    $proAfterReapply = (int)$pdo->query("SELECT monthly_credits FROM membership_plan WHERE code='pro'")->fetchColumn();
    if ($proAfterReapply !== 6000) {
        throw new RuntimeException("v143 re-apply failed, expected pro monthly_credits=6000, got {$proAfterReapply}");
    }
    if ((int)$pdo->query("SELECT COUNT(*) FROM sys_permission WHERE code IN ('admin:tenant:create','admin:user:create')")->fetchColumn() !== 2) {
        throw new RuntimeException('v139 re-apply failed to restore permissions');
    }

    echo "[P1-021] Replica verification PASSED (legacy backfill={$legacy['billing_batch_id']}, redundant_mysql_outbox=0, idempotent_rerun=OK, v112_v132_v138_v139_v142_v143_rollback=OK)\n";
} finally {
    $pdo->exec("DROP DATABASE IF EXISTS `{$replicaDb}`");
}
