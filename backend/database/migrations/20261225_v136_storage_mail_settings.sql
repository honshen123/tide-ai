-- TIDE V1.3.6: 后台系统设置新增对象存储（本地 / MinIO-S3 / 阿里云 OSS / 腾讯云 COS）与邮件投递通道配置
-- 所有配置支持后台即时生效，未填写时自动回退 .env 环境变量

INSERT IGNORE INTO `system_config` (`config_group`, `config_key`, `config_value`, `value_type`, `description`) VALUES
('storage', 'storage_driver', 'local', 'select', '对象存储渠道'),
('storage', 'storage_presigned_download', 'false', 'boolean', '开启短时签名直链与 CDN 分流'),
('storage', 'storage_endpoint', '', 'string', '对象存储 API 接入端点'),
('storage', 'storage_public_endpoint', '', 'string', '公网访问或 CDN 加速域名'),
('storage', 'storage_region', 'cn-hangzhou', 'string', '存储地域 Region'),
('storage', 'storage_bucket', 'tide-assets', 'string', '存储桶名称 Bucket'),
('storage', 'storage_access_key', '', 'string', 'AccessKey ID / SecretId'),
('storage', 'storage_secret_key', '', 'secret', 'AccessKey Secret / SecretKey'),
('mail', 'mail_driver', 'auto', 'select', '邮件发信方式'),
('mail', 'smtp_host', '', 'string', 'SMTP 服务器地址'),
('mail', 'smtp_port', '465', 'number', 'SMTP 端口'),
('mail', 'smtp_encryption', 'ssl', 'select', 'SMTP 加密方式'),
('mail', 'smtp_username', '', 'string', 'SMTP 发信账号'),
('mail', 'smtp_password', '', 'secret', 'SMTP 密码或授权码'),
('mail', 'smtp_from_address', '', 'string', '发件人邮箱地址'),
('mail', 'smtp_from_name', 'TIDE 潮汐 AI', 'string', '发件人显示名称'),
('mail', 'resend_api_key', '', 'secret', 'Resend 邮件 API Key');
