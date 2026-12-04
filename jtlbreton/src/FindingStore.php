<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

final class FindingStore
{
    public const STATUSES = [
        'offen'       => 'Offen',
        'uebernommen' => 'Übernommen',
        'fehlalarm'   => 'Fehlalarm',
        'behoben'     => 'Behoben',
    ];

    public function __construct(private Store $store)
    {
    }

    /**
     * @param array<string, mixed> $f
     * @return array<string, mixed>
     */
    public static function make(
        string $key,
        string $check,
        string $severity,
        string $component,
        string $action,
        string $evidence,
        string $why,
        string $verify,
        ?array $advisory = null
    ): array {
        return compact('key', 'check', 'severity', 'component', 'action', 'evidence', 'why', 'verify', 'advisory');
    }

    /**
     * Stores a check result and syncs its findings (dedupe, first/last seen, auto-resolve).
     *
     * @param array{id: string, applicable: bool, measured: bool, passed: ?bool, note: string, findings: array<int, array<string, mixed>>} $r
     */
    public function saveCheck(array $r, int $now): void
    {
        $db  = $this->store->db();
        $def = Score::CHECKS[$r['id']];
        $db->exec('DELETE FROM ' . Schema::CHECK . ' WHERE check_id = :c', ['c' => $r['id']]);
        $db->insert(Schema::CHECK, [
            'check_id'    => $r['id'],
            'label'       => $def[0],
            'weight'      => $def[1],
            'applicable'  => $r['applicable'] ? 1 : 0,
            'measured'    => $r['measured'] ? 1 : 0,
            'passed'      => $r['passed'] === null ? null : ($r['passed'] ? 1 : 0),
            'measured_at' => T::fmt($now),
            'note'        => mb_substr($r['note'], 0, 2000),
        ]);
        $seen = [];
        foreach ($r['findings'] as $f) {
            $seen[] = $f['key'];
            $this->upsert($f, $now);
        }
        if (!$r['measured']) {
            return;
        }
        foreach ($db->all(
            'SELECT id, dedupe_key FROM ' . Schema::FINDING . " WHERE check_id = :c AND status IN ('offen', 'uebernommen')",
            ['c' => $r['id']]
        ) as $row) {
            if (!in_array((string)$row['dedupe_key'], $seen, true)) {
                $db->update(Schema::FINDING, ['status' => 'behoben', 'resolved_at' => T::fmt($now)], ['id' => (int)$row['id']]);
                $this->store->audit($now, 'system', 'finding_resolved', 'Maßnahme #' . $row['id'], 'Bei erneuter Prüfung nicht mehr festgestellt');
            }
        }
    }

    /**
     * @param array<string, mixed> $f
     */
    private function upsert(array $f, int $now): void
    {
        $db  = $this->store->db();
        $row = $db->one('SELECT * FROM ' . Schema::FINDING . ' WHERE dedupe_key = :k', ['k' => $f['key']]);
        $upd = [
            'severity'  => $f['severity'],
            'component' => mb_substr($f['component'], 0, 255),
            'action'    => mb_substr($f['action'], 0, 255),
            'evidence'  => mb_substr($f['evidence'], 0, 4000),
            'why'       => $f['why'],
            'verify'    => $f['verify'],
            'advisory'  => $f['advisory'] === null ? null : json_encode($f['advisory'], JSON_UNESCAPED_UNICODE),
            'last_seen' => T::fmt($now),
        ];
        if ($row === null) {
            $db->insert(Schema::FINDING, $upd + [
                'dedupe_key' => mb_substr($f['key'], 0, 190),
                'check_id'   => $f['check'],
                'status'     => 'offen',
                'first_seen' => T::fmt($now),
            ]);

            return;
        }
        if ((string)$row['status'] === 'behoben') {
            $upd['status']      = 'offen';
            $upd['resolved_at'] = null;
            $this->store->audit($now, 'system', 'finding_reopened', 'Maßnahme #' . $row['id'], 'Erneut festgestellt');
        }
        $db->update(Schema::FINDING, $upd, ['id' => (int)$row['id']]);
    }

    public function claim(int $id, string $actor, int $now): ?string
    {
        $row = $this->store->db()->one('SELECT status FROM ' . Schema::FINDING . ' WHERE id = :id', ['id' => $id]);
        if ($row === null) {
            return 'Maßnahme nicht gefunden.';
        }
        $this->store->db()->update(Schema::FINDING, ['owner' => $actor, 'status' => 'uebernommen'], ['id' => $id]);
        $this->store->audit($now, $actor, 'finding_claim', 'Maßnahme #' . $id, $row['status'] . ' → uebernommen');

        return null;
    }

    public function falsePositive(int $id, string $reason, string $actor, int $now): ?string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            return 'Bitte eine Begründung (mind. 5 Zeichen) angeben.';
        }
        $row = $this->store->db()->one('SELECT status FROM ' . Schema::FINDING . ' WHERE id = :id', ['id' => $id]);
        if ($row === null) {
            return 'Maßnahme nicht gefunden.';
        }
        $this->store->db()->update(
            Schema::FINDING,
            ['status' => 'fehlalarm', 'reason' => mb_substr($reason, 0, 2000), 'owner' => $actor],
            ['id' => $id]
        );
        $this->store->audit($now, $actor, 'finding_false_positive', 'Maßnahme #' . $id, $row['status'] . ' → fehlalarm | ' . $reason);

        return null;
    }

    public function reopen(int $id, string $actor, int $now): void
    {
        $this->store->db()->update(Schema::FINDING, ['status' => 'offen', 'reason' => null], ['id' => $id]);
        $this->store->audit($now, $actor, 'finding_reopen', 'Maßnahme #' . $id);
    }
}
