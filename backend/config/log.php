<?php
return [
    'default'      => 'file',
    'record_trace' => false,
    'channels'     => [
        'file' => [
            'type'           => 'File',
            'path'           => runtime_path() . 'log',
            'single'         => false,
            'apart_level'    => ['error'],
            'max_files'      => 14,
            'json'           => false,
            'realtime_write' => false,
        ],
    ],
];
