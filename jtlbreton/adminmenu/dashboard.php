<?php

declare(strict_types=1);

use JTL\Helpers\Form;
use JTL\Shop;
use Plugin\jtlbreton\src\Collectors;
use Plugin\jtlbreton\src\Db;
use Plugin\jtlbreton\src\Env;
use Plugin\jtlbreton\src\EventStore;
use Plugin\jtlbreton\src\ExpectedJobs;
use Plugin\jtlbreton\src\FindingStore;
use Plugin\jtlbreton\src\Report;
use Plugin\jtlbreton\src\RuleEngine;
use Plugin\jtlbreton\src\Scanner;
use Plugin\jtlbreton\src\Schema;
use Plugin\jtlbreton\src\Score;
use Plugin\jtlbreton\src\Settings;
use Plugin\jtlbreton\src\T;
use Plugin\jtlbreton\src\Access;

if (!\defined('PFAD_ROOT')) {
    exit;
}
require_once \dirname(__DIR__) . '/autoload.php';
require_once __DIR__ . '/view.php';

$jbPlugin = $oPlugin ?? $plugin ?? null;
$jbDb     = new Db(Shop::Container()->getDB()->getPDO());
if (!$jbDb->tableExists(Schema::EVENT)) {
    Schema::install($jbDb);
}
$jbScanner = new Scanner($jbDb, Env::fromShop(), \dirname(__DIR__) . '/data/');
$jbAccess  = Access::fromShop($jbScanner->settings, $jbPlugin !== null ? (int)$jbPlugin->getID() : 0);
if (!$jbAccess->canView()) {
    echo '<div class="alert alert-danger">Kein Zugriff auf JTLBreton.</div>';

    return;
}
$jbNow    = time();
$jbActor  = $jbAccess->login();
$jbMenuId = isset($menu) && is_object($menu) ? (int)($menu->kPluginAdminMenu ?? $menu->id ?? 0) : 0;
$jbBase   = (string)(isset($smarty) ? $smarty->getTemplateVars('pluginBackendURL') : '') ?: strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?');
$jbUrl    = static function (array $q = []) use ($jbBase, $jbMenuId): string {
    $q = ['kPluginAdminMenu' => $jbMenuId] + $q;

    return $jbBase . '?' . http_build_query($q);
};
$jbScanner->store->setSnapshot('admin_link', $jbUrl(), $jbNow);

// ------------------------------------------------------------------ actions (POST + CSRF)
$jbMsg = [];
$jbErr = [];
$jbAct = (string)($_POST['jbAction'] ?? '');
if ($jbAct !== '') {
    if (!Form::validateToken()) {
        $jbErr[] = 'Sicherheits-Token ungültig. Bitte Seite neu laden.';
    } else {
        $id     = (int)($_POST['id'] ?? 0);
        $reason = (string)($_POST['reason'] ?? '');
        $need   = static function (bool $ok) use (&$jbErr): bool {
            if (!$ok) {
                $jbErr[] = 'Für diese Aktion fehlt die Berechtigung (Administratorengruppe oder freigegebener Login).';
            }

            return $ok;
        };
        switch ($jbAct) {
            case 'pdf_report':
                $pdf = Report::build($jbScanner, $jbNow, $jbActor);
                $jbScanner->store->audit($jbNow, $jbActor, 'report_pdf', 'Sicherheitsbericht', strlen($pdf) . ' Bytes');
                while (ob_get_level() > 0) {
                    ob_end_clean();
                }
                header('Content-Type: application/pdf');
                header('Content-Disposition: attachment; filename="' . Report::filename($jbNow) . '"');
                header('Content-Length: ' . strlen($pdf));
                header('Cache-Control: no-store, private');
                header('X-Content-Type-Options: nosniff');
                echo $pdf;
                exit;
            case 'scan_now':
                $r       = $jbScanner->step($jbNow, 15.0, ['force_checks' => true]);
                $jbMsg[] = $r['message'] . ($r['created'] ? ' ' . count($r['created']) . ' neue Verdachtsfälle.' : '');
                break;
            case 'integrity_start':
                $jbScanner->integrity->start($jbNow);
                $r       = $jbScanner->step($jbNow, 15.0);
                $jbMsg[] = 'Dateiprüfung gestartet. ' . $r['message'];
                $jbScanner->store->audit($jbNow, $jbActor, 'integrity_start', 'Dateiprüfung');
                break;
            case 'recheck':
                $f = $jbDb->one('SELECT * FROM ' . Schema::FINDING . ' WHERE id = :id', ['id' => $id]);
                if ($f !== null) {
                    $check = (string)$f['check_id'];
                    if (str_starts_with($check, 'integrity_')) {
                        $jbScanner->integrity->start($jbNow);
                        $r = $jbScanner->step($jbNow, 15.0);
                    } else {
                        $r = $jbScanner->step($jbNow, 15.0, ['force_checks' => true, 'only' => [$check]]);
                    }
                    $f2      = $jbDb->one('SELECT status FROM ' . Schema::FINDING . ' WHERE id = :id', ['id' => $id]);
                    $jbMsg[] = 'Erneut geprüft: ' . ($f2 === null ? 'entfernt' : (FindingStore::STATUSES[(string)$f2['status']] ?? $f2['status']))
                        . (($r['pending'] ?? false) ? ' (Dateiprüfung läuft noch im Hintergrund)' : '');
                    $jbScanner->store->audit($jbNow, $jbActor, 'finding_recheck', 'Maßnahme #' . $id, (string)($f2['status'] ?? 'entfernt'));
                }
                break;
            case 'event_status':
                $e = $jbScanner->events->setStatus($id, (string)($_POST['status'] ?? ''), $reason, $jbActor, $jbAccess->canConfirm(), $jbNow);
                $e === null ? $jbMsg[] = 'Status gespeichert.' : $jbErr[] = $e;
                break;
            case 'event_claim':
                $jbScanner->events->claim($id, $jbActor, $jbNow);
                $jbMsg[] = 'Verdachtsfall übernommen.';
                break;
            case 'finding_claim':
                $e = $jbScanner->findings->claim($id, $jbActor, $jbNow);
                $e === null ? $jbMsg[] = 'Maßnahme übernommen.' : $jbErr[] = $e;
                break;
            case 'finding_fp':
                $e = $jbScanner->findings->falsePositive($id, $reason, $jbActor, $jbNow);
                $e === null ? $jbMsg[] = 'Als Fehlalarm markiert.' : $jbErr[] = $e;
                break;
            case 'finding_reopen':
                $jbScanner->findings->reopen($id, $jbActor, $jbNow);
                $jbMsg[] = 'Maßnahme wieder geöffnet.';
                break;
            case 'ref_approve':
                if ($need($jbAccess->canConfirm())) {
                    $e = $jbScanner->integrity->approve((string)($_POST['scope'] ?? ''), $reason, $jbActor, $jbNow);
                    if ($e === null) {
                        $jbScanner->applyIntegrity($jbNow);
                        $jbMsg[] = 'Referenz bestätigt.';
                    } else {
                        $jbErr[] = $e;
                    }
                }
                break;
            case 'ref_approve_all':
                if ($need($jbAccess->canConfirm())) {
                    $res = json_decode((string)$jbScanner->store->snapshot('integrity_result'), true) ?: [];
                    $n   = 0;
                    foreach ($res['scopes'] ?? [] as $sc) {
                        if (in_array($sc['status'], ['keine_referenz', 'veraltet'], true) && !($sc['scope'] === 'core' && $sc['algo'] === 'md5')) {
                            $e = $jbScanner->integrity->approve($sc['scope'], $reason, $jbActor, $jbNow);
                            $e === null ? ++$n : $jbErr[] = $sc['label'] . ': ' . $e;
                            if ($e !== null && str_contains($e, 'Begründung')) {
                                break;
                            }
                        }
                    }
                    $jbScanner->applyIntegrity($jbNow);
                    $jbMsg[] = $n . ' Referenzen bestätigt.';
                }
                break;
            case 'job_add':
                if ($need($jbAccess->canConfirm())) {
                    $e = (new ExpectedJobs($jbDb))->save(array_map('strval', $_POST), $jbActor, $jbNow);
                    if ($e === null) {
                        $jbScanner->store->audit($jbNow, $jbActor, 'job_add', (string)$_POST['name'], json_encode(array_intersect_key($_POST,
                            array_flip(['source', 'scope', 'weekdays', 'time_from', 'time_to', 'max_volume', 'window_minutes']))) ?: '');
                        $jbMsg[] = 'Erwarteter Job gespeichert.';
                    } else {
                        $jbErr[] = $e;
                    }
                }
                break;
            case 'job_toggle':
                if ($need($jbAccess->canConfirm())) {
                    $j = $jbDb->one('SELECT * FROM ' . Schema::JOB . ' WHERE id = :id', ['id' => $id]);
                    if ($j !== null) {
                        $jbDb->update(Schema::JOB, ['active' => (int)$j['active'] === 1 ? 0 : 1], ['id' => $id]);
                        $jbScanner->store->audit($jbNow, $jbActor, 'job_toggle', (string)$j['name'], (int)$j['active'] === 1 ? 'deaktiviert' : 'aktiviert');
                    }
                }
                break;
            case 'settings_save':
                if ($need($jbAccess->canConfirm())) {
                    $old     = $jbScanner->settings->all();
                    $changes = [];
                    foreach (array_keys(Settings::DEFS) as $k) {
                        $v = Settings::DEFS[$k][2] === 'bool' ? (isset($_POST['set'][$k]) ? '1' : '0') : (string)($_POST['set'][$k] ?? $old[$k]);
                        if ($v === $old[$k]) {
                            continue;
                        }
                        $e = $jbScanner->settings->set($k, $v);
                        $e === null ? $changes[] = $k . ': ' . $old[$k] . ' → ' . $v : $jbErr[] = $e;
                    }
                    if ($changes !== []) {
                        $jbScanner->store->audit($jbNow, $jbActor, 'settings', 'Einstellungen', implode('; ', $changes));
                        $jbMsg[] = count($changes) . ' Einstellung(en) gespeichert.';
                    }
                }
                break;
        }
    }
}

// ------------------------------------------------------------------ data
$jbTab      = (string)($_GET['jb'] ?? 'uebersicht');
$jbChecks   = $jbDb->all('SELECT * FROM ' . Schema::CHECK);
$jbScore    = Score::compute($jbChecks, $jbNow, $jbScanner->settings->int('check_max_age_h'), $jbScanner->settings->int('coverage_threshold'));
$jbWarn     = $jbScanner->warnings($jbNow);
$jbSevOrder = "CASE severity WHEN 'kritisch' THEN 4 WHEN 'hoch' THEN 3 WHEN 'mittel' THEN 2 ELSE 1 END";
$jbOpenEv   = $jbDb->all('SELECT * FROM ' . Schema::EVENT . " WHERE status IN ('verdacht', 'in_pruefung') ORDER BY " . $jbSevOrder . ' DESC, last_seen DESC');
$jbCritEv   = count(array_filter($jbOpenEv, static fn(array $e): bool => $e['severity'] === 'kritisch'));
$jbOpenF    = $jbDb->all('SELECT * FROM ' . Schema::FINDING . " WHERE status IN ('offen', 'uebernommen') ORDER BY " . $jbSevOrder . ' DESC, first_seen ASC');
$jbLast     = $jbScanner->store->snapshot('last_success');
$jbRun      = $jbScanner->integrity->currentRun();

$jbTabs = [
    'uebersicht'    => 'Übersicht',
    'faelle'        => 'Verdachtsfälle (' . count($jbOpenEv) . ')',
    'massnahmen'    => 'Maßnahmen (' . count($jbOpenF) . ')',
    'integritaet'   => 'Integrität',
    'jobs'          => 'Erwartete Jobs',
    'quellen'       => 'Quellen & Abdeckung',
    'audit'         => 'Audit-Log',
    'einstellungen' => 'Einstellungen',
];
?>
<div class="jb">
<?= jb_style() ?>
<div class="d-flex flex-wrap align-items-center justify-content-between mb-3">
    <h2 class="mb-2">JTLBreton Sicherheitszentrale</h2>
    <div class="d-flex mb-2">
        <form method="post" class="mr-2">
            <?= Form::getTokenInput() ?><input type="hidden" name="jbAction" value="pdf_report">
            <button class="btn btn-outline-secondary" type="submit">Bericht als PDF</button>
        </form>
        <form method="post">
            <?= Form::getTokenInput() ?><input type="hidden" name="jbAction" value="scan_now">
            <button class="btn btn-primary" type="submit">Jetzt prüfen</button>
        </form>
    </div>
</div>
<?php foreach ($jbErr as $m): ?><div class="alert alert-danger"><?= jb_h($m) ?></div><?php endforeach; ?>
<?php foreach ($jbMsg as $m): ?><div class="alert alert-success"><?= jb_h($m) ?></div><?php endforeach; ?>
<?php foreach ($jbWarn as $w): ?><div class="alert alert-<?= jb_h($w['level']) ?> py-2"><?= jb_h($w['text']) ?></div><?php endforeach; ?>

<ul class="nav nav-tabs mb-3">
<?php foreach ($jbTabs as $k => $label): ?>
    <li class="nav-item"><a class="nav-link<?= $jbTab === $k || ($jbTab === 'fall' && $k === 'faelle') ? ' active' : '' ?>" href="<?= jb_h($jbUrl(['jb' => $k])) ?>"><?= jb_h($label) ?></a></li>
<?php endforeach; ?>
</ul>

<?php if ($jbTab === 'uebersicht'): ?>
<div class="row jb-cards">
    <div class="col-md-6 col-xl-3 mb-3"><div class="card h-100 <?= $jbOpenEv ? 'jb-alert' : '' ?>"><div class="card-body">
        <div class="jb-k">Offene Verdachtsfälle</div>
        <div class="jb-v"><?= count($jbOpenEv) ?></div>
        <div class="small"><?= $jbCritEv ?> kritisch</div>
    </div></div></div>
    <div class="col-md-6 col-xl-3 mb-3"><div class="card h-100"><div class="card-body">
        <div class="jb-k">Sicherheitsbewertung</div>
        <?php if ($jbScore['score'] === null): ?>
            <div class="jb-v jb-na">Nicht ausreichend geprüft</div>
        <?php else: ?>
            <div class="jb-v jb-score-<?= $jbScore['score'] >= 85 ? 'ok' : ($jbScore['score'] >= 60 ? 'mid' : 'bad') ?>"><?= $jbScore['score'] ?> / 100</div>
        <?php endif; ?>
        <div class="small">Nur aktuelle, gemessene Kontrollen. Verdachtsfälle werden unabhängig davon angezeigt.</div>
    </div></div></div>
    <div class="col-md-6 col-xl-3 mb-3"><div class="card h-100"><div class="card-body">
        <div class="jb-k">Prüfabdeckung</div>
        <div class="jb-v"><?= $jbScore['coverage'] ?> %</div>
        <div class="small"><?= $jbScore['measured_weight'] ?> von <?= $jbScore['applicable_weight'] ?> Gewichtspunkten gemessen (Schwelle <?= $jbScanner->settings->int('coverage_threshold') ?> %)</div>
    </div></div></div>
    <div class="col-md-6 col-xl-3 mb-3"><div class="card h-100"><div class="card-body">
        <div class="jb-k">Letzte erfolgreiche Prüfung</div>
        <div class="jb-v jb-small"><?= jb_h(T::de($jbLast)) ?></div>
        <div class="small"><?= $jbRun ? 'Dateiprüfung läuft (Lauf #' . (int)$jbRun['id'] . ')' : 'Dateiprüfung: ' . jb_h(T::de((string)($jbScanner->integrity->lastDone()['finished'] ?? ''))) ?></div>
    </div></div></div>
</div>

<h3>Offene Verdachtsfälle</h3>
<?php if ($jbOpenEv === []): ?>
    <p class="text-muted">Keine offenen Verdachtsfälle. Das bedeutet nur, dass in den erfassten Quellen nichts auffällig war – siehe „Quellen &amp; Abdeckung“.</p>
<?php else: ?>
    <?= jb_event_table(array_slice($jbOpenEv, 0, 10), $jbUrl) ?>
<?php endif; ?>

<h3 class="mt-4">Priorisierte Maßnahmen</h3>
<?php if ($jbOpenF === []): ?>
    <p class="text-muted">Keine offenen Maßnahmen<?= $jbScore['sufficient'] ? '' : ' – die Prüfabdeckung reicht aber nicht für eine Aussage' ?>.</p>
<?php else: ?>
    <?php foreach (array_slice($jbOpenF, 0, 8) as $f): ?><?= jb_finding_card($f, $jbAccess) ?><?php endforeach; ?>
    <?php if (count($jbOpenF) > 8): ?><a href="<?= jb_h($jbUrl(['jb' => 'massnahmen'])) ?>">Alle <?= count($jbOpenF) ?> Maßnahmen anzeigen</a><?php endif; ?>
<?php endif; ?>

<h3 class="mt-4">Sicherheitsbewertung – Gewichtung</h3>
<table class="table table-sm table-striped">
    <thead><tr><th>Kontrolle</th><th class="text-right">Gewicht</th><th>Ergebnis</th><th class="text-right">Einfluss</th><th>Hinweis</th></tr></thead>
    <tbody>
    <?php foreach ($jbScore['items'] as $it): ?>
        <tr>
            <td><?= jb_h($it['label']) ?></td>
            <td class="text-right"><?= (int)$it['weight'] ?></td>
            <td><?= jb_check_state($it) ?></td>
            <td class="text-right"><?= $it['impact'] > 0 ? '−' . jb_h(number_format($it['impact'], 1, ',', '')) . ' Pkt.' : '' ?></td>
            <td class="small"><?= jb_h($it['note']) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>

<?php elseif ($jbTab === 'faelle'): ?>
<?php $jbAll = $jbDb->all('SELECT * FROM ' . Schema::EVENT . ' ORDER BY CASE WHEN status IN (\'verdacht\', \'in_pruefung\') THEN 0 ELSE 1 END, ' . $jbSevOrder . ' DESC, last_seen DESC LIMIT 300'); ?>
<?= $jbAll === [] ? '<p class="text-muted">Noch keine Verdachtsfälle.</p>' : jb_event_table($jbAll, $jbUrl) ?>
<h4 class="mt-4">Regeln</h4>
<ul class="small"><?php foreach (RuleEngine::RULES as $rid => $rl): ?><li><b><?= jb_h($rid) ?></b> <?= jb_h($rl) ?></li><?php endforeach; ?></ul>

<?php elseif ($jbTab === 'fall'): ?>
<?php
$ev = $jbDb->one('SELECT * FROM ' . Schema::EVENT . ' WHERE id = :id', ['id' => (int)($_GET['id'] ?? 0)]);
if ($ev === null): ?>
    <div class="alert alert-warning">Verdachtsfall nicht gefunden.</div>
<?php else:
    $tl = $jbDb->all('SELECT * FROM ' . Schema::TIMELINE . ' WHERE event_id = :id ORDER BY ts, id', ['id' => (int)$ev['id']]);
    $det = json_decode((string)$ev['details'], true) ?: []; ?>
    <p><a href="<?= jb_h($jbUrl(['jb' => 'faelle'])) ?>">← Alle Verdachtsfälle</a></p>
    <h3><?= jb_sev((string)$ev['severity']) ?> #<?= (int)$ev['id'] ?> <?= jb_h((string)$ev['title']) ?></h3>
    <div class="row">
        <div class="col-lg-7">
            <table class="table table-sm">
                <tr><th>Status</th><td><?= jb_h(EventStore::STATUSES[(string)$ev['status']] ?? (string)$ev['status']) ?>
                    <?= $ev['status_by'] ? ' – ' . jb_h((string)$ev['status_by']) . ', ' . jb_h(T::de((string)$ev['status_at'])) : '' ?>
                    <?= $ev['status_reason'] ? '<br><span class="small">Begründung: ' . jb_h((string)$ev['status_reason']) . '</span>' : '' ?></td></tr>
                <tr><th>Ausgelöste Regel</th><td><?= jb_h((string)$ev['rule_id']) ?> – <?= jb_h(RuleEngine::RULES[(string)$ev['rule_id']] ?? '') ?></td></tr>
                <tr><th>Datensätze</th><td><?= (int)$ev['record_count'] ?></td></tr>
                <tr><th>Quelle</th><td><?= jb_h(jb_source_label((string)$ev['source'])) ?><?= (int)$ev['source_known'] === 1 ? '' : ' <span class="badge badge-danger">Quelle unbekannt</span>' ?></td></tr>
                <tr><th>Erstmals / zuletzt</th><td><?= jb_h(T::de((string)$ev['first_seen'])) ?> / <?= jb_h(T::de((string)$ev['last_seen'])) ?> (<?= (int)$ev['occurrences'] ?>×)</td></tr>
                <tr><th>Bearbeiter</th><td><?= jb_h((string)($ev['owner'] ?: '–')) ?></td></tr>
                <?php foreach ($det as $k => $v): ?><tr><th><?= jb_h((string)$k) ?></th><td><?= jb_h(is_scalar($v) ? (string)$v : json_encode($v, JSON_UNESCAPED_UNICODE)) ?></td></tr><?php endforeach; ?>
            </table>
            <div class="alert alert-info"><b>Nächster Untersuchungsschritt:</b> <?= jb_h((string)$ev['investigation']) ?></div>
            <h4>Zeitverlauf</h4>
            <ul class="jb-timeline">
            <?php foreach ($tl as $t): $d = json_decode((string)$t['data'], true) ?: []; ?>
                <li><span class="jb-ts"><?= jb_h(T::de((string)$t['ts'])) ?></span> <?= jb_h((string)$t['label']) ?>
                <?php if ($d): ?><div class="small text-muted"><?php foreach ($d as $k => $v): ?><?= jb_h((string)$k) ?>: <?= jb_h(is_scalar($v) ? (string)$v : json_encode($v, JSON_UNESCAPED_UNICODE)) ?>; <?php endforeach; ?></div><?php endif; ?></li>
            <?php endforeach; ?>
            </ul>
        </div>
        <div class="col-lg-5">
            <div class="card"><div class="card-body">
                <h5>Bearbeiten</h5>
                <form method="post" class="mb-3"><?= Form::getTokenInput() ?>
                    <input type="hidden" name="jbAction" value="event_claim"><input type="hidden" name="id" value="<?= (int)$ev['id'] ?>">
                    <button class="btn btn-outline-secondary btn-sm">Übernehmen</button>
                </form>
                <form method="post"><?= Form::getTokenInput() ?>
                    <input type="hidden" name="jbAction" value="event_status"><input type="hidden" name="id" value="<?= (int)$ev['id'] ?>">
                    <div class="form-group"><label>Neuer Status</label>
                        <select name="status" class="form-control">
                            <?php foreach (EventStore::STATUSES as $sk => $sl): if ($sk === 'bestaetigt' && !$jbAccess->canConfirm()) { continue; } ?>
                                <option value="<?= jb_h($sk) ?>"<?= $sk === $ev['status'] ? ' selected' : '' ?>><?= jb_h($sl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group"><label>Begründung (Pflicht bei Bestätigt, Fehlalarm, Geschlossen)</label>
                        <textarea name="reason" class="form-control" rows="3" maxlength="2000"></textarea></div>
                    <button class="btn btn-primary btn-sm">Status speichern</button>
                    <?php if (!$jbAccess->canConfirm()): ?><p class="small text-muted mt-2">„Bestätigt“ dürfen nur Administratoren bzw. freigegebene Logins setzen.</p><?php endif; ?>
                </form>
            </div></div>
        </div>
    </div>
<?php endif; ?>

<?php elseif ($jbTab === 'massnahmen'): ?>
<?php foreach ($jbOpenF as $f): ?><?= jb_finding_card($f, $jbAccess) ?><?php endforeach; ?>
<?php if ($jbOpenF === []): ?><p class="text-muted">Keine offenen Maßnahmen.</p><?php endif; ?>
<?php $jbDone = $jbDb->all('SELECT * FROM ' . Schema::FINDING . " WHERE status IN ('fehlalarm', 'behoben') ORDER BY last_seen DESC LIMIT 100"); ?>
<?php if ($jbDone): ?>
<h4 class="mt-4">Erledigt / Fehlalarm</h4>
<table class="table table-sm"><thead><tr><th>Status</th><th>Maßnahme</th><th>Komponente</th><th>Begründung</th><th>Zuletzt gesehen</th><th></th></tr></thead><tbody>
<?php foreach ($jbDone as $f): ?>
    <tr><td><?= jb_h(FindingStore::STATUSES[(string)$f['status']] ?? '') ?></td><td><?= jb_h((string)$f['action']) ?></td><td><?= jb_h((string)$f['component']) ?></td>
        <td class="small"><?= jb_h((string)$f['reason']) ?><?= $f['owner'] ? ' (' . jb_h((string)$f['owner']) . ')' : '' ?></td><td><?= jb_h(T::de((string)$f['last_seen'])) ?></td>
        <td><?php if ($f['status'] === 'fehlalarm'): ?><form method="post"><?= Form::getTokenInput() ?><input type="hidden" name="jbAction" value="finding_reopen"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>"><button class="btn btn-link btn-sm p-0">Wieder öffnen</button></form><?php endif; ?></td></tr>
<?php endforeach; ?>
</tbody></table>
<?php endif; ?>

<?php elseif ($jbTab === 'integritaet'): ?>
<?php $res = json_decode((string)$jbScanner->store->snapshot('integrity_result'), true) ?: []; ?>
<div class="d-flex flex-wrap align-items-center mb-3">
    <form method="post" class="mr-3"><?= Form::getTokenInput() ?><input type="hidden" name="jbAction" value="integrity_start">
        <button class="btn btn-outline-primary btn-sm">Dateiprüfung neu starten</button></form>
    <span class="small text-muted"><?= $jbRun ? 'Läuft seit ' . jb_h(T::de((string)$jbRun['started'])) . ', zuletzt aktiv ' . jb_h(T::de((string)$jbRun['heartbeat'])) . ' – wird im Hintergrund fortgesetzt.'
        : 'Letzter Abschluss: ' . jb_h(T::de((string)($res['finished'] ?? ''))) ?></span>
</div>
<p class="small">Core: Vergleich mit der JTL-Prüfsummendatei aus dem installierten Paket (<code>admin/includes/shopmd5files/</code>). Plugins/Templates: nur gegen eine vom Admin bestätigte Referenz – der erste Scan wird nie automatisch übernommen. Nach geplanten Updates muss die Referenz neu bestätigt werden.</p>
<?php if (!$res): ?>
    <p class="text-muted">Noch kein abgeschlossener Scan.</p>
<?php else: ?>
    <?php if ($jbAccess->canConfirm()): ?>
    <form method="post" class="form-inline mb-3"><?= Form::getTokenInput() ?><input type="hidden" name="jbAction" value="ref_approve_all">
        <input name="reason" class="form-control form-control-sm mr-2" style="min-width:320px" placeholder="Begründung, z. B. „Dateien mit Originalpaketen verglichen“" required minlength="5">
        <button class="btn btn-sm btn-outline-secondary" onclick="return confirm('Alle Bereiche ohne gültige Referenz mit dem aktuellen Dateistand bestätigen?');">Alle ohne Referenz bestätigen</button>
    </form>
    <?php endif; ?>
    <table class="table table-sm"><thead><tr><th>Bereich</th><th>Version</th><th>Dateien</th><th>Status</th><th>+ / ~ / −</th><th>Referenz</th><th></th></tr></thead><tbody>
    <?php foreach ($res['scopes'] ?? [] as $sc): ?>
        <tr>
            <td><?= jb_h($sc['label']) ?></td><td><?= jb_h((string)$sc['version']) ?></td><td><?= (int)$sc['files'] ?></td>
            <td><?= jb_integrity_state((string)$sc['status']) ?></td>
            <td><?= (int)($sc['added_count'] ?? 0) ?> / <?= (int)($sc['changed_count'] ?? 0) ?> / <?= (int)($sc['deleted_count'] ?? 0) ?></td>
            <td class="small"><?php if (($sc['reference']['type'] ?? '') === 'jtl_csv'): ?>JTL-Prüfsummen <?= jb_h((string)$sc['reference']['file']) ?>
                <?php elseif (!empty($sc['reference'])): ?>v<?= jb_h((string)$sc['reference']['version']) ?>, <?= jb_h((string)$sc['reference']['approved_by']) ?>, <?= jb_h(T::de((string)$sc['reference']['approved_at'])) ?><?php else: ?>–<?php endif; ?></td>
            <td><?php if (($sc['added_count'] ?? 0) + ($sc['changed_count'] ?? 0) + ($sc['deleted_count'] ?? 0) > 0): ?>
                <details><summary class="small">Dateien</summary><div class="jb-files"><?php foreach (['added' => '+', 'changed' => '~', 'deleted' => '−'] as $k => $sym): foreach ($sc[$k] ?? [] as $p): ?><div><?= $sym ?> <?= jb_h((string)$p) ?></div><?php endforeach; endforeach; ?></div></details>
                <?php endif; ?>
                <?php if ($jbAccess->canConfirm() && !($sc['scope'] === 'core' && $sc['algo'] === 'md5')): ?>
                <details><summary class="small">Referenz bestätigen</summary>
                    <form method="post"><?= Form::getTokenInput() ?><input type="hidden" name="jbAction" value="ref_approve"><input type="hidden" name="scope" value="<?= jb_h($sc['scope']) ?>">
                    <input name="reason" class="form-control form-control-sm my-1" placeholder="Begründung" required minlength="5"><button class="btn btn-sm btn-outline-primary">Bestätigen</button></form>
                </details>
                <?php endif; ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody></table>
    <h4>Freigabeverlauf</h4>
    <?php $refs = $jbDb->all('SELECT * FROM ' . Schema::REFERENCE . ' ORDER BY id DESC LIMIT 200'); ?>
    <table class="table table-sm"><thead><tr><th>Bereich</th><th>Version</th><th>Status</th><th>Bestätigt von</th><th>Am</th><th>Dateien</th><th>Begründung</th></tr></thead><tbody>
    <?php foreach ($refs as $r): ?><tr><td><?= jb_h((string)$r['scope']) ?></td><td><?= jb_h((string)$r['version']) ?></td><td><?= jb_h((string)$r['status']) ?></td><td><?= jb_h((string)$r['approved_by']) ?></td><td><?= jb_h(T::de((string)$r['approved_at'])) ?></td><td><?= (int)$r['file_count'] ?></td><td class="small"><?= jb_h((string)$r['reason']) ?></td></tr><?php endforeach; ?>
    <?php if (!$refs): ?><tr><td colspan="7" class="text-muted">Noch keine Referenz bestätigt.</td></tr><?php endif; ?>
    </tbody></table>
<?php endif; ?>

<?php elseif ($jbTab === 'jobs'): ?>
<p class="small">Erwartete Übertragungen (z. B. JTL-Wawi-Abgleich). Abrufe innerhalb von Zeitfenster und Höchstmenge lösen keinen Verdachtsfall aus; Überschreitungen werden erneut gemeldet.</p>
<?php $jobs = $jbDb->all('SELECT * FROM ' . Schema::JOB . ' ORDER BY id'); ?>
<table class="table table-sm"><thead><tr><th>Name</th><th>Quelle</th><th>Umfang</th><th>Tage</th><th>Zeit</th><th>Max. Datensätze / Fenster</th><th>Aktiv</th><th></th></tr></thead><tbody>
<?php foreach ($jobs as $j): ?><tr>
    <td><?= jb_h((string)$j['name']) ?><div class="small text-muted"><?= jb_h((string)$j['created_by']) ?>, <?= jb_h(T::de((string)$j['created_at'])) ?></div></td>
    <td><?= jb_h(ExpectedJobs::SOURCES[(string)$j['source']] ?? (string)$j['source']) ?></td><td><?= jb_h(ExpectedJobs::SCOPES[(string)$j['scope']] ?? '') ?></td>
    <td><?= jb_h(jb_days((string)$j['weekdays'])) ?></td><td><?= jb_h($j['time_from'] . '–' . $j['time_to']) ?></td>
    <td><?= (int)$j['max_volume'] ?> / <?= (int)$j['window_minutes'] ?> Min.</td><td><?= (int)$j['active'] === 1 ? 'ja' : 'nein' ?></td>
    <td><?php if ($jbAccess->canConfirm()): ?><form method="post"><?= Form::getTokenInput() ?><input type="hidden" name="jbAction" value="job_toggle"><input type="hidden" name="id" value="<?= (int)$j['id'] ?>"><button class="btn btn-link btn-sm p-0"><?= (int)$j['active'] === 1 ? 'Deaktivieren' : 'Aktivieren' ?></button></form><?php endif; ?></td>
</tr><?php endforeach; ?>
<?php if (!$jobs): ?><tr><td colspan="8" class="text-muted">Noch keine erwarteten Jobs – jeder Massenabruf außerhalb der Arbeitszeit wird gemeldet.</td></tr><?php endif; ?>
</tbody></table>
<?php if ($jbAccess->canConfirm()): ?>
<h4>Neuer erwarteter Job</h4>
<form method="post" class="form-row align-items-end"><?= Form::getTokenInput() ?><input type="hidden" name="jbAction" value="job_add">
    <div class="col-md-3 mb-2"><label>Name</label><input name="name" class="form-control" required maxlength="128" placeholder="JTL-Wawi Abgleich"></div>
    <div class="col-md-2 mb-2"><label>Quelle</label><select name="source" class="form-control"><?php foreach (ExpectedJobs::SOURCES as $k => $l): ?><option value="<?= jb_h($k) ?>"><?= jb_h($l) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2 mb-2"><label>Umfang</label><select name="scope" class="form-control"><?php foreach (ExpectedJobs::SCOPES as $k => $l): ?><option value="<?= jb_h($k) ?>"><?= jb_h($l) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-1 mb-2"><label>Tage (1=Mo)</label><input name="weekdays" class="form-control" value="12345" maxlength="7"></div>
    <div class="col-md-1 mb-2"><label>Von</label><input name="time_from" class="form-control" value="06:00" maxlength="5"></div>
    <div class="col-md-1 mb-2"><label>Bis</label><input name="time_to" class="form-control" value="22:00" maxlength="5"></div>
    <div class="col-md-1 mb-2"><label>Max.</label><input name="max_volume" type="number" min="1" class="form-control" value="200"></div>
    <div class="col-md-1 mb-2"><label>Fenster (Min.)</label><input name="window_minutes" type="number" min="5" class="form-control" value="60"></div>
    <div class="col-12 mb-2"><button class="btn btn-primary">Speichern</button></div>
</form>
<?php endif; ?>

<?php elseif ($jbTab === 'quellen'): ?>
<?php $src = $jbDb->all('SELECT * FROM ' . Schema::SOURCE . ' ORDER BY source'); ?>
<table class="table table-sm"><thead><tr><th>Quelle</th><th>Status</th><th>Abdeckung von</th><th>bis</th><th>Letzter Erfolg</th><th>Hinweis</th></tr></thead><tbody>
<?php foreach ($src as $s): ?><tr>
    <td><?= jb_h((string)$s['label']) ?></td><td><?= jb_source_state((string)$s['status']) ?></td>
    <td><?= $s['coverage_from'] ? jb_h(T::de((string)$s['coverage_from'])) : '<span class="text-danger">Keine Daten für diesen Zeitraum</span>' ?></td>
    <td><?= jb_h(T::de((string)$s['coverage_to'])) ?></td><td><?= jb_h(T::de((string)$s['last_ok'])) ?></td><td class="small"><?= jb_h((string)$s['note']) ?></td>
</tr><?php endforeach; ?>
<?php if (!$src): ?><tr><td colspan="6" class="text-muted">Noch keine Prüfung gelaufen.</td></tr><?php endif; ?>
</tbody></table>
<h4>Für JTL nicht sichtbar</h4>
<table class="table table-sm"><thead><tr><th>Ereignis</th><th>Benötigte Quelle (Hosting/Audit)</th></tr></thead><tbody>
<?php foreach (Collectors::INVISIBLE as $what => $need): ?><tr><td><?= jb_h($what) ?></td><td><?= jb_h($need) ?></td></tr><?php endforeach; ?>
</tbody></table>

<?php elseif ($jbTab === 'audit'): ?>
<?php $au = $jbDb->all('SELECT * FROM ' . Schema::AUDIT . ' ORDER BY id DESC LIMIT 300'); ?>
<table class="table table-sm"><thead><tr><th>Zeit</th><th>Benutzer</th><th>Aktion</th><th>Ziel</th><th>Details</th></tr></thead><tbody>
<?php foreach ($au as $a): ?><tr><td class="text-nowrap"><?= jb_h(T::de((string)$a['ts'])) ?></td><td><?= jb_h((string)$a['actor']) ?></td><td><?= jb_h((string)$a['action']) ?></td><td><?= jb_h((string)$a['target']) ?></td><td class="small"><?= jb_h((string)$a['detail']) ?></td></tr><?php endforeach; ?>
</tbody></table>

<?php elseif ($jbTab === 'einstellungen'): ?>
<?php $vals = $jbScanner->settings->all(); $can = $jbAccess->canConfirm(); ?>
<form method="post"><?= Form::getTokenInput() ?><input type="hidden" name="jbAction" value="settings_save">
<table class="table table-sm"><tbody>
<?php foreach (Settings::DEFS as $k => [$def, $label, $type]): ?><tr>
    <td><label for="jb-<?= jb_h($k) ?>"><?= jb_h($label) ?></label></td>
    <td style="width:320px"><?php if ($type === 'bool'): ?>
        <input type="checkbox" id="jb-<?= jb_h($k) ?>" name="set[<?= jb_h($k) ?>]" value="1"<?= $vals[$k] === '1' ? ' checked' : '' ?><?= $can ? '' : ' disabled' ?>>
    <?php else: ?>
        <input class="form-control form-control-sm" id="jb-<?= jb_h($k) ?>" name="set[<?= jb_h($k) ?>]" value="<?= jb_h($vals[$k]) ?>"<?= $can ? '' : ' disabled' ?>>
    <?php endif; ?></td>
</tr><?php endforeach; ?>
</tbody></table>
<?php if ($can): ?><button class="btn btn-primary">Speichern</button><?php else: ?><p class="text-muted">Nur Administratoren dürfen Einstellungen ändern.</p><?php endif; ?>
</form>
<p class="small text-muted mt-3">Datenschutz: gespeichert werden nur Admin-Login-Namen, IP-Adressen der Admin-Anmeldungen, Zeitpunkte, Zähler und Dateiprüfsummen – keine Passwörter, Tokens, Sitzungs-Cookies, Kunden-E-Mails, Adressen oder Bestellinhalte. Externe Abrufe: nur OSV.dev (Paketname + Version) und php.net (PHP-Zweig).</p>
<?php endif; ?>
</div>
