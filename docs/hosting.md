# Hazuri V1 auf Shared Hosting

## Installation

1. PHP 8.5 mit `mbstring`, `pdo` und `pdo_sqlite` bereitstellen; SQLite ≥ 3.35. CLI und Web-SAPI getrennt prüfen. PHP 8.6 ist noch nicht abgenommen.
2. In einer Build-Umgebung `composer validate`, `composer install --no-dev --optimize-autoloader` und `composer check-platform-reqs --no-dev` ausführen. Die versionierte Lockdatei verwenden, nicht beim Deployment `composer update` ausführen.
3. Nur `public/` als Document Root verwenden. Auf Apache muss das Routing aus `public/.htaccess` greifen und der Authorization-Header bei PHP ankommen. HTTPS erzwingen. `storage/`, `var/`, `config/` und `vendor/` dürfen nicht öffentlich erreichbar sein. Fehler nicht im Browser anzeigen; Logs dürfen weder Bearer-Header noch URI-Inhalte enthalten.
4. Eine **private Registry** außerhalb von `public/` einrichten. V1 verwendet standardmäßig `<Projektpfad>/storage/credentials/registry.json`. Nur wenn die Datei woanders liegen soll, `collection_registry_path` in `config/config.php` auf den abweichenden **absoluten** Pfad setzen. Die folgenden Befehle aus dem Projektverzeichnis ausführen:

   ```sh
   umask 077
   mkdir -p "$PWD/storage/credentials"
   registry="$PWD/storage/credentials/registry.json"
   /pfad/zu/php bin/collection-credentials.php init "$registry"
   /pfad/zu/php bin/collection-credentials.php issue "$registry" alice
   ```

   `issue` gibt Sammlungs-ID, Verwaltungs-ID und einmalig den Klartext-Token aus. Für diese Sammlungs-ID unter `storage_dir` das Verzeichnis `collection-<ID>` mit `0700` anlegen. Die CLI erstellt die Registry-Datei mit `0600`; Web-PHP muss sie trotzdem lesen können. Auf Hostinger die Eigentümerschaft und die Benutzeridentität von Web-PHP und Cron prüfen, statt die Rechte zu öffnen. Beide verwenden dieselbe Konfiguration und denselben Speicher. Die Web-API legt nur die Inbox in der vorhandenen Sammlung an; der CLI-Import erstellt die SQLite-Datenbank. Keine echten Tokens in Shell-Historie, Logs oder URLs übernehmen. Keine Migration für Neuinstallationen.
5. Den PHP-CLI-Pfad des Hosters verwenden, beispielsweise `* * * * * /pfad/zu/php /pfad/zu/hazuri/bin/import.php`. Exit 75 bedeutet, dass bereits ein Import läuft; Exit 1 bedeutet einen Fehler. Die JSON-Statistik und Fehler überwachen. Nach einer Änderung am PHP-DI-Cache nur mit frischem Cache starten.

## Grenzen des Inbox-Imports

`bin/import.php` liest ausschließlich die konfigurierte lokale Inbox und ruft die eingereichten URLs nicht ab. Der Scan und die Wiederaufnahme akzeptieren nur reguläre Dateien mit genau einem Verzeichniseintrag. Links und Sonderdateien werden nicht als Inbox-Einträge verarbeitet. Beim Restore Inbox-Dateien als eigenständige Dateien wiederherstellen, nicht als Hardlinks.

Die Dateiprüfungen ersetzen keine Rechtevergabe: `storage_dir` und die zugehörigen Verzeichnisse müssen unter Kontrolle der Installation stehen und dürfen für fremde lokale Benutzer nicht beschreibbar sein. `.import.lock` serialisiert die Importläufe, schützt aber nicht vor beliebigen Änderungen am Dateisystem.

## Backup und Wiederherstellung

1. Annahme, Cron und Registry-Verwaltung anhalten; laufende Requests und Importe beenden. Sammlungsverzeichnisse, alle Inbox-Zustände (auch `.done` für die Duplikatprüfung), Konfiguration und den Git-/Lockfile-Stand sichern. Die Registry separat mit privaten Rechten sichern, auch wenn sie außerhalb von `storage_dir` liegt. Keine Tokens ins Abnahmeprotokoll übernehmen.
2. Pro Sammlung mit SQLite-Datenbank einen konsistenten Datenbankstand erzeugen, etwa per SQLite `.backup` oder `VACUUM INTO` in eine neue Zieldatei. Im Backup nur diese konsistente DB verwenden, nicht mit alten `-wal`- oder `-shm`-Dateien kombinieren. Die laufende Hauptdatei allein zu kopieren genügt im WAL-Modus nicht.
3. Zuerst getrennt und nicht öffentlich wiederherstellen. Verzeichnisnamen und Berechtigungen beibehalten; `storage_dir` und `collection_registry_path` der Testinstallation auf die wiederhergestellten Kopien setzen. `PRAGMA integrity_check` auf den wiederhergestellten DBs ausführen und Suche, Duplikaterkennung und Wiederanlauf prüfen. Ein älterer Registry-Stand kann Widerrufe rückgängig machen: Vor Wiederfreigabe mit dem letzten bekannten Stand abgleichen. Quarantäne nicht automatisch zurücksetzen.
4. Erst danach im Wartungsfenster den Speicher umschalten. Den vorherigen Stand sicher aufbewahren. Einen echten Restore auf dem Zielhosting vor der Freigabe prüfen.

## Lokale Browserabnahme

Für die lokale Abnahme zuerst in einer separaten Testinstallation eine Registry und eine Sammlung nach [Schritt 4 der Installation](#installation) einrichten. Dann aus dem Projektverzeichnis mit PHP 8.5 und installierten Composer-Abhängigkeiten starten:

```sh
php -S 127.0.0.1:8080 -t public bin/dev-router.php
```

Dann `http://127.0.0.1:8080/` öffnen. Nur lokal und mit einer separaten Testinstallation samt Testkonto arbeiten. Für die Abnahme 26 unterschiedliche URIs über die Annahme-API einreichen und `php bin/import.php` ausführen. In der Oberfläche ohne Suchbegriff prüfen: 25 Einträge auf Seite 1, ein Eintrag auf Seite 2, danach zurück zu Seite 1. Mit einem falschen Token, einem Suchbegriff ohne Treffer und **Eingaben leeren** auch die Fehler- und Leerzustände prüfen. Bei 320 px und auf dem Desktop per Tastatur navigieren und auf sichtbaren Fokus und umbrechende lange URIs achten.

Optional prüft ein HTTP-Smoke-Test den lokalen Server, HTML, CSS, JavaScript-Datei und Authorization-Header über Loopback (kein Browser erforderlich):

```sh
HAZURI_HTTP_SMOKE=1 vendor/bin/phpunit --filter testLocalHttpRouterServesCollectionAssetsAndAuthenticatedApi
```

Der Test startet und beendet seinen eigenen Server mit temporärem Speicher. Ohne Opt-in wird er übersprungen; er prüft weder JavaScript-Ausführung noch Layout oder Tastaturbedienung.

Die GitHub-Action **V1 acceptance** führt den HTTP-Smoke-Test und anschließend einen Chromium-Test bei 320 und 1280 px aus. Der Browsertest deckt Anmeldung mit falschem Token, leere Sammlung, Suche ohne Treffer, Pagination, Fokus und das Leeren der Eingaben ab. Er läuft gegen einen lokalen Entwicklungsserver mit Testdaten. Die Abnahme auf dem Zielhosting und manuelle Prüfungen, etwa mit einem Screenreader, ersetzt er nicht.

Der lokale Router ersetzt weder Apache noch die Prüfung von HTTPS, Header-Weitergabe und Cron auf dem Zielhosting. Den PHP-Entwicklungsserver nicht öffentlich betreiben.

## Manuelle Abnahme vor Freigabe

Die Abnahme startet nicht automatisch. Kein Deployment, keine Cron-Aktivierung und kein Umschalten des Produktivspeichers durch CI. Führe die Schritte selbst in einer getrennten Testinstallation auf dem Zielhost aus, mit eigenem Speicher und Wegwerf-Token. Verwende ausschließlich erfundene Test-URIs.

1. **Stand festhalten:** Commit, PHP-Versionen für Web und CLI sowie SQLite-Version notieren. Cron zunächst ausgeschaltet lassen. Zertifikat und HTTPS prüfen. Mit harmlosen Testdateien sicherstellen, dass private Projektverzeichnisse nicht öffentlich erreichbar sind. Einen echten Token nie über HTTP senden.
2. **Annahme prüfen:** Über HTTPS eine neue Test-URI per `POST /users/{username}/urls` einreichen. Erwartet: `201` beim ersten Mal, `409` bei Wiederholung und `401` mit falschem Token. Die Sammlung zeigt den neuen Eintrag vor dem Import noch nicht. Tokens nur im Bearer-Header übergeben, nicht in der URL oder im Abnahmeprotokoll.
3. **Import manuell starten:** Mit der PHP-CLI des Hosters im Testprojekt `php bin/import.php` ausführen. Für einen einzigen neuen Eintrag: Exit 0, `imported: 1`, `failed: 0`. Zweiter Lauf: `imported: 0`. In der Sammlung den exakten URI-Text und die Suche prüfen. Einen separaten Test-Cron ausdrücklich einschalten, einen weiteren Testeintrag einreichen, dessen Import prüfen und den Testjob danach wieder deaktivieren. Kein öffentliches `/import`.
4. **Tokenwechsel und Trennung prüfen:** Mit `php bin/collection-credentials.php issue "$registry" alice COLLECTION_ID` ein zweites Token B für dieselbe ID ausstellen. B findet den mit A eingereichten URI und erhält bei Wiederholung `409`. A anhand seiner Verwaltungs-ID mit `php bin/collection-credentials.php revoke "$registry" alice COLLECTION_ID TOKEN_ID` widerrufen. Neue Anfragen mit A liefern bei Annahme und Suche `401`; B funktioniert weiter. Ein Token für eine zweite, separat provisionierte Sammlung sieht den Eintrag nicht. Nur in der Testinstallation die Registry kurz aus dem konfigurierten Pfad nehmen und wiederherstellen: Mit B liefert die API währenddessen `503` statt eines Rückfalls auf alte Zugangsdaten.
5. **Restore üben:** Nach dem Widerruf einen weiteren Eintrag mit B annehmen, aber noch nicht importieren. Annahme, Cron und Registry-Verwaltung anhalten und nach [Backup und Wiederherstellung](#backup-und-wiederherstellung) in einen anderen privaten Speicher wiederherstellen. `PRAGMA integrity_check` muss `ok` liefern. B findet die bisherigen URIs, A bleibt widerrufen, Wiederholungen liefern `409`, und der wartende Eintrag wird genau einmal importiert. Keinen Produktivspeicher überschreiben.
6. **Entscheidung dokumentieren:** Commit, geprüfte Schritte, Datum und Ergebnis festhalten, ohne Tokens oder vertrauliche Links zu notieren. Den vorgesehenen Release-Commit mit dem grünen CI-Lauf abgleichen. Bei einem Fehler nicht freigeben. Die produktive Inbetriebnahme bleibt eine separate manuelle Entscheidung.

Für die Browserprüfung bei 320 px und auf dem Desktop zusätzlich Tastaturnavigation, sichtbaren Fokus, Leer- und Fehlerzustände und bei mindestens 26 Einträgen die Vor- und Rücknavigation prüfen. Lange URIs müssen umbrechen; Ergebnisse bleiben Text.
