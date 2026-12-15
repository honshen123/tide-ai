<?php
declare(strict_types=1);

namespace app\common;

use Predis\Client;
use Throwable;

class RedisClient
{
    private static ?Client $client = null;

    public static function instance(): Client
    {
        if (self::$client === null) {
            $params = [
                'scheme'   => 'tcp',
                'host'     => EnvLoader::get('REDIS_HOST', '127.0.0.1'),
                'port'     => (int)EnvLoader::get('REDIS_PORT', '6379'),
                'database' => (int)EnvLoader::get('REDIS_DB', '0'),
                'timeout'  => 2.0,
            ];
            $password = EnvLoader::get('REDIS_PASSWORD', '');
            if ($password !== null && $password !== '') {
                $params['password'] = $password;
            }
            self::$client = new Client($params);
        }
        return self::$client;
    }

    public static function prefix(): string
    {
        return EnvLoader::get('REDIS_QUEUE_PREFIX', 'tide:queue:') ?? 'tide:queue:';
    }

    public static function ping(): bool
    {
        try {
            return (string)self::instance()->ping() === 'PONG';
        } catch (Throwable) {
            return false;
        }
    }
}
