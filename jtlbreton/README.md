# JTLBreton Sicherheitsmonitor (JTL-Shop 5.6+)

Passiver Sicherheitsmonitor: erkennt Einbruchsverdacht im Admin-Bereich, prüft Versionen und riskante Einstellungen
und priorisiert Maßnahmen. Das Plugin greift nichts an, löscht nichts, patcht nichts und sperrt keine Konten.

## Installation

1. `jtlbreton.zip` im Backend unter *Plugins → Plugin-Manager → Upload* hochladen (oder Ordner nach `plugins/jtlbreton` kopieren).
2. Plugin installieren. Die Migration legt die Tabellen `xplugin_jtlbreton_*` an, ein stündlicher Cronjob `jtlbreton_scan` wird eingetragen.
3. *Plugins → JTLBreton → Sicherheitszentrale* öffnen, „Jetzt prüfen“ klicken.
4. Empfohlen: *Einstellungen → Sicherheit → „Adminloginversuche loggen?“* auf „in Datenbank“ stellen. Ohne diese Einstellung
   sind fehlgeschlagene Logins nicht sichtbar (Quelle wird als „deaktiviert“ angezeigt).
5. Erwartete Jobs (Wawi/ERP) im Reiter *Erwartete Jobs* mit Zeitfenster und maximalem Volumen hinterlegen.
6. Integritätsreferenzen für Plugins/Templates im Reiter *Integrität* nach Prüfung bewusst freigeben (der erste Scan wird nicht automatisch vertraut).

Berechtigung: Ansicht/Bearbeitung über `PLUGIN_DETAIL_VIEW_ALL` bzw. `PLUGIN_DETAIL_VIEW_JTLBRETON`; Status „Bestätigt“ nur
Administratoren (Gruppe 1) oder in den Einstellungen benannte Konten.

## Externe Quellen

Nur feste Endpunkte mit Timeout und Cache: `api.osv.dev` (Composer-Pakete), `www.php.net` (PHP-Releases). Abschaltbar in den
Einstellungen. Für JTL-Shop und Plugins gibt es keinen maschinenlesbaren Advisory-Feed → Ergebnis „Unbekannt“, bis
`data/advisories.json` gepflegt wird. Keine Shopdaten verlassen den Server.

## Tests

```
php tests/run.php                                  # 8 Szenarien + Unit-Tests (SQLite, synthetische Daten)
php tests/integration_readonly.php /pfad/zum/shop   # liest Shop-DB/Dateien nur lesend (READ ONLY-Transaktion)
```

## Verifikationsstand

- Szenarien und Unit-Tests: nur mit synthetischen Daten (SQLite) geprüft.
- Lokaler JTL-Shop 5.6.1 / PHP 8.2: alle Sammler-Abfragen auf echtem Schema lesend ausgeführt, Inventar und Dateiliste (12.926 Dateien) erfolgreich.
- Noch **nicht** geprüft: Installation über den Plugin-Manager, Cron-Lauf im Shop, Admin-Oberfläche im Browser, JTL 5.8.x.
