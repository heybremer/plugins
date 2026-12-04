<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

final class Retention
{
    public function __construct(private Store $store, private Settings $settings)
    {
    }

    /**
     * @return array<string, int> deleted rows per area
     */
    public function run(int $now): array
    {
        $db  = $this->store->db();
        $out = [];
        $obs = T::fmt($now - $this->settings->int('retention_obs_days') * 86400);
        $ev  = T::fmt($now - $this->settings->int('retention_event_days') * 86400);
        $au  = T::fmt($now - $this->settings->int('retention_audit_days') * 86400);

        $out['beobachtungen'] = $db->exec('DELETE FROM ' . Schema::OBSERVATION . ' WHERE ts < :t', ['t' => $obs]);
        $old = array_map(static fn(array $r): int => (int)$r['id'], $db->all(
            'SELECT id FROM ' . Schema::EVENT . " WHERE status NOT IN ('verdacht', 'in_pruefung') AND last_seen < :t",
            ['t' => $ev]
        ));
        foreach (array_chunk($old, 200) as $chunk) {
            $in = implode(',', $chunk);
            $db->exec('DELETE FROM ' . Schema::TIMELINE . ' WHERE event_id IN (' . $in . ')');
            $db->exec('DELETE FROM ' . Schema::EVENT . ' WHERE id IN (' . $in . ')');
        }
        $out['verdachtsfaelle'] = count($old);
        $out['audit']           = $db->exec('DELETE FROM ' . Schema::AUDIT . ' WHERE ts < :t', ['t' => $au]);
        $out['cache']           = $db->exec('DELETE FROM ' . Schema::CACHE . ' WHERE fetched_at < :t', ['t' => T::fmt($now - 30 * 86400)]);
        $out['findings']        = $db->exec('DELETE FROM ' . Schema::FINDING . " WHERE status IN ('behoben', 'fehlalarm') AND last_seen < :t", ['t' => $ev]);
        if (array_sum($out) > 0) {
            $this->store->audit($now, 'system', 'retention', 'Aufbewahrung', json_encode($out) ?: '');
        }

        return $out;
    }
}
