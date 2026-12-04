<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

/**
 * Minimal HTTP client with host allowlist, short timeouts, no redirect following.
 * Overridable in tests via $handler.
 */
class Http
{
    /** @var (callable(string, string, string): ?array{status: int, headers: array<string, string[]>, body: string})|null */
    public $handler = null;

    /**
     * @param string[] $allowedHosts
     */
    public function __construct(private array $allowedHosts, private int $timeout = 6)
    {
    }

    public function allowHost(string $host): void
    {
        $this->allowedHosts[] = strtolower($host);
    }

    /**
     * @return array{status: int, headers: array<string, string[]>, body: string}|null
     */
    public function request(string $method, string $url, string $body = ''): ?array
    {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if ($host === '' || !in_array($host, $this->allowedHosts, true)) {
            return null;
        }
        if ($this->handler !== null) {
            return ($this->handler)($method, $url, $body);
        }
        if (!function_exists('curl_init')) {
            return null;
        }
        $headers = [];
        $ch      = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_NOBODY         => $method === 'HEAD',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => min(4, $this->timeout),
            CURLOPT_USERAGENT      => 'JTLBreton-Sicherheitsmonitor/1.0 (passiv)',
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_MAXFILESIZE    => 5_000_000,
            CURLOPT_HTTPHEADER     => $body !== '' ? ['Content-Type: application/json'] : [],
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                $p = strpos($line, ':');
                if ($p !== false) {
                    $headers[strtolower(trim(substr($line, 0, $p)))][] = trim(substr($line, $p + 1));
                }

                return strlen($line);
            },
        ]);
        if ($body !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $res    = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($res === false || $status === 0) {
            return null;
        }

        return ['status' => $status, 'headers' => $headers, 'body' => is_string($res) ? $res : ''];
    }
}
