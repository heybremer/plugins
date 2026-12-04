<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

final class EventStore
{
    public const OPEN     = ['verdacht', 'in_pruefung'];
    public const STATUSES = [
        'verdacht'    => 'Verdachtsfall',
        'in_pruefung' => 'In Prüfung',
        'bestaetigt'  => 'Bestätigt',
        'fehlalarm'   => 'Fehlalarm',
        'geschlossen' => 'Geschlossen',
    ];
    public const SEVERITY = ['kritisch' => 4, 'hoch' => 3, 'mittel' => 2, 'niedrig' => 1];

    public function __construct(private Store $store)
    {
    }

    /**
     * Creates a new suspicion or updates the open one with the same dedupe key.
     *
     * @param array{
     *   rule: string, key: string, severity: string, title: string, source: string, source_known: bool,
     *   count: int, count_mode?: string, investigation: string, label: string, obs_id: int, ts: int,
     *   details?: array<string, mixed>
     * } $e
     * @return array{id: int, created: bool}
     */
    public function raise(array $e): array
    {
        $db   = $this->store->db();
        $open = $db->one(
            'SELECT * FROM ' . Schema::EVENT . " WHERE dedupe_key = :k AND status IN ('verdacht', 'in_pruefung')
                ORDER BY id DESC LIMIT 1",
            ['k' => $e['key']]
        );
        $ts = T::fmt($e['ts']);
        if ($open !== null) {
            $id = (int)$open['id'];
            if ((int)$open['last_obs_id'] >= $e['obs_id']) {
                return ['id' => $id, 'created' => false];
            }
            $count = ($e['count_mode'] ?? 'max') === 'sum'
                ? (int)$open['record_count'] + $e['count']
                : max((int)$open['record_count'], $e['count']);
            $sev   = self::SEVERITY[$e['severity']] > self::SEVERITY[(string)$open['severity']]
                ? $e['severity']
                : (string)$open['severity'];
            $db->update(Schema::EVENT, [
                'occurrences'  => (int)$open['occurrences'] + 1,
                'last_seen'    => max($ts, (string)$open['last_seen']),
                'record_count' => $count,
                'severity'     => $sev,
                'last_obs_id'  => $e['obs_id'],
            ], ['id' => $id]);
            $this->timeline($id, $e['ts'], 'Erneut ausgelöst: ' . $e['label'], $e['details'] ?? []);

            return ['id' => $id, 'created' => false];
        }
        $id = $db->insert(Schema::EVENT, [
            'dedupe_key'    => mb_substr($e['key'], 0, 190),
            'rule_id'       => $e['rule'],
            'severity'      => $e['severity'],
            'title'         => mb_substr($e['title'], 0, 255),
            'source'        => $e['source'],
            'source_known'  => $e['source_known'] ? 1 : 0,
            'record_count'  => $e['count'],
            'status'        => 'verdacht',
            'first_seen'    => $ts,
            'last_seen'     => $ts,
            'occurrences'   => 1,
            'last_obs_id'   => $e['obs_id'],
            'investigation' => $e['investigation'],
            'details'       => json_encode($e['details'] ?? [], JSON_UNESCAPED_UNICODE),
            'notified'      => 0,
        ]);
        $this->timeline($id, $e['ts'], $e['label'], $e['details'] ?? []);

        return ['id' => $id, 'created' => true];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function timeline(int $eventId, int $ts, string $label, array $data = []): void
    {
        $this->store->db()->insert(Schema::TIMELINE, [
            'event_id' => $eventId,
            'ts'       => T::fmt($ts),
            'label'    => mb_substr($label, 0, 255),
            'data'     => $data === [] ? null : json_encode($data, JSON_UNESCAPED_UNICODE),
        ]);
    }

    /**
     * Status change with permission rules; returns error text or null.
     */
    public function setStatus(int $id, string $status, string $reason, string $actor, bool $mayConfirm, int $now): ?string
    {
        if (!isset(self::STATUSES[$status])) {
            return 'Unbekannter Status.';
        }
        $ev = $this->store->db()->one('SELECT * FROM ' . Schema::EVENT . ' WHERE id = :id', ['id' => $id]);
        if ($ev === null) {
            return 'Verdachtsfall nicht gefunden.';
        }
        $reason = trim($reason);
        if ($status === 'bestaetigt' && !$mayConfirm) {
            return 'Nur berechtigte Administratoren dürfen einen Verdachtsfall bestätigen.';
        }
        if (in_array($status, ['bestaetigt', 'fehlalarm', 'geschlossen'], true) && mb_strlen($reason) < 5) {
            return 'Bitte eine Begründung (mind. 5 Zeichen) angeben.';
        }
        $this->store->db()->update(Schema::EVENT, [
            'status'        => $status,
            'status_reason' => mb_substr($reason, 0, 2000),
            'status_by'     => $actor,
            'status_at'     => T::fmt($now),
        ], ['id' => $id]);
        $this->timeline($id, $now, 'Status: ' . self::STATUSES[(string)$ev['status']] . ' → ' . self::STATUSES[$status]
            . ' (' . $actor . ')', $reason !== '' ? ['Begründung' => $reason] : []);
        $this->store->audit($now, $actor, 'event_status', 'Verdachtsfall #' . $id, $ev['status'] . ' → ' . $status
            . ($reason !== '' ? ' | ' . $reason : ''));

        return null;
    }

    public function claim(int $id, string $actor, int $now): void
    {
        $this->store->db()->update(Schema::EVENT, ['owner' => $actor], ['id' => $id]);
        $this->timeline($id, $now, 'Übernommen von ' . $actor);
        $this->store->audit($now, $actor, 'event_claim', 'Verdachtsfall #' . $id);
    }
}
