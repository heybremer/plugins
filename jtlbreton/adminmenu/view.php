<?php

declare(strict_types=1);

use JTL\Helpers\Form;
use Plugin\jtlbreton\src\Access;
use Plugin\jtlbreton\src\Collectors;
use Plugin\jtlbreton\src\EventStore;
use Plugin\jtlbreton\src\ExpectedJobs;
use Plugin\jtlbreton\src\FindingStore;
use Plugin\jtlbreton\src\T;

if (!function_exists('jb_h')) {
    function jb_h(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    function jb_sev(string $sev): string
    {
        $cls = ['kritisch' => 'danger', 'hoch' => 'warning', 'mittel' => 'info', 'niedrig' => 'secondary'][$sev] ?? 'light';

        return '<span class="badge badge-' . $cls . ' jb-sev">' . jb_h(ucfirst($sev)) . '</span>';
    }

    function jb_source_label(string $s): string
    {
        return Collectors::SOURCES[$s] ?? ExpectedJobs::SOURCES[$s] ?? ($s === 'unbekannt' ? 'Unbekannt' : $s);
    }

    function jb_source_state(string $s): string
    {
        $map = [
            'ok'             => ['success', 'OK'],
            'keine_daten'    => ['warning', 'Keine Daten'],
            'kaputt'         => ['danger', 'Gestört'],
            'deaktiviert'    => ['danger', 'Deaktiviert'],
            'nicht_sichtbar' => ['secondary', 'Für JTL nicht sichtbar'],
        ];
        [$c, $l] = $map[$s] ?? ['light', $s];

        return '<span class="badge badge-' . $c . '">' . jb_h($l) . '</span>';
    }

    function jb_integrity_state(string $s): string
    {
        $map = [
            'ok'                   => ['success', 'Unverändert'],
            'abweichung'           => ['danger', 'Abweichungen'],
            'keine_referenz'       => ['warning', 'Keine bestätigte Referenz'],
            'veraltet'             => ['warning', 'Referenz veraltet (Update)'],
            'referenz_manipuliert' => ['danger', 'Prüfsummendatei verändert'],
        ];
        [$c, $l] = $map[$s] ?? ['light', $s];

        return '<span class="badge badge-' . $c . '">' . jb_h($l) . '</span>';
    }

    /**
     * @param array<string, mixed> $it
     */
    function jb_check_state(array $it): string
    {
        if (!$it['applicable']) {
            return '<span class="badge badge-light">Nicht anwendbar</span>';
        }
        if ($it['stale']) {
            return '<span class="badge badge-warning">Veraltet – nicht gewertet</span>';
        }
        if (!$it['measured']) {
            return '<span class="badge badge-secondary">Nicht gemessen</span>';
        }

        return $it['passed'] ? '<span class="badge badge-success">Bestanden</span>' : '<span class="badge badge-danger">Nicht bestanden</span>';
    }

    function jb_days(string $d): string
    {
        $n = ['1' => 'Mo', '2' => 'Di', '3' => 'Mi', '4' => 'Do', '5' => 'Fr', '6' => 'Sa', '7' => 'So'];

        return implode(', ', array_map(static fn(string $c): string => $n[$c] ?? $c, str_split($d)));
    }

    function jb_link(string $url, string $label): string
    {
        return preg_match('#^https://[^\s"<>]+$#', $url)
            ? '<a href="' . jb_h($url) . '" target="_blank" rel="noopener noreferrer">' . jb_h($label) . '</a>'
            : jb_h($label);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    function jb_event_table(array $rows, callable $url): string
    {
        $h = '<table class="table table-sm table-hover"><thead><tr><th>Schwere</th><th>Verdachtsfall</th><th>Regel</th>'
            . '<th class="text-right">Datensätze</th><th>Quelle</th><th>Zuletzt</th><th>Status</th></tr></thead><tbody>';
        foreach ($rows as $e) {
            $h .= '<tr><td>' . jb_sev((string)$e['severity']) . '</td><td><a href="' . jb_h($url(['jb' => 'fall', 'id' => (int)$e['id']])) . '">#'
                . (int)$e['id'] . ' ' . jb_h((string)$e['title']) . '</a>' . ((int)$e['occurrences'] > 1 ? ' <span class="small text-muted">('
                . (int)$e['occurrences'] . '×)</span>' : '') . '</td><td>' . jb_h((string)$e['rule_id']) . '</td><td class="text-right">'
                . (int)$e['record_count'] . '</td><td>' . jb_h(jb_source_label((string)$e['source']))
                . ((int)$e['source_known'] === 1 ? '' : ' <span class="badge badge-danger">unbekannt</span>') . '</td><td class="text-nowrap">'
                . jb_h(T::de((string)$e['last_seen'])) . '</td><td>' . jb_h(EventStore::STATUSES[(string)$e['status']] ?? (string)$e['status'])
                . ($e['owner'] ? '<div class="small">' . jb_h((string)$e['owner']) . '</div>' : '') . '</td></tr>';
        }

        return $h . '</tbody></table>';
    }

    /**
     * @param array<string, mixed> $f
     */
    function jb_finding_card(array $f, Access $access): string
    {
        $adv   = json_decode((string)$f['advisory'], true) ?: [];
        $owner = (string)$f['owner'] !== '' ? (string)$f['owner'] . ' (übernommen)' : (string)($adv['owner'] ?? 'nicht zugewiesen');
        $tok   = Form::getTokenInput();
        $id    = (int)$f['id'];
        $h     = '<div class="card mb-2 jb-finding jb-f-' . jb_h((string)$f['severity']) . '"><div class="card-body py-2">'
            . '<div class="jb-action">' . jb_h((string)$f['action']) . '</div>'
            . '<div class="small mb-1">' . jb_sev((string)$f['severity']) . ' <b>Komponente:</b> ' . jb_h((string)$f['component'])
            . ' · <b>Zuständig:</b> ' . jb_h($owner) . ' · <b>Status:</b> ' . jb_h(FindingStore::STATUSES[(string)$f['status']] ?? '')
            . ' · erstmals ' . jb_h(T::de((string)$f['first_seen'])) . ', zuletzt ' . jb_h(T::de((string)$f['last_seen'])) . '</div>'
            . '<div class="small"><b>Nachweis:</b> ' . jb_h((string)$f['evidence']) . '</div>'
            . '<div class="small"><b>Warum wichtig:</b> ' . jb_h((string)$f['why']) . '</div>'
            . '<div class="small"><b>Prüfung:</b> ' . jb_h((string)$f['verify']) . '</div>';
        if (!empty($adv['source'])) {
            $h .= '<div class="small jb-adv"><b>Meldung:</b> ' . jb_link((string)($adv['url'] ?? ''), (string)($adv['id'] ?? $adv['source']))
                . ' · Quelle: ' . jb_h((string)$adv['source']) . ' · Datum: ' . jb_h((string)(($adv['date'] ?? '') ?: 'Unbekannt'))
                . ' · installiert: ' . jb_h((string)($adv['current'] ?? 'Unbekannt')) . ' · behoben in: ' . jb_h((string)($adv['fixed'] ?? 'Unbekannt'))
                . (!empty($adv['range']) ? ' · betroffen: ' . jb_h((string)$adv['range']) : '') . '</div>';
        }
        $h .= '<div class="d-flex flex-wrap mt-2">'
            . '<form method="post" class="mr-2">' . $tok . '<input type="hidden" name="jbAction" value="recheck"><input type="hidden" name="id" value="' . $id . '">'
            . '<button class="btn btn-sm btn-outline-primary">Erneut prüfen</button></form>';
        if ($access->canEdit()) {
            $h .= '<form method="post" class="mr-2">' . $tok . '<input type="hidden" name="jbAction" value="finding_claim"><input type="hidden" name="id" value="' . $id . '">'
                . '<button class="btn btn-sm btn-outline-secondary">Übernehmen</button></form>'
                . '<form method="post" class="form-inline">' . $tok . '<input type="hidden" name="jbAction" value="finding_fp"><input type="hidden" name="id" value="' . $id . '">'
                . '<input name="reason" class="form-control form-control-sm mr-1" placeholder="Begründung Fehlalarm" minlength="5" required>'
                . '<button class="btn btn-sm btn-outline-secondary">Fehlalarm</button></form>';
        }

        return $h . '</div></div></div>';
    }

    function jb_style(): string
    {
        return '<style>
.jb .jb-k{font-size:.8rem;text-transform:uppercase;letter-spacing:.04em;color:#6c757d}
.jb .jb-v{font-size:2rem;font-weight:700;line-height:1.2}
.jb .jb-v.jb-small{font-size:1.25rem}
.jb .jb-v.jb-na{font-size:1.1rem;color:#b8860b}
.jb .jb-alert{border-left:4px solid #dc3545}
.jb .jb-score-ok{color:#198754}.jb .jb-score-mid{color:#b8860b}.jb .jb-score-bad{color:#dc3545}
.jb .jb-action{font-weight:600;font-size:1rem}
.jb .jb-finding{border-left:4px solid #adb5bd}
.jb .jb-f-kritisch{border-left-color:#dc3545}.jb .jb-f-hoch{border-left-color:#fd7e14}.jb .jb-f-mittel{border-left-color:#0dcaf0}
.jb .jb-adv{background:#f8f9fa;padding:.25rem .5rem;margin-top:.25rem}
.jb .jb-timeline{list-style:none;padding-left:0;border-left:2px solid #dee2e6}
.jb .jb-timeline li{padding:.25rem 0 .25rem .75rem}
.jb .jb-ts{font-weight:600;margin-right:.5rem}
.jb .jb-files{max-height:240px;overflow:auto;font-family:monospace;font-size:.75rem}
</style>';
    }
}
