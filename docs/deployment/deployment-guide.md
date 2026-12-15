# 安装部署与备份恢复指南

## 1. 生产环境部署前检查清单

1. 复制 `.env.example` 为 `.env`，并替换以下高敏密钥：
   - `APP_KEY`（32 字节以上随机密钥，用于 AES-256-GCM 加密模型 API Key）
   - `JWT_SECRET`（64 位以上随机字符串）
   - `INTERNAL_WEBHOOK_SECRET`（Worker 与后端 HMAC 回调签名密钥）
   - `PAYMENT_SANDBOX_SECRET`（生产环境请关闭 `sandbox_enabled` 并接入真实支付宝/微信/Stripe 商户验签密钥）
   - `DB_PASSWORD`、`S3_ACCESS_KEY`、`S3_SECRET_KEY`
2. 设置 `APP_ENV=production`、`APP_DEBUG=false`。
3. 启用 HTTPS（在 `deploy/nginx/default.conf` 中配置 SSL 证书并强制 301 跳转）。

## 2. Docker Compose 部署步骤

```bash
docker compose up -d --build
docker compose ps
# 查看 Worker 日志确认心跳与队列就绪
docker compose logs -f ai-worker
```

## 3. 数据库定时备份与恢复方案

```bash
# 每日全量逻辑备份（建议加入 Linux crontab 每日 03:00 执行）
mysqldump -h 127.0.0.1 -u root -p"$DB_PASSWORD" --single-transaction --routines --triggers tide_ai | gzip > /backups/tide_ai_$(date +%Y%m%d).sql.gz

# 灾难恢复
gunzip < /backups/tide_ai_20261215.sql.gz | mysql -h 127.0.0.1 -u root -p"$DB_PASSWORD" tide_ai
```

对象存储（MinIO/S3 或共享上传卷）建议配合 `mc mirror` 每日增量同步至异地对象存储桶。
