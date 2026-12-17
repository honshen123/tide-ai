<?php
declare(strict_types=1);

namespace app\common;

class Crypto
{
    private static function deriveKey(): string
    {
        $raw = EnvLoader::get('APP_KEY', 'tide-ai-default-app-key-change-me');
        if (str_starts_with($raw, 'base64:')) {
            $decoded = base64_decode(substr($raw, 7), true);
            if ($decoded !== false) {
                $raw = $decoded;
            }
        }
        return hash('sha256', $raw, true);
    }

    public static function encrypt(string $plaintext): string
    {
        if ($plaintext === '') {
            return '';
        }
        $key = self::deriveKey();
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($ciphertext === false) {
            throw new BizException('密钥加密失败', 50001, 500);
        }
        return base64_encode($iv . $tag . $ciphertext);
    }

    public static function decrypt(?string $encoded): string
    {
        if ($encoded === null || $encoded === '') {
            return '';
        }
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) < 28) {
            return '';
        }
        $key = self::deriveKey();
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);
        $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        return $plain === false ? '' : $plain;
    }

    public static function maskSecret(?string $secret): string
    {
        if ($secret === null || $secret === '') {
            return '未配置';
        }
        $len = strlen($secret);
        if ($len <= 8) {
            return str_repeat('*', $len);
        }
        return substr($secret, 0, 4) . '****' . substr($secret, -4);
    }

    public static function encryptTagged(string $plaintext): string
    {
        if ($plaintext === '') {
            return '';
        }
        if (str_starts_with($plaintext, 'enc:v1:')) {
            return $plaintext;
        }
        return 'enc:v1:' . self::encrypt($plaintext);
    }

    public static function decryptAuto(?string $stored): string
    {
        if ($stored === null || $stored === '') {
            return '';
        }
        if (str_starts_with($stored, 'enc:v1:')) {
            return self::decrypt(substr($stored, 7));
        }
        return $stored;
    }

    public static function signHmac(string $payload, string $secret): string
    {
        return hash_hmac('sha256', $payload, $secret);
    }

    public static function verifyHmac(string $payload, string $signature, string $secret): bool
    {
        if ($signature === '') {
            return false;
        }
        $expected = self::signHmac($payload, $secret);
        return hash_equals($expected, $signature);
    }
}
