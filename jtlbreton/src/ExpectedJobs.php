<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

/**
 * Approved data transfers (Wawi, ERP, export jobs) with scope, time window and volume limit.
 */
final class ExpectedJobs
{
    public const SOURCES = [
        'wawi_dbes'    => 'JTL-Wawi (dbeS-Abgleich)',
        'erp'          => 'ERP / Fremdsystem über dbeS',
        'exportformat' => 'Exportformat (Backend)',
        'cron_export'  => 'Exportformat (Cron)',
    ];
    public const SCOPES = ['orders' => 'Bestellungen', 'customers' => 'Kunden', 'produkte' => 'Produkte', '*' => 'Alle'];

    public function __construct(private Db $db)
    {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function active(): array
    {
        return $this->db->all('SELECT * FROM ' . Schema::JOB . ' WHERE active = 1 ORDER BY id');
    }

    /**
     * Pure decision for one observed transfer.
     *
     * @param array<int, array<string, mixed>> $jobs
     * @param callable(array<string, mixed>): int $windowVolume  total volume of this source/scope inside the job window
     * @return array{status: string, job: array<string, mixed>|null, window_volume: int}
     *   status: erwartet | volumen_ueberschritten | zeit_ausserhalb | kein_job
     */
    public static function evaluate(array $jobs, string $source, string $scope, int $ts, callable $windowVolume): array
    {
        $candidates = array_values(array_filter(
            $jobs,
            static fn(array $j): bool => (string)$j['source'] === $source
                && ((string)$j['scope'] === $scope || (string)$j['scope'] === '*')
        ));
        if ($candidates === []) {
            return ['status' => 'kein_job', 'job' => null, 'window_volume' => 0];
        }
        $over = null;
        foreach ($candidates as $job) {
            $day = (string)date('N', $ts);
            if (!str_contains((string)$job['weekdays'], $day)
                || !T::inWindow($ts, (string)$job['time_from'], (string)$job['time_to'])) {
                continue;
            }
            $vol = $windowVolume($job);
            if ($vol <= (int)$job['max_volume']) {
                return ['status' => 'erwartet', 'job' => $job, 'window_volume' => $vol];
            }
            $over ??= ['status' => 'volumen_ueberschritten', 'job' => $job, 'window_volume' => $vol];
        }

        return $over ?? ['status' => 'zeit_ausserhalb', 'job' => $candidates[0], 'window_volume' => 0];
    }

    /**
     * @param array<string, string> $in
     */
    public function save(array $in, string $actor, int $now): ?string
    {
        $name = trim($in['name'] ?? '');
        $src  = $in['source'] ?? '';
        $scp  = $in['scope'] ?? '';
        $days = implode('', array_filter(str_split(preg_replace('/\D/', '', $in['weekdays'] ?? '') ?? ''), static fn($d) => $d >= '1' && $d <= '7'));
        if ($name === '' || mb_strlen($name) > 128) {
            return 'Name fehlt.';
        }
        if (!isset(self::SOURCES[$src]) || !isset(self::SCOPES[$scp])) {
            return 'Quelle oder Umfang ungültig.';
        }
        if ($days === '' || T::minutes($in['time_from'] ?? '') === null || T::minutes($in['time_to'] ?? '') === null) {
            return 'Wochentage und Zeitfenster (HH:MM) angeben.';
        }
        $max = (int)($in['max_volume'] ?? 0);
        $win = (int)($in['window_minutes'] ?? 0);
        if ($max < 1 || $win < 5 || $win > 10080) {
            return 'Höchstmenge ≥ 1 und Zeitfenster 5–10080 Minuten angeben.';
        }
        $this->db->insert(Schema::JOB, [
            'name'           => $name,
            'source'         => $src,
            'scope'          => $scp,
            'weekdays'       => implode('', array_unique(str_split($days))),
            'time_from'      => trim((string)$in['time_from']),
            'time_to'        => trim((string)$in['time_to']),
            'max_volume'     => $max,
            'window_minutes' => $win,
            'active'         => 1,
            'created_by'     => $actor,
            'created_at'     => T::fmt($now),
        ]);

        return null;
    }
}
