<?php
declare(strict_types=1);

namespace app\common;

class IdGenerator
{
    public static function generate(string $prefix): string
    {
        return strtoupper($prefix) . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(8));
    }
}
