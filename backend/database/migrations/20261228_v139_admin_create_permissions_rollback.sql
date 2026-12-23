-- TIDE V1.3.9 非破坏性回滚脚本：移除后台新增商家/用户细粒度权限映射与权限码
DELETE rp FROM `sys_role_permission` rp
JOIN `sys_permission` p ON p.id = rp.permission_id
WHERE p.`code` IN ('admin:tenant:create', 'admin:user:create');

DELETE FROM `sys_permission`
WHERE `code` IN ('admin:tenant:create', 'admin:user:create');
