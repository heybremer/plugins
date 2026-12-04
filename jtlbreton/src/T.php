<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

/**
 * Time helpers. All stored datetimes are server-local 'Y-m-d H:i:s'.
 */
final class T
{
    public static function fmt(int $ts): string
    {
        return date('Y-m-d H:i:s', $ts);
    }

    public static function ts(?string $dt): ?int
    {
        if ($dt === null || $dt === '' || str_starts_with($dt, '0000')) {
            return null;
        }
        $t = strtotime($dt);

        return $t === false ? null : $t;
    }

    public static function de(?string $dt): string
    {
        $t = self::ts($dt);

        return $t === null ? '–' : date('d.m.Y H:i', $t);
    }

    /**
     * True if HH:MM of $ts lies in [from, to]; supports windows over midnight.
     */
    public static function inWindow(int $ts, string $from, string $to): bool
    {
        $m = (int)date('G', $ts) * 60 + (int)date('i', $ts);
        $f = self::minutes($from);
        $t = self::minutes($to);
        if ($f === null || $t === null) {
            return false;
        }

        return $f <= $t ? ($m >= $f && $m <= $t) : ($m >= $f || $m <= $t);
    }

    public static function minutes(string $hhmm): ?int
    {
        if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($hhmm), $m)) {
            return null;
        }

        return (int)$m[1] * 60 + (int)$m[2];
    }
}
