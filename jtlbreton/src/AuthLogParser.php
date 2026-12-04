<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

/**
 * Parses messages of JTL's BackendAuthLogger.
 * Formats: includes/src/Mapper/AdminLoginStatusMessageMapper.php
 */
final class AuthLogParser
{
    private const PATTERNS = [
        '/^user (.+)@([^@\s]+) successfully logged in$/'                   => ['ok', ''],
        '/^invalid password for user (.+)@([^@\s]+)$/'                      => ['failed', 'invalid_password'],
        '/^user (.+)@([^@\s]+) not found$/'                                 => ['failed', 'user_not_found'],
        '/^user (.+)@([^@\s]+) disabled$/'                                  => ['failed', 'disabled'],
        '/^user (.+)@([^@\s]+) is not authorized$/'                         => ['failed', 'not_authorized'],
        '/^login for user (.+)@([^@\s]+) expired$/'                         => ['failed', 'expired'],
        '/^two factor authentication token for user (.+)@([^@\s]+) expired$/' => ['failed', '2fa_expired'],
        '/^unknown error for user (.+)@([^@\s]+)$/'                         => ['failed', 'unknown'],
    ];

    /**
     * @return array{result: string, reason: string, user: string, ip: string}|null
     */
    public static function parse(string $message): ?array
    {
        $message = trim($message);
        foreach (self::PATTERNS as $re => [$result, $reason]) {
            if (preg_match($re, $message, $m)) {
                return ['result' => $result, 'reason' => $reason, 'user' => $m[1], 'ip' => $m[2]];
            }
        }

        return null;
    }

    /**
     * Monolog LineFormatter line from jtllogs/auth.log: "[datetime] auth.INFO: message [] []".
     *
     * @return array{ts: int, result: string, reason: string, user: string, ip: string}|null
     */
    public static function parseFileLine(string $line): ?array
    {
        if (!preg_match('/^\[([^\]]+)\]\s+auth\.\w+:\s+(.*?)(\s+(\[\]|\{.*\}|\[.*\])){0,2}\s*$/', trim($line), $m)) {
            return null;
        }
        $ts = strtotime($m[1]);
        $p  = self::parse($m[2]);
        if ($ts === false || $p === null) {
            return null;
        }

        return ['ts' => $ts] + $p;
    }
}
