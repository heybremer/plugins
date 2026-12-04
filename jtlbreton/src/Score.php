<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

/**
 * Deterministic weighted score. Only current, applicable and measured checks count.
 * Coverage = measured weight / applicable weight. Missing data is never positive.
 */
final class Score
{
    /** id => [label, weight, component] */
    public const CHECKS = [
        'php_eol'         => ['PHP-Version erhält noch Sicherheitsupdates', 15, 'PHP'],
        'php_patch'       => ['PHP-Patchstand aktuell', 5, 'PHP'],
        'jtl_advisory'    => ['JTL-Shop ohne bekannte Sicherheitslücke', 15, 'JTL-Shop'],
        'plugin_advisory' => ['Plugins ohne bekannte Sicherheitslücke', 10, 'Plugins'],
        'composer_vulns'  => ['PHP-Bibliotheken (Composer) ohne bekannte Lücke', 15, 'Bibliotheken'],
        'debug'           => ['Kein Debug- oder Entwicklungsmodus aktiv', 10, 'Konfiguration'],
        'install_dir'     => ['Installationsverzeichnis entfernt', 5, 'Konfiguration'],
        'writable'        => ['Keine zu weit gefassten Schreibrechte', 5, 'Dateisystem'],
        'webroot_files'   => ['Keine öffentlich abrufbaren Backup-/Log-/Entwicklerdateien', 10, 'Webroot'],
        'cookie_flags'    => ['Sitzungs-Cookie mit Secure, HttpOnly und SameSite', 5, 'Sitzung'],
        'sec_headers'     => ['Sicherheits-Header gesetzt', 5, 'HTTP'],
        'https'           => ['HTTPS wird erzwungen', 5, 'HTTP'],
        'admin_2fa'       => ['Alle aktiven Admin-Konten nutzen 2FA', 10, 'Admin-Konten'],
        'auth_logging'    => ['Admin-Login-Protokollierung aktiv', 10, 'Protokollierung'],
        'integrity_core'  => ['Core-Dateien entsprechen den JTL-Prüfsummen', 15, 'Integrität'],
        'integrity_ext'   => ['Plugin-/Template-Dateien entsprechen bestätigter Referenz', 10, 'Integrität'],
    ];

    /**
     * @param array<int, array<string, mixed>> $rows check_result rows
     * @return array{
     *   score: ?int, coverage: int, sufficient: bool, measured_weight: int, applicable_weight: int,
     *   items: array<int, array<string, mixed>>
     * }
     */
    public static function compute(array $rows, int $now, int $maxAgeHours, int $threshold): array
    {
        $byId = [];
        foreach ($rows as $r) {
            $byId[(string)$r['check_id']] = $r;
        }
        $applicable = 0;
        $measured   = 0;
        $passed     = 0;
        $items      = [];
        foreach (self::CHECKS as $id => [$label, $weight]) {
            $r       = $byId[$id] ?? null;
            $isAppl  = $r === null || (int)$r['applicable'] === 1;
            $age     = $r !== null ? T::ts((string)$r['measured_at']) : null;
            $current = $age !== null && $age >= $now - $maxAgeHours * 3600;
            $isMeas  = $r !== null && $isAppl && (int)$r['measured'] === 1 && $current && $r['passed'] !== null;
            $ok      = $isMeas && (int)$r['passed'] === 1;
            if ($isAppl) {
                $applicable += $weight;
            }
            if ($isMeas) {
                $measured += $weight;
                if ($ok) {
                    $passed += $weight;
                }
            }
            $items[] = [
                'id'         => $id,
                'label'      => $label,
                'weight'     => $weight,
                'applicable' => $isAppl,
                'measured'   => $isMeas,
                'stale'      => $r !== null && (int)$r['measured'] === 1 && !$current,
                'passed'     => $isMeas ? $ok : null,
                'note'       => (string)($r['note'] ?? ($r === null ? 'Noch nicht geprüft' : '')),
                'impact'     => 0.0,
            ];
        }
        foreach ($items as &$it) {
            if ($it['measured'] && $it['passed'] === false && $measured > 0) {
                $it['impact'] = round($it['weight'] * 100 / $measured, 1);
            }
        }
        unset($it);
        $coverage   = $applicable > 0 ? (int)floor($measured * 100 / $applicable) : 0;
        $sufficient = $measured > 0 && $coverage >= $threshold;

        return [
            'score'             => $sufficient ? (int)round($passed * 100 / $measured) : null,
            'coverage'          => $coverage,
            'sufficient'        => $sufficient,
            'measured_weight'   => $measured,
            'applicable_weight' => $applicable,
            'items'             => $items,
        ];
    }
}
