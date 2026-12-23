-- TIDE V1.3.9: 后台管理员新增商家与新增用户细粒度权限码
-- 幂等执行，重复运行安全

INSERT IGNORE INTO `sys_permission` (`code`, `name`, `module`, `http_method`, `route_pattern`) VALUES
('admin:tenant:create', '商家租户创建', 'admin', 'POST', '/api/v1/admin/tenants'),
('admin:user:create', '平台用户创建', 'admin', 'POST', '/api/v1/admin/users');

-- 为 super_admin (role_id=1) 补齐新增权限
INSERT IGNORE INTO `sys_role_permission` (`role_id`, `permission_id`)
SELECT 1, id FROM `sys_permission`
WHERE `code` IN ('admin:tenant:create', 'admin:user:create');
