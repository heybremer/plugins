<?php

declare(strict_types=1);

use Plugin\jtlbreton\src\FindingStore;
use Plugin\jtlbreton\src\Pdf;
use Plugin\jtlbreton\src\Report;
use Plugin\jtlbreton\src\Schema;
use Plugin\jtlbreton\src\T;

/**
 * @return array{0: string, 1: string[]} pdf bytes, decompressed page streams
 */
function r_build(int $events, int $findings): array
{
    $db   = test_db();
    $root = test_root();
    $env  = test_env($root);
    $env->constants['DEBUG_LEVEL'] = 1;
    $s   = test_scanner($db, $env);
    $now = (int)strtotime('2026-12-02 10:00:00');
    $s->runChecks($now, ['debug', 'install_dir']);
    for ($i = 1; $i <= $events; $i++) {
        $s->events->raise(['rule' => 'R03', 'key' => 'k' . $i, 'severity' => $i % 2 ? 'kritisch' : 'hoch',
            'title' => 'Erfolgreicher Login nach Fehlversuchen (Prüfung für Administratorkonto „chef“)', 'source' => 'auth_log',
            'source_known' => true, 'count' => 6, 'investigation' => 'Mit dem Kontoinhaber klären, ob die Anmeldung von ihm stammt; '
                . 'Passwort ändern und 2FA aktivieren (Klammern (test) und Backslash \\ werden maskiert).',
            'label' => 'Login ok', 'obs_id' => $i, 'ts' => $now, 'details' => ['Login' => 'chef', 'IP' => '203.0.113.0']]);
    }
    $list = [];
    for ($i = 1; $i <= $findings; $i++) {
        $list[] = FindingStore::make('webroot:f' . $i . '.sql', 'webroot_files', 'kritisch', 'Webroot', 'Datei f' . $i . '.sql aus dem Webroot entfernen',
            'HEAD https://shop.test/f' . $i . '.sql → 200', 'Öffentlich abrufbare Sicherung.', 'URL erneut aufrufen, Ergebnis muss 403/404 sein.');
    }
    if ($list !== []) {
        $s->findings->saveCheck(['id' => 'webroot_files', 'applicable' => true, 'measured' => true, 'passed' => false, 'note' => 'x', 'findings' => $list], $now);
    }
    $pdf     = Report::build($s, $now, 'chef');
    $streams = [];
    preg_match_all('/<< \/Length (\d+) \/Filter \/FlateDecode >>\nstream\n/', $pdf, $m, PREG_OFFSET_CAPTURE);
    foreach ($m[0] as $k => $hit) {
        $streams[] = (string)gzuncompress(substr($pdf, $hit[1] + strlen($hit[0]), (int)$m[1][$k][0]));
    }
    rrmdir($root);

    return [$pdf, $streams];
}

function test_r_pdf_struktur_und_inhalt(): void
{
    [$pdf, $streams] = r_build(2, 3);
    ok(str_starts_with($pdf, '%PDF-1.4'));
    ok(str_ends_with($pdf, "%%EOF\n"));
    preg_match('/startxref\n(\d+)/', $pdf, $sx);
    eq("xref\n", substr($pdf, (int)$sx[1], 5), 'startxref zeigt auf xref');
    preg_match_all('/^(\d{10}) 00000 n $/m', $pdf, $offs);
    foreach ($offs[1] as $i => $o) {
        eq(($i + 1) . ' 0 obj', substr($pdf, (int)$o, strlen(($i + 1) . ' 0 obj')), 'xref-Offset Objekt ' . ($i + 1));
    }
    $all = implode("\n", $streams);
    ok(str_contains($all, '(JTLBreton Sicherheitsbericht)'));
    ok(str_contains($all, 'Offene Verdachtsf' . "\xE4" . 'lle'), 'Umlaut in WinAnsi');
    ok(str_contains($all, '\\(test\\)') && str_contains($all, '\\\\'), 'Klammern/Backslash maskiert');
    ok(str_contains($all, 'Datei f1.sql aus dem Webroot entfernen'), 'Maßnahme beginnt mit Aufgabe');
    ok(str_contains($all, '203.0.113.0'), 'Details des Falls');
    ok(str_contains($all, 'Seite 1 von ' . count($streams)), 'Seitenzahl');
    ok(!str_contains($all, '?berpr'), 'keine kaputten Zeichen');
}

function test_r_seitenumbruch_und_leerer_zustand(): void
{
    [$pdf, $streams] = r_build(25, 30);
    ok(count($streams) >= 4, 'mehrere Seiten: ' . count($streams));
    ok(str_contains($pdf, '/Count ' . count($streams)));
    foreach ($streams as $st) {
        preg_match_all('/ ([\d.]+) Td /', $st, $m);
        foreach ($m[1] as $y) {
            ok((float)$y >= 20 && (float)$y <= Pdf::H, 'Text innerhalb der Seite');
        }
    }
    [, $empty] = r_build(0, 0);
    $all = implode("\n", $empty);
    ok(str_contains($all, 'Keine offenen Verdachtsf'));
    ok(str_contains($all, '(Nicht ausreichend'), 'keine positive Bewertung ohne Daten');
}

function test_r_umbruch_breite(): void
{
    $p = new Pdf();
    foreach ($p->wrap(str_repeat('Sicherheitsüberprüfung ', 40) . str_repeat('X', 300), 9, 200) as $line) {
        ok($p->width(mb_convert_encoding($line, 'UTF-8', 'Windows-1252'), 9) <= 200.01, 'Zeile passt');
    }
    eq(["Pfad /api/\x85)"], $p->wrap('Pfad /api/…)', 9, 400), 'Ellipse (0x85) ist kein Zeilenumbruch');
    eq('->', Pdf::enc('→'));
    eq("\x84a\x93", Pdf::enc('„a“'));
    ok(T::de(null) !== '');
}
