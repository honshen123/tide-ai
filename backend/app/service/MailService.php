<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use app\common\EnvLoader;
use app\common\SecurityConfig;
use GuzzleHttp\Client;
use think\facade\Db;
use Throwable;

/**
 * 生产级邮件投递服务
 * - 支持标准认证 SMTP（SSL 465 / STARTTLS 587 / AUTH LOGIN / AUTH PLAIN）
 * - 支持云邮件 HTTP API（Resend API）
 * - 优先读取后台 system_config 邮件配置，回退 .env 环境变量
 * - 生产环境未配置或投递失败时明确报错，杜绝 @mail() 静默失败
 */
class MailService
{
    /**
     * 发送纯文本/HTML 邮件
     *
     * @return array{delivered:bool,channel:string,message_id?:string}
     */
    public function send(string $to, string $subject, string $textBody, ?string $htmlBody = null): array
    {
        $to = trim($to);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to)) {
            throw new BizException('收件人邮箱格式非法', 42211, 422);
        }
        $cleanSubject = trim(preg_replace('/[\r\n]+/', ' ', $subject) ?? $subject);

        $cfg = $this->resolveConfig();
        $driver = strtolower($cfg['driver']);

        if ($driver === 'resend' || ($driver === 'auto' && $cfg['resend_api_key'] !== '')) {
            return $this->sendViaResend($cfg, $to, $cleanSubject, $textBody, $htmlBody);
        }

        if ($driver === 'smtp' || ($driver === 'auto' && $cfg['smtp_host'] !== '')) {
            return $this->sendViaSmtp($cfg, $to, $cleanSubject, $textBody, $htmlBody);
        }

        if (SecurityConfig::isProduction()) {
            throw new BizException(
                '生产环境尚未配置邮件发送通道（请配置 SMTP_HOST 或 RESEND_API_KEY）',
                50310,
                503
            );
        }

        return [
            'delivered' => false,
            'channel'   => 'dev_console',
        ];
    }

    /**
     * 解析当前生效的邮件通道配置（system_config 优先于 .env）
     */
    public function resolveConfig(): array
    {
        $dbMap = [];
        try {
            $rows = Db::name('system_config')
                ->whereIn('config_key', [
                    'mail_driver',
                    'smtp_host',
                    'smtp_port',
                    'smtp_encryption',
                    'smtp_username',
                    'smtp_password',
                    'smtp_from_address',
                    'smtp_from_name',
                    'resend_api_key',
                ])
                ->select()
                ->toArray();
            foreach ($rows as $row) {
                $val = trim((string)($row['config_value'] ?? ''));
                if ($val !== '') {
                    $dbMap[(string)$row['config_key']] = $val;
                }
            }
        } catch (Throwable) {
            // 单元测试或数据库未就绪时直接回退环境变量
        }

        $pick = static function (string $dbKey, string $envKey, string $default = '') use ($dbMap): string {
            if (isset($dbMap[$dbKey]) && $dbMap[$dbKey] !== '') {
                return $dbMap[$dbKey];
            }
            return trim((string)EnvLoader::get($envKey, $default));
        };

        $fromAddr = $pick('smtp_from_address', 'SMTP_FROM_ADDRESS', '');
        $username = $pick('smtp_username', 'SMTP_USERNAME', '');
        if ($fromAddr === '' && filter_var($username, FILTER_VALIDATE_EMAIL)) {
            $fromAddr = $username;
        }
        if ($fromAddr === '') {
            $fromAddr = 'noreply@tide-ai.local';
        }

        return [
            'driver'         => $pick('mail_driver', 'MAIL_DRIVER', 'auto'),
            'smtp_host'      => $pick('smtp_host', 'SMTP_HOST', ''),
            'smtp_port'      => (int)$pick('smtp_port', 'SMTP_PORT', '465'),
            'smtp_encryption'=> strtolower($pick('smtp_encryption', 'SMTP_ENCRYPTION', 'ssl')),
            'smtp_username'  => $username,
            'smtp_password'  => \app\common\Crypto::decryptAuto($pick('smtp_password', 'SMTP_PASSWORD', '')),
            'from_address'   => $fromAddr,
            'from_name'      => $pick('smtp_from_name', 'SMTP_FROM_NAME', 'TIDE 潮汐 AI'),
            'resend_api_key' => \app\common\Crypto::decryptAuto($pick('resend_api_key', 'RESEND_API_KEY', '')),
            'resend_url'     => trim((string)EnvLoader::get('RESEND_API_URL', 'https://api.resend.com/emails')),
        ];
    }

    /**
     * 通过 Resend HTTPS API 投递邮件
     */
    private function sendViaResend(array $cfg, string $to, string $subject, string $textBody, ?string $htmlBody): array
    {
        if ($cfg['resend_api_key'] === '') {
            throw new BizException('Resend 邮件 API Key 未配置', 50311, 503);
        }

        $fromHeader = sprintf('%s <%s>', $cfg['from_name'], $cfg['from_address']);
        $payload = [
            'from'    => $fromHeader,
            'to'      => [$to],
            'subject' => $subject,
            'text'    => $textBody,
        ];
        if ($htmlBody !== null && $htmlBody !== '') {
            $payload['html'] = $htmlBody;
        }

        try {
            $client = new Client(['timeout' => 12, 'connect_timeout' => 5]);
            $res = $client->post($cfg['resend_url'], [
                'headers' => [
                    'Authorization' => 'Bearer ' . $cfg['resend_api_key'],
                    'Content-Type'  => 'application/json',
                ],
                'json' => $payload,
            ]);
            $data = json_decode((string)$res->getBody(), true);
            return [
                'delivered'  => true,
                'channel'    => 'resend',
                'message_id' => is_array($data) ? (string)($data['id'] ?? '') : '',
            ];
        } catch (Throwable $e) {
            throw new BizException('邮件发送失败（Resend API 异常）：' . $e->getMessage(), 50210, 502);
        }
    }

    /**
     * 通过原生认证 SMTP Socket 投递邮件（支持 SSL 465 / STARTTLS 587 / Plain）
     */
    private function sendViaSmtp(array $cfg, string $to, string $subject, string $textBody, ?string $htmlBody): array
    {
        $host = $cfg['smtp_host'];
        $port = $cfg['smtp_port'] > 0 ? $cfg['smtp_port'] : 465;
        $encryption = $cfg['smtp_encryption'];

        if ($host === '') {
            throw new BizException('SMTP 主机地址未配置', 50312, 503);
        }

        $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $context = stream_context_create([
            'ssl' => [
                'verify_peer'       => SecurityConfig::isProduction(),
                'verify_peer_name'  => SecurityConfig::isProduction(),
                'allow_self_signed' => !SecurityConfig::isProduction(),
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client($remote, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $context);
        if (!$fp) {
            throw new BizException("SMTP 服务器连接失败 ({$host}:{$port})：{$errstr}", 50211, 502);
        }

        stream_set_timeout($fp, 12);
        try {
            $this->expectSmtp($fp, [220]);
            $ehloHost = gethostname() ?: 'tide-ai.local';
            $this->smtpCmd($fp, "EHLO {$ehloHost}", [250]);

            if ($encryption === 'tls' || $encryption === 'starttls') {
                $this->smtpCmd($fp, 'STARTTLS', [220]);
                $cryptoOk = @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                if (!$cryptoOk) {
                    throw new BizException('SMTP STARTTLS 加密握手失败', 50212, 502);
                }
                $this->smtpCmd($fp, "EHLO {$ehloHost}", [250]);
            }

            if ($cfg['smtp_username'] !== '') {
                $this->smtpCmd($fp, 'AUTH LOGIN', [334]);
                $this->smtpCmd($fp, base64_encode($cfg['smtp_username']), [334]);
                $this->smtpCmd($fp, base64_encode($cfg['smtp_password']), [235]);
            }

            $fromAddr = $cfg['from_address'];
            $this->smtpCmd($fp, "MAIL FROM:<{$fromAddr}>", [250]);
            $this->smtpCmd($fp, "RCPT TO:<{$to}>", [250, 251]);
            $this->smtpCmd($fp, 'DATA', [354]);

            $rawMime = $this->buildMimeMessage($fromAddr, $cfg['from_name'], $to, $subject, $textBody, $htmlBody);
            // RFC 5321 dot-stuffing
            $stuffed = preg_replace('/^\./m', '..', $rawMime) ?? $rawMime;
            fwrite($fp, $stuffed . "\r\n.\r\n");
            $this->expectSmtp($fp, [250]);

            @fwrite($fp, "QUIT\r\n");
            return [
                'delivered' => true,
                'channel'   => 'smtp',
            ];
        } finally {
            @fclose($fp);
        }
    }

    /**
     * 构造符合 RFC 5322 的 UTF-8 邮件原文（支持纯文本或 multipart/alternative）
     */
    public function buildMimeMessage(
        string $fromAddr,
        string $fromName,
        string $to,
        string $subject,
        string $textBody,
        ?string $htmlBody = null
    ): string {
        $encodedName = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $msgId = sprintf('<%s.%s@tide-ai>', bin2hex(random_bytes(8)), time());

        $headers = [
            "Date: " . gmdate('D, d M Y H:i:s +0000'),
            "Message-ID: {$msgId}",
            "From: {$encodedName} <{$fromAddr}>",
            "To: <{$to}>",
            "Subject: {$encodedSubject}",
            'MIME-Version: 1.0',
        ];

        if ($htmlBody !== null && $htmlBody !== '') {
            $boundary = 'tide_alt_' . bin2hex(random_bytes(8));
            $headers[] = "Content-Type: multipart/alternative; boundary=\"{$boundary}\"";
            $body = "--{$boundary}\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($textBody))
                . "\r\n--{$boundary}\r\n"
                . "Content-Type: text/html; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($htmlBody))
                . "\r\n--{$boundary}--";
        } else {
            $headers[] = 'Content-Type: text/plain; charset=UTF-8';
            $headers[] = 'Content-Transfer-Encoding: base64';
            $body = chunk_split(base64_encode($textBody));
        }

        return implode("\r\n", $headers) . "\r\n\r\n" . $body;
    }

    private function smtpCmd($fp, string $command, array $expectedCodes): string
    {
        fwrite($fp, $command . "\r\n");
        return $this->expectSmtp($fp, $expectedCodes);
    }

    private function expectSmtp($fp, array $expectedCodes): string
    {
        $response = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $response .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        $code = (int)substr($response, 0, 3);
        if (!in_array($code, $expectedCodes, true)) {
            throw new BizException("SMTP 响应异常 (HTTP/SMTP {$code})：" . trim($response), 50213, 502);
        }
        return $response;
    }
}
