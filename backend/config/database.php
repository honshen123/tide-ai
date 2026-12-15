<?php
return [
    'default'         => 'mysql',
    'time_query_rule' => [],
    'auto_timestamp'  => false,
    'datetime_format' => 'Y-m-d H:i:s',
    'connections'     => [
        'mysql' => [
            'type'            => 'mysql',
            'hostname'        => \app\common\EnvLoader::get('DB_HOST', '127.0.0.1'),
            'database'        => \app\common\EnvLoader::get('DB_DATABASE', 'tide_ai'),
            'username'        => \app\common\EnvLoader::get('DB_USERNAME', 'root'),
            'password'        => \app\common\EnvLoader::get('DB_PASSWORD', 'root'),
            'hostport'        => \app\common\EnvLoader::get('DB_PORT', '3306'),
            'params'          => [
                \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ],
            'charset'         => \app\common\EnvLoader::get('DB_CHARSET', 'utf8mb4'),
            'prefix'          => '',
            'deploy'          => 0,
            'rw_separate'     => false,
            'master_num'      => 1,
            'slave_no'        => '',
            'fields_strict'   => false,
            'break_reconnect' => true,
            'trigger_sql'     => false,
            'fields_cache'    => false,
        ],
    ],
];
