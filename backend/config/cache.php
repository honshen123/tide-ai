<?php
return [
    'default' => 'file',
    'stores'  => [
        'file' => [
            'type'       => 'File',
            'path'       => runtime_path() . 'cache',
            'prefix'     => 'tide_',
            'expire'     => 0,
            'serialize'  => [],
        ],
    ],
];
