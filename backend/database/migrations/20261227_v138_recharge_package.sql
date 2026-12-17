-- TIDE V1.3.8: 积分快捷充值包改为数据库表管理，支持后台新增与全项编辑

CREATE TABLE IF NOT EXISTS `recharge_package` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(32) NOT NULL,
  `name` VARCHAR(64) NOT NULL,
  `description` VARCHAR(255) DEFAULT NULL,
  `amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `credits` INT UNSIGNED NOT NULL DEFAULT 0,
  `bonus` INT UNSIGNED NOT NULL DEFAULT 0,
  `sort_order` INT NOT NULL DEFAULT 0,
  `status` TINYINT NOT NULL DEFAULT 1 COMMENT '1=上架 0=下架',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_recharge_pkg_code` (`code`),
  KEY `idx_recharge_pkg_status_sort` (`status`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='积分快捷充值包定义表';

INSERT IGNORE INTO `recharge_package` (`code`, `name`, `description`, `amount`, `credits`, `bonus`, `sort_order`, `status`) VALUES
('pack_500',   '轻量体验包', '适合单品测款与日常补图', 49.00,   500,   50,   1, 1),
('pack_2000',  '店铺常用包', '适合中小店铺每周上新出图', 169.00,  2000,  300,  2, 1),
('pack_6000',  '爆款成长包', '适合多品批量套图与详情制作', 459.00,  6000,  1200, 3, 1),
('pack_20000', '品牌大卖包', '适合多店铺团队高频视觉生产', 1399.00, 20000, 5000, 4, 1);
