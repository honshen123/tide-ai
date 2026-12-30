-- TIDE V1.3.7: 对象存储按渠道拆分独立配置键（MinIO/S3、阿里云 OSS、腾讯云 COS 互不覆盖）

INSERT IGNORE INTO `system_config` (`config_group`, `config_key`, `config_value`, `value_type`, `description`) VALUES
('storage', 's3_endpoint', '', 'string', 'S3 / MinIO 接入端点'),
('storage', 's3_public_endpoint', '', 'string', 'S3 / MinIO 公网或 CDN 域名'),
('storage', 's3_region', 'us-east-1', 'string', 'S3 地域 Region'),
('storage', 's3_bucket', 'tide-assets', 'string', 'S3 存储桶 Bucket'),
('storage', 's3_access_key', '', 'string', 'S3 AccessKey ID'),
('storage', 's3_secret_key', '', 'secret', 'S3 AccessKey Secret'),

('storage', 'aliyun_oss_endpoint', 'https://oss-cn-hangzhou.aliyuncs.com', 'string', '阿里云 OSS Endpoint'),
('storage', 'aliyun_oss_public_endpoint', '', 'string', '阿里云 OSS 自定义/CDN 加速域名'),
('storage', 'aliyun_oss_region', 'cn-hangzhou', 'string', '阿里云地域 Region'),
('storage', 'aliyun_oss_bucket', '', 'string', '阿里云 OSS Bucket 名称'),
('storage', 'aliyun_oss_access_key', '', 'string', '阿里云 AccessKey ID'),
('storage', 'aliyun_oss_secret_key', '', 'secret', '阿里云 AccessKey Secret'),

('storage', 'tencent_cos_endpoint', '', 'string', '腾讯云 COS 自定义接入端点（可选）'),
('storage', 'tencent_cos_public_endpoint', '', 'string', '腾讯云 COS CDN 加速域名'),
('storage', 'tencent_cos_region', 'ap-guangzhou', 'string', '腾讯云地域 Region'),
('storage', 'tencent_cos_bucket', '', 'string', '腾讯云 COS 存储桶（含 APPID）'),
('storage', 'tencent_cos_access_key', '', 'string', '腾讯云 SecretId'),
('storage', 'tencent_cos_secret_key', '', 'secret', '腾讯云 SecretKey');

-- 清理旧版共用配置键，避免界面出现重复项
DELETE FROM `system_config`
WHERE `config_group` = 'storage'
  AND `config_key` IN (
    'storage_endpoint',
    'storage_public_endpoint',
    'storage_region',
    'storage_bucket',
    'storage_access_key',
    'storage_secret_key'
  );
