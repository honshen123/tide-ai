<?php
return [
    'app_host'         => \app\common\EnvLoader::get('APP_URL', 'http://127.0.0.1:8000'),
    'app_namespace'    => '',
    'with_route'       => true,
    'default_app'      => 'index',
    'default_timezone' => 'Asia/Shanghai',
    'app_map'          => [],
    'domain_bind'      => [],
    'deny_app_list'    => [],
    'exception_tmpl'   => app()->getThinkPath() . 'tpl/think_exception.tpl',
    'error_message'    => '服务器内部错误，请稍后重试',
    'show_error_msg'   => \app\common\EnvLoader::get('APP_DEBUG', 'true') === 'true',
];
