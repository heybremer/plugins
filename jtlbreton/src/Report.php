<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

/**
 * Builds the German security report as PDF from the stored scan state (read-only).
 */
final class Report
{
    private const SEV_ORDER = "CASE severity WHEN 'kritisch' THEN 4 WHEN 'hoch' THEN 3 WHEN 'mittel' THEN 2 ELSE 1 END";

    private const SOURCE_STATES = ['ok' => 'OK', 'keine_daten' => 'Keine Daten', 'kaputt' => 'Gestört', 'deaktiviert' => 'Deaktiviert',
        'nicht_sichtbar' => 'Für JTL nicht sichtbar'];

    private const INTEGRITY_STATES = ['ok' => 'Unverändert', 'abweichung' => 'Abweichungen', 'keine_referenz' => 'Keine bestätigte Referenz',
        'veraltet' => 'Referenz veraltet (Update)', 'referenz_manipuliert' => 'Prüfsummendatei verändert'];

    public static function filename(int $now): string
    {
        return 'jtlbreton-sicherheitsbericht-' . date('Y-m-d-Hi', $now) . '.pdf';
    }

    public static function build(Scanner $s, int $now, string $actor): string
    {
        $db    = $s->db;
        $set   = $s->settings;
        $score = Score::compute($db->all('SELECT * FROM ' . Schema::CHECK), $now, $set->int('check_max_age_h'), $set->int('coverage_threshold'));
        $warn  = $s->warnings($now);
        $evs   = $db->all('SELECT * FROM ' . Schema::EVENT . " WHERE status IN ('verdacht', 'in_pruefung') ORDER BY " . self::SEV_ORDER . ' DESC, last_seen DESC');
        $fs    = $db->all('SELECT * FROM ' . Schema::FINDING . " WHERE status IN ('offen', 'uebernommen') ORDER BY " . self::SEV_ORDER . ' DESC, first_seen ASC');
        $crit  = count(array_filter($evs, static fn(array $e): bool => $e['severity'] === 'kritisch'));
        $last  = $s->store->snapshot('last_success');
        $shop  = $s->env->shopUrl;

        $pdf = new Pdf('JTLBreton Sicherheitsbericht · ' . $shop . ' · erstellt ' . date('d.m.Y H:i', $now));
        $pdf->text('JTLBreton Sicherheitsbericht', 20, true, [0.1, 0.15, 0.25]);
        $pdf->space(4);
        $pdf->text('Shop: ' . $shop . '   ·   JTL-Shop ' . $s->env->shopVersion . '   ·   PHP ' . $s->env->phpVersion, 9, false, Pdf::GREY);
        $pdf->text('Erstellt am ' . date('d.m.Y H:i', $now) . ' von ' . ($actor !== '' ? $actor : 'unbekannt')
            . '   ·   Letzte erfolgreiche Prüfung: ' . T::de($last), 9, false, Pdf::GREY);
        $pdf->space(10);

        $scoreTxt = $score['score'] === null ? 'Nicht ausreichend geprüft' : $score['score'] . ' / 100';
        $scoreCol = $score['score'] === null ? Pdf::ORANGE : ($score['score'] >= 85 ? Pdf::GREEN : ($score['score'] >= 60 ? Pdf::ORANGE : Pdf::RED));
        $pdf->cards([
            ['Offene Verdachtsfälle', count($evs) . ($crit > 0 ? '  (' . $crit . ' kritisch)' : ''), $evs ? Pdf::RED : Pdf::GREEN],
            ['Priorisierte Maßnahmen', (string)count($fs), $fs ? Pdf::ORANGE : Pdf::GREEN],
            ['Sicherheitsbewertung', $scoreTxt, $scoreCol],
            ['Prüfabdeckung', $score['coverage'] . ' %', $score['sufficient'] ? Pdf::BLUE : Pdf::ORANGE],
        ]);
        $pdf->text('Bewertung nur aus aktuellen, gemessenen Kontrollen (' . $score['measured_weight'] . ' von ' . $score['applicable_weight']
            . ' Gewichtspunkten, Schwelle ' . $set->int('coverage_threshold') . ' %). Fehlende Daten zählen nie positiv; Verdachtsfälle gelten unabhängig von der Bewertung.',
            7.5, false, Pdf::GREY);
        $pdf->space(6);

        foreach ($warn as $w) {
            $pdf->box([[(string)$w['text'], false, 8.5]], $w['level'] === 'danger' ? Pdf::RED : Pdf::ORANGE, 4);
        }

        $pdf->heading('1. Offene Verdachtsfälle');
        if ($evs === []) {
            $pdf->text('Keine offenen Verdachtsfälle. Das bedeutet nur, dass in den erfassten Quellen nichts auffällig war (siehe Abschnitt 4).', 8.5);
        }
        foreach ($evs as $e) {
            $det   = json_decode((string)$e['details'], true) ?: [];
            $lines = [
                ['[' . ucfirst((string)$e['severity']) . '] #' . (int)$e['id'] . ' ' . $e['title'], true, 10],
                ['Status: ' . (EventStore::STATUSES[(string)$e['status']] ?? $e['status']) . ($e['owner'] ? ' (' . $e['owner'] . ')' : '')
                    . '   ·   Regel: ' . $e['rule_id'] . ' – ' . (RuleEngine::RULES[(string)$e['rule_id']] ?? ''), false, 8],
                ['Datensätze: ' . (int)$e['record_count'] . '   ·   Quelle: ' . self::source((string)$e['source'])
                    . ((int)$e['source_known'] === 1 ? '' : ' (Quelle unbekannt)') . '   ·   erstmals ' . T::de((string)$e['first_seen'])
                    . ', zuletzt ' . T::de((string)$e['last_seen']) . ' (' . (int)$e['occurrences'] . '×)', false, 8],
            ];
            if ($det !== []) {
                $lines[] = [implode('   ·   ', array_map(static fn($k, $v): string => $k . ': ' . (is_scalar($v) ? (string)$v
                    : (string)json_encode($v, JSON_UNESCAPED_UNICODE)), array_keys($det), $det)), false, 8];
            }
            $lines[] = ['Nächster Untersuchungsschritt: ' . $e['investigation'], true, 8.5];
            $pdf->box($lines, self::sevColor((string)$e['severity']));
            $tl = $db->all('SELECT ts, label FROM ' . Schema::TIMELINE . ' WHERE event_id = :id ORDER BY ts, id LIMIT 30', ['id' => (int)$e['id']]);
            if ($tl !== []) {
                $pdf->table(['Zeitpunkt', 'Zeitverlauf'], [0.2, 0.8], array_map(static fn(array $t): array => [T::de((string)$t['ts']), (string)$t['label']], $tl), 7);
            }
        }

        $pdf->heading('2. Priorisierte Maßnahmen');
        if ($fs === []) {
            $pdf->text('Keine offenen Maßnahmen' . ($score['sufficient'] ? '.' : ' – die Prüfabdeckung reicht aber nicht für eine Aussage.'), 8.5);
        }
        foreach ($fs as $i => $f) {
            $adv   = json_decode((string)$f['advisory'], true) ?: [];
            $owner = (string)$f['owner'] !== '' ? $f['owner'] . ' (übernommen)' : (string)($adv['owner'] ?? 'nicht zugewiesen');
            $lines = [
                [($i + 1) . '. ' . $f['action'], true, 10],
                ['Schwere: ' . ucfirst((string)$f['severity']) . '   ·   Komponente: ' . $f['component'] . '   ·   Zuständig: ' . $owner
                    . '   ·   seit ' . T::de((string)$f['first_seen']), false, 8],
                ['Nachweis: ' . $f['evidence'], false, 8],
                ['Warum wichtig: ' . $f['why'], false, 8],
                ['Prüfung: ' . $f['verify'], false, 8],
            ];
            if (!empty($adv['source'])) {
                $lines[] = ['Meldung: ' . ($adv['id'] ?? '') . '   ·   Quelle: ' . $adv['source'] . '   ·   Datum: ' . (($adv['date'] ?? '') ?: 'Unbekannt')
                    . '   ·   installiert: ' . ($adv['current'] ?? 'Unbekannt') . '   ·   behoben in: ' . ($adv['fixed'] ?? 'Unbekannt')
                    . (!empty($adv['url']) ? '   ·   ' . $adv['url'] : ''), false, 7.5];
            }
            $pdf->box($lines, self::sevColor((string)$f['severity']));
        }

        $pdf->heading('3. Sicherheitsbewertung – Kontrollen');
        $pdf->table(['Kontrolle', 'Gewicht', 'Ergebnis', 'Einfluss', 'Hinweis'], [0.27, 0.08, 0.17, 0.1, 0.38], array_map(
            static fn(array $it): array => [
                (string)$it['label'],
                (string)$it['weight'],
                self::checkState($it),
                $it['impact'] > 0 ? '-' . number_format((float)$it['impact'], 1, ',', '') . ' Pkt.' : '',
                (string)$it['note'],
            ],
            $score['items']
        ));

        $pdf->heading('4. Quellen und Abdeckung');
        $src = $db->all('SELECT * FROM ' . Schema::SOURCE . ' ORDER BY source');
        $pdf->table(['Quelle', 'Status', 'Abdeckung von', 'bis', 'Hinweis'], [0.22, 0.13, 0.14, 0.14, 0.37], array_map(
            static fn(array $r): array => [
                (string)$r['label'],
                [self::SOURCE_STATES[(string)$r['status']] ?? (string)$r['status'], (string)$r['status'] === 'ok' ? Pdf::GREEN : Pdf::RED, true],
                $r['coverage_from'] ? T::de((string)$r['coverage_from']) : ['Keine Daten für diesen Zeitraum', Pdf::RED],
                T::de((string)$r['coverage_to']),
                (string)$r['note'],
            ],
            $src
        ) ?: [['Noch keine Prüfung gelaufen.', '', '', '', '']]);
        $pdf->text('Für JTL nicht sichtbar (benötigt Hosting-/Audit-Quelle):', 8.5, true);
        $pdf->table(['Ereignis', 'Benötigte Quelle'], [0.4, 0.6], array_map(static fn($k, $v): array => [(string)$k, (string)$v],
            array_keys(Collectors::INVISIBLE), Collectors::INVISIBLE));

        $pdf->heading('5. Dateiintegrität');
        $res = json_decode((string)$s->store->snapshot('integrity_result'), true) ?: [];
        if (!$res) {
            $pdf->text('Noch kein abgeschlossener Dateiscan.', 8.5);
        } else {
            $pdf->text('Letzter Abschluss: ' . T::de((string)($res['finished'] ?? '')), 8, false, Pdf::GREY);
            $pdf->table(['Bereich', 'Version', 'Dateien', 'Status', '+ / ~ / -'], [0.36, 0.12, 0.1, 0.27, 0.15], array_map(
                static fn(array $sc): array => [
                    (string)$sc['label'],
                    (string)$sc['version'],
                    (string)(int)$sc['files'],
                    [self::INTEGRITY_STATES[(string)$sc['status']] ?? (string)$sc['status'], (string)$sc['status'] === 'ok' ? Pdf::GREEN
                        : (in_array($sc['status'], ['abweichung', 'referenz_manipuliert'], true) ? Pdf::RED : Pdf::ORANGE), true],
                    (int)($sc['added_count'] ?? 0) . ' / ' . (int)($sc['changed_count'] ?? 0) . ' / ' . (int)($sc['deleted_count'] ?? 0),
                ],
                $res['scopes'] ?? []
            ));
        }

        $pdf->space(6);
        $pdf->text('Hinweis: JTLBreton arbeitet ausschließlich passiv (keine Angriffe, kein Löschen, kein automatisches Patchen, keine Kontosperren). '
            . 'Dieser Bericht enthält keine Passwörter, Tokens, Sitzungs-Cookies, Kunden-E-Mails, Adressen oder Bestellinhalte. '
            . 'Er enthält Admin-Login-Namen und gegebenenfalls IP-Adressen von Admin-Anmeldungen – bitte vertraulich behandeln.', 7, false, Pdf::GREY);

        return $pdf->output();
    }

    /**
     * @param array<string, mixed> $it
     */
    private static function checkState(array $it): array
    {
        if (!$it['applicable']) {
            return ['Nicht anwendbar', Pdf::GREY];
        }
        if ($it['stale']) {
            return ['Veraltet – nicht gewertet', Pdf::ORANGE, true];
        }
        if (!$it['measured']) {
            return ['Nicht gemessen', Pdf::GREY, true];
        }

        return $it['passed'] ? ['Bestanden', Pdf::GREEN, true] : ['Nicht bestanden', Pdf::RED, true];
    }

    /**
     * @return float[]
     */
    private static function sevColor(string $sev): array
    {
        return ['kritisch' => Pdf::RED, 'hoch' => Pdf::ORANGE, 'mittel' => Pdf::BLUE][$sev] ?? Pdf::GREY;
    }

    private static function source(string $s): string
    {
        return Collectors::SOURCES[$s] ?? ExpectedJobs::SOURCES[$s] ?? ($s === 'unbekannt' ? 'Unbekannt' : $s);
    }
}
