# Hazuri V1 auf Shared Hosting

## Installation

1. PHP 8.5 mit `mbstring`, `pdo` und `pdo_sqlite` bereitstellen; SQLite ≥ 3.35. CLI und Web-SAPI getrennt prüfen. PHP 8.6 ist noch nicht abgenommen.
2. In einer Build-Umgebung `composer validate`, `composer install --no-dev --optimize-autoloader` und `composer check-platform-reqs --no-dev` ausführen. Die versionierte Lockdatei verwenden, nicht beim Deployment `composer update` ausführen.
3. Nur `public/` als Document Root verwenden. Auf Apache muss das Routing aus `public/.htaccess` greifen und der Authorization-Header bei PHP ankommen. HTTPS erzwingen. `storage/`, `var/`, `config/` und `vendor/` dürfen nicht öffentlich erreichbar sein. Fehler nicht im Browser anzeigen; Logs dürfen weder Bearer-Header noch URI-Inhalte enthalten.
4. Speicher und Benutzerverzeichnis gemäß [Entwicklungsdokumentation](development.md) mit restriktiven Rechten anlegen. Web-PHP und Cron müssen auf denselben Speicher zugreifen können. Einen zufälligen, ausreichend langen API-Token verwenden; keine echten Tokens in Shell-Historie, Logs oder URLs.
5. Den PHP-CLI-Pfad des Hosters verwenden, beispielsweise `* * * * * /pfad/zu/php /pfad/zu/hazuri/bin/import.php`. Exit 75 bedeutet, dass bereits ein Import läuft; Exit 1 bedeutet einen Fehler. Die JSON-Statistik und Fehler überwachen. Nach einer Änderung am PHP-DI-Cache nur mit frischem Cache starten.

## Backup und Wiederherstellung

1. Annahme und Cron anhalten und laufende Requests sowie Import vollständig beenden. Den gesamten privaten Speicher einschließlich der Benutzerverzeichnisse und aller Inbox-Zustände sichern. `.done` gehört zum Backup, weil die Duplikatprüfung dateibasiert ist. Auch Konfiguration und den verwendeten Git-/Lockfile-Stand sichern; konfigurierte Speicherpfade beachten.
2. Pro Sammlung mit SQLite-Datenbank einen konsistenten Datenbankstand erzeugen, etwa per SQLite `.backup` oder `VACUUM INTO` in eine neue Zieldatei. Im Backup nur diese konsistente DB verwenden, nicht mit alten `-wal`- oder `-shm`-Dateien kombinieren. Die laufende Hauptdatei allein zu kopieren genügt im WAL-Modus nicht.
3. Zuerst getrennt und nicht öffentlich wiederherstellen. Verzeichnisnamen und Berechtigungen beibehalten, `PRAGMA integrity_check` auf den wiederhergestellten DBs ausführen und kontrollieren, dass bekannte URIs auffindbar sind, Duplikate abgewiesen werden und ausstehende Einträge importierbar bleiben. Quarantäne nicht automatisch zurücksetzen.
4. Erst danach im Wartungsfenster den Speicher umschalten. Den vorherigen Stand sicher aufbewahren. Einen echten Restore auf dem Zielhosting vor der Freigabe prüfen.

## Lokale Browserabnahme

Aus dem Projektverzeichnis mit PHP 8.5 und installierten Composer-Abhängigkeiten starten:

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
3. **Import manuell starten:** Mit der PHP-CLI des Hosters im Testprojekt `php bin/import.php` ausführen. Für einen einzigen neuen Eintrag: Exit 0, `imported: 1`, `failed: 0`. Zweiter Lauf: `imported: 0`. In der Sammlung den exakten URI-Text und die Suche prüfen. Falls Cron Teil des Betriebs sein soll, einen separaten Test-Cron ausdrücklich selbst einschalten, einen weiteren Testeintrag einreichen, dessen Import prüfen und den Testjob danach wieder deaktivieren. Kein öffentliches `/import`.
4. **Restore üben:** Einen weiteren Eintrag annehmen, aber noch nicht importieren. Annahme und Import für das Backup anhalten und nach dem Abschnitt [Backup und Wiederherstellung](#backup-und-wiederherstellung) in einen anderen privaten Speicher wiederherstellen. `PRAGMA integrity_check` muss `ok` liefern. Importierte URIs müssen auffindbar bleiben, Wiederholungen `409` liefern und der wartende Eintrag muss nach dem Restore genau einmal importiert werden. Keinen Produktivspeicher überschreiben.
5. **Entscheidung dokumentieren:** Commit, geprüfte Schritte, Datum und Ergebnis festhalten, ohne Tokens oder vertrauliche Links zu notieren. Den vorgesehenen Release-Commit mit dem grünen CI-Lauf abgleichen. Bei einem Fehler nicht freigeben. Die produktive Inbetriebnahme bleibt eine separate manuelle Entscheidung.

Für die Browserprüfung bei 320 px und auf dem Desktop zusätzlich Tastaturnavigation, sichtbaren Fokus, Leer- und Fehlerzustände und bei mindestens 26 Einträgen die Vor- und Rücknavigation prüfen. Lange URIs müssen umbrechen; Ergebnisse bleiben Text.
