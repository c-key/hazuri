# Hazuri – Entwicklung

[V1-Entscheidungen und Ausbauplan](v1.md) · [Archivkonzept](archive.md)

Minimale PHP-Anwendung (Ziel: PHP 8.5.x und 8.6.x, [Portierungsstand](runtime.md)) strukturiert nach **KISS**, **Domain Driven
Design** und **Ports & Adapters (Hexagonal)**. Die HTTP-Schicht ist konsequent
**PSR-7** (HTTP-Messages) und **PSR-15** (Server-Request-Handler/Middleware);
Routing via [`league/route`](https://route.thephpleague.com/), PSR-7/PSR-17-Impl
via [`nyholm/psr7`](https://github.com/Nyholm/psr7), Dependency Injection via
[`php-di/php-di`](https://php-di.org/), Logging (PSR-3) via
[`monolog/monolog`](https://github.com/Seldaek/monolog). Composer wird sowohl für
Runtime-Dependencies als auch für die Dev-Abhängigkeit (PHPUnit) verwendet.

Die Anwendung bietet zwei Anwendungsfälle:

1. **URL speichern** – ein authentifizierter API-Aufruf nimmt eine URL entgegen
   und legt sie als Datei ab (Dateiname = `sha256(url)`). Bereits vorhandene URLs
   werden mit HTTP **409 Already exists** quittiert.
2. **Import** – ein CLI-Aufruf überträgt ausstehende URI-Dateien in die SQLite-Datenbank der jeweiligen Sammlung und liefert eine Import-Statistik zurück.

## Architektur

```
src/
├── Bootstrap.php                # Composition Root: baut den PHP-DI-Container, startet HttpKernel
├── Config/
│   └── AppConfig.php            # Immutables Value Object: alle Konfig-/Pfad-Ableitungen
├── Domain/                      # Kern (kein I/O, keine Frameworks)
│   ├── Model/Username.php        # Value Object (Unicode, 1–64, keine Pfad-/Steuerzeichen), hash()
│   ├── Model/ApiToken.php        # Value Object (1–512, keine Steuerzeichen), sha256-Hash
│   ├── Model/Url.php             # Value Object (FILTER_VALIDATE_URL, ≤2048), hash()
│   ├── Port/UrlRepository.php    # Port: dateibasierte URL-Quelle
│   ├── Port/UrlStore.php         # Port: DB-Ziel (SQLite/Turso)
│   └── Port/UserRepository.php   # Port: User-/Token-Lookup
├── Application/
│   ├── SaveUrlService.php        # Use Case: URL speichern (exists -> save)
│   ├── ImportUrlsService.php     # Use Case: Dateien -> UrlStore (zweiphasiger Rename-Handshake)
│   ├── UrlFileCollector.php      # Lazy Iterator über alle zu importierenden URL-Dateien
│   ├── UrlFile.php               # DTO: userHash, tokenHash, path
│   └── ImportStats.php           # Mutable VO: imported/skipped/failed/users/max_execution_time
└── Infrastructure/               # Adapter
    ├── Http/HttpKernel.php                    # Request erzeugen -> dispatchen -> emittieren
    ├── Http/ResponseSender.php                # SAPI-Emitter (Status/Header/Body)
    ├── Http/Action/SaveUrlAction.php          # PSR-15 RequestHandler (POST /users/{username}/urls)
    ├── Http/Action/ImportUrlsAction.php       # Altadapter: immer 404, nicht registriert
    ├── Http/Middleware/ApiTokenAuthMiddleware.php  # PSR-15 Bearer-Auth-Middleware
    ├── Persistence/FileSystemUrlRepository.php     # UrlRepository-Adapter (Dateien)
    ├── Persistence/FileUserRepository.php          # UserRepository-Adapter (Verzeichnisschema)
    ├── Persistence/SqliteUrlStore.php              # UrlStore-Adapter (PDO/SQLite, pro User eine DB)
    ├── Persistence/SqliteSchemaInitializer.php     # DDL (Tabellen/Indizes/Pragmas), idempotent
    ├── Persistence/UrlProcessor.php                # Zerlegt URL in scheme/subdomain/domain/tld/path
    └── Security/ApiTokenAuthenticator.php          # Bearer-Token gegen UserRepository prüfen

config/
├── config.php                   # Konfigurationswerte (storage_dir, optional log_dir, …)
└── container.php                # PHP-DI Container-Definitionen (Composition Root)

public/
├── index.php                    # Front-Controller (startet Bootstrap)
├── .htaccess                    # Rewrite auf index.php (Front-Controller-Pattern)
└── install.php                  # Deployment-Helfer: räumt Nicht-Produktiv-Dateien nach ToDelete/

storage/                         # Private Registry, Sammlungsverzeichnisse, SQLite und Logs
tests/                           # PHPUnit-Tests (klassisch + London-Style)
```

### Verzeichnisschema (`storage/`)

`AppConfig` leitet die Pfade aus `storage_dir` und der stabilen Sammlungs-ID ab:

```
storage/
├── credentials/registry.json   # private Zuordnung von Zugangsdaten zu Sammlungen
└── collection-<ID>/
    ├── urls/                    # eine Datei je URL, Dateiname = sha256(url)
    └── db.sqlite                # wird beim Import erzeugt
```

Der Name des `urls`-Unterordners (Default `urls`) und der DB-Dateiname
(Default `db.sqlite`) sind über `config/config.php` konfigurierbar.

## Ablauf & Composition Root

`public/index.php` instanziiert `App\Bootstrap` und ruft `run()`:

- `Bootstrap` baut über `DI\ContainerBuilder` den Container aus
  `config/container.php` (Autowiring aktiv). Im Prod-Modus
  (`APP_ENV=prod`) werden Kompilierung und Proxies nach `var/cache`
  geschrieben.
- Der Container liefert den `HttpKernel`, der den `ServerRequest` aus den
  Globals erzeugt (`nyholm/psr7-server`), über den `league/route`-Router
  dispatcht und die Response via `ResponseSender` an die PHP-SAPI ausgibt.
  Nicht gefundene Routen bzw. unerlaubte Methoden werden als JSON-Fehler
  (404/405) beantwortet.

## Sicherheit gegen Directory-Injection

- Der HTTP-Speicherpfad stammt aus der serverseitig aufgelösten `CollectionId` (32 Hexzeichen), nicht aus Benutzername oder Token. Der URL-Dateiname ist der SHA-256-Hash der URI.
- `Username` und `Url` validieren Eingaben vor der Verarbeitung. Speicher, Registry und ihre Elternverzeichnisse gehören unter vertrauenswürdige lokale Kontrolle und außerhalb des Webroots. Die Adapter lehnen Symlinks an den relevanten Speicherpfaden ab.
- Der API-Token-Vergleich erfolgt timing-safe via `hash_equals()`.

## Benutzer & API-Tokens

Benutzer und Tokens werden in V1 mit `bin/collection-credentials.php` verwaltet. Die ausgelieferte Konfiguration erwartet `storage/credentials/registry.json`. Nach dem Ausstellen des ersten Tokens für eine Sammlung das Verzeichnis `storage/collection-<ID>` privat anlegen; weitere Tokens für diese ID nutzen denselben Speicher. Siehe [Einrichtung](hosting.md#installation) und [Tokenverwaltung](tokenwechsel-entwurf.md#bedienung). Die alten Hash-Verzeichnisse beschreiben nur den früheren Modus, nicht eine V1-Installation.

## HTTP-Stack (PSR-7 / PSR-15 / PSR-17)

- **PSR-7** (`psr/http-message`): unveränderliche HTTP-Nachrichten-Objekte.
- **PSR-15** (`psr/http-server-handler`, `psr/http-server-middleware`):
  `RequestHandlerInterface` und `MiddlewareInterface`.
- **`league/route`** (^6.2): PSR-15-konformer Router. Routenparameter werden
  als Request-Attribute gesetzt; Middlewares werden pro Route verdrahtet.
- **`nyholm/psr7`** (^1.8) + **`nyholm/psr7-server`** (^1.1): schlanke
  PSR-7/PSR-17-Implementation; `ServerRequestCreator::fromGlobals()` baut den
  initialen `ServerRequest`.
- **`php-di/php-di`** (^7.1): Autowiring-Container als Composition Root.

`CollectionAuthMiddleware` liest den Bearer-Token, löst ihn zusammen mit dem Benutzernamen über die Registry in einen `CollectionContext` auf und gibt nur diesen Kontext an Annahme und Suche weiter. Der Authorization-Header wird dabei aus dem weitergereichten Request entfernt. Ein konfiguriertes, aber nicht lesbares Register führt zu `503`, nicht zum alten Authentifizierungspfad.

## Persistenz (SQLite / Turso-kompatibel)

Beim CLI-Import schreibt `SqliteUrlStore` in `collection-<ID>/db.sqlite`. `SqliteSchemaInitializer` legt das Schema idempotent an. `urls` enthält den eindeutigen URL-Hash, `uris` den Originalwert und seine Projektion. `collection_urls` verknüpft `collection_id` und `url_id`; dieselbe ID begrenzt die Suche. Wiederholte Importe erzeugen keine zweite Zuordnung. `user_urls` gehört zum früheren Speicherlayout und wird für V1-Sammlungen nicht zur Suche verwendet.

## Starten

Vor dem Start eine private Test-Registry und Sammlung wie in der [Hosting-Anleitung](hosting.md#installation) einrichten.

```sh
php -S 127.0.0.1:8123 -t public bin/dev-router.php
```

## Endpoints

### `POST /users/{username}/urls`

Speichert eine URL für den authentifizierten Benutzer.

Header:
- `Authorization: Bearer <API_TOKEN>`
- `Content-Type: application/json`

Body:
```json
{ "url": "https://example.com/foo" }
```

Antworten:

| Status | Bedeutung                              |
|-------:|----------------------------------------|
| 201    | Created – neu gespeichert              |
| 409    | Already exists – URL ist bereits da    |
| 400    | Invalid username / URL / JSON          |
| 401    | Unauthorized (Token fehlt/falsch)      |
| 404    | Route nicht gefunden                   |
| 405    | Method not allowed                     |

### Globaler Import (nur CLI/Cron, kein HTTP-Endpunkt)

```sh
php bin/import.php
# Beispiel für die Crontab, absolute Pfade an das Hosting anpassen:
*/5 * * * * /usr/bin/php /home/account/hazuri/bin/import.php
```

PHP CLI 8.5.x oder 8.6.x mit mbstring, PDO SQLite (SQLite ≥ 3.35) und Composer-Abhängigkeiten verwenden. `storage/` außerhalb des Webroots bereitstellen, mit Schreibrechten für den Cron-Benutzer. `flock` verhindert überlappende CLI-Läufe auf einem gemeinsamen sperrfähigen Dateisystem. Exit 0: kein gemeldeter Fehler (auch beim Erreichen des Zeitbudgets), 1: Fehler, 75: bereits aktiv. Weiches Budget von 20 Sekunden, ggf. kürzer durch PHP-Limit; geprüft zwischen Dateien, keine harte Laufzeitgarantie. Der nächste Cronlauf fährt fort. Nach Update kompilierten DI-Cache erneuern. Den bisherigen Installationshelfer nicht laufen lassen: er würde auch `bin/` verschieben.

Importiert ausstehende URI-Dateien aller provisionierten Sammlungen in deren SQLite-Datenbanken.

Ablauf pro Datei (zweiphasiger Rename-Handshake, idempotent & wiederaufnehmbar):

1. `<urlhash>` → `<urlhash>.processing` (als „in Arbeit“ markieren)
2. nach erfolgreichem Insert → `<urlhash>.done` (beim nächsten Lauf ignoriert)

Dateien mit `.done` werden übersprungen, `.processing`-Dateien ebenfalls;
verwaiste `.processing`-Dateien (mindestens 60 Sekunden seit Übernahme) werden für einen Folgelauf
wiederhergestellt. `max_execution_time` wird mit Sicherheitsmarge respektiert –
bei Erreichen bricht der Lauf sauber ab und ein erneuter Aufruf setzt fort.

CLI-Ausgabe (JSON auf stdout):
```json
{
  "imported": 3,
  "skipped": 1,
  "failed": 0,
  "users": 2,
  "max_execution_time": false
}
```

## Beispiele (curl)

```bash
# URL in der lokalen Testinstallation speichern; API_TOKEN ist der ausgestellte Testtoken.
curl -i -X POST http://127.0.0.1:8123/users/alice/urls \
  -H "Authorization: Bearer ${API_TOKEN:?Testtoken setzen}" \
  -H "Content-Type: application/json" \
  -d '{"url":"https://example.com/foo"}'

# Import nur per CLI
php bin/import.php
```

## Logging (PSR-3)

Die Anwendung schreibt strukturierte Logs über die PSR-3-Schnittstelle.
Als Implementierung ist **Monolog 3** eingebunden; in `config/container.php`
wird ein `RotatingFileHandler` verdrahtet, der nach
`storage/logs/app-YYYY-MM-DD.log` schreibt (7 Tage Retention). Kann das
Log-Verzeichnis nicht angelegt werden, fällt das Wiring transparent auf einen
`Psr\Log\NullLogger` zurück.

Geloggt wird in den Infrastruktur-Adaptern (`FileSystemUrlRepository`,
`SqliteUrlStore`) sowie im Import (`ImportUrlsService`, `UrlFileCollector`):

- `info`  – Storage-/Log-Verzeichnis neu angelegt, URL gespeichert, Import
  abgeschlossen, verwaiste `.processing`-Datei wiederhergestellt.
- `warning` – Path-Traversal-Verdacht, Datei kann nicht als processing/done
  markiert werden, ungültige URL in Datei.
- `error` – `mkdir`/`realpath`-Fehler, `file_put_contents` scheitert,
  SQLite-DB kann nicht geöffnet werden.

Domain- und Application-Kern (`Username`, `Url`, `SaveUrlService`) bleiben
bewusst log-frei, um den Kern frei von I/O zu halten.

## Deployment – ehemaliger Installationshelfer

Der frühere `public/install.php` sollte einen vollständig hochgeladenen Projektbaum einmalig verkleinern. Er behielt `public/` (nur Front Controller und Rewrite-Regeln), `src/`, `config/`, `storage/`, `vendor/` und `composer.json`. Andere Dateien inklusive des Helfers verschob er nach `ToDelete/` zur manuellen Kontrolle und Löschung. Das konnte auch CLI-Jobs, Git-Metadaten und Lockdateien betreffen. Die Aufräumfunktion wurde entfernt.

Später stattdessen ein Release in einem separaten Zielverzeichnis erzeugen, einschließlich `bin/`, Migrationen und Produktionsabhängigkeiten. Nur `public/` ausliefern, `storage/` unabhängig erhalten. Kein über HTTP startbarer Datei-Umbau.

## PHP-Qualitätschecks

Nach `composer install` im Projektordner ausführen:

| Befehl | Prüfung |
| --- | --- |
| `composer quality:audit` | Prüft die gesperrten Composer-Abhängigkeiten gegen bekannte Advisories; benötigt Zugriff auf die Advisory-Quellen. |
| `composer quality:phpstan` | Statische Typanalyse auf Stufe 5, einschließlich PHPDoc-Generics. |
| `composer quality:phpmd` | Meldet große Methoden und Klassen sowie hohe zyklomatische Komplexität. |
| `composer quality:taint` | Psalm verfolgt erkannte Eingabedaten bis zu sicherheitsrelevanten Ausgaben oder Operationen. |

Die Code-Checks analysieren `src/`, `public/`, `bin/` und `config/`. Die
PHPMD-Startwerte sind **50 Zeilen pro Methode**, **300 Zeilen pro Klasse**
(Leerzeilen werden nicht mitgezählt) und **zyklomatische Komplexität 10**.
Das sind Prüfschwellen für die Durchsicht, keine pauschalen Refactoring-Vorgaben.

Zuerst den Ist-Stand erheben und die Befunde sichten, insbesondere die Abdeckung
von PSR-7-Eingaben und Importpfaden in der Taint-Analyse. Ein Lauf ohne Meldungen
ersetzt keine Berechtigungs- und Regressionstests. Erst nach Sichtung der
Befunde entscheiden, welche neuen Verstöße CI blockieren soll.

Der separate GitHub-Actions-Workflow **PHP quality baseline** führt diese vier
Checks aus und zeigt ihre Ergebnisse in der Job-Zusammenfassung. Ein Fehler
bei Composer Audit, PHPStan, Setup oder Installation lässt den Job fehlschlagen.
PHPMD und Psalm bleiben informativ. Nach erfolgreicher Installation werden
alle vier Checks auch dann ausgeführt, wenn ein vorheriger Check fehlschlägt.
Ein fehlgeschlagener Check kann auf einen Befund oder einen Werkzeugfehler
hindeuten – maßgeblich ist das jeweilige Log. Ob der Job auch das Mergen
blockiert, hängt von den GitHub-Branchregeln ab. Die [Acceptance-CI](runtime.md#automatische-kompatibilitätsprüfung)
prüft beide PHP-Versionen separat.

Deptrac, Infection und PHP_CodeSniffer sind als Entwicklungsabhängigkeiten
installierbar, aber noch nicht Teil dieses Workflows. Das Composer-Plugin
`infection/extension-installer` bleibt deaktiviert; zusätzliche Infection-
Erweiterungen werden nicht automatisch registriert.

Der manuelle GitHub-Actions-Workflow **PHP architecture and mutation trial**
führt Deptrac und Infection auf `feature/v1` aus, wenn dieser Branch beim
Start ausgewählt wird. Beide Ergebnisse sind informativ. Maßgeblich sind die
Schritt-Logs und, für Infection, das Artefakt `mutation-reports`. Alternativ
lokal nach `composer install` mit Xdebug ausführen:

```sh
vendor/bin/deptrac analyse --no-progress --report-uncovered
mkdir -p build/infection
XDEBUG_MODE=coverage vendor/bin/infection --threads=2 --no-progress
```

### Befunde priorisieren

Die [Quality Baseline für `ad01385`](https://github.com/c-key/hazuri/actions/runs/52864645775)
ist grün für Composer Audit und PHPStan. PHPMD und Psalm lieferten weiterhin
Befunde (beide Exit-Code 2); sie sind nicht blockierend. Die
[Acceptance-CI desselben Stands](https://github.com/c-key/hazuri/actions/runs/52864645694)
meldet 86,27 % Zeilenabdeckung (1.188 von 1.377). Das ist kein Messwert für spätere Commits.

1. **Ausgabegrenzen:** Der Routing-Kernel liefert JSON-Fehler, und die
   Suchantwort setzt `application/json` mit `json_encode`. `public/index.php`
   setzt `X-Content-Type-Options: nosniff`; die Sammlung rendert URI und Titel
   mit `textContent`. Das erklärt, warum eine Meldung am generischen
   `ResponseSender` allein keinen HTML-Befund belegt. Weitere Aufrufer und
   Headerwerte beim erneuten Psalm-Lauf einzeln prüfen; nicht im gemeinsamen
   Emitter pauschal escapen oder Meldungen unterdrücken.
2. **Datei- und Netzwerkgrenzen:** Bei Registry, Inbox und SQLite unterscheiden,
   welche Teile aus vertrauenswürdiger Konfiguration stammen und welche aus
   Eingaben abgeleitet werden. Abgleich mit Pfadvalidierung und vorhandenen
   Regressionstests; einen Taint-Befund erst danach einstufen. Timing-Warnungen
   im Registry-CLI getrennt von Vergleichen im HTTP-Authentifizierungspfad prüfen.
3. **Komplexität:** Archiv-Anfrage, Inbox-Scan, Payload-Validierung und
   Wayback-Transport sind in abgegrenzte Verantwortlichkeiten geteilt. Die
   PHPUnit-Suite prüft unter anderem die Bestätigungsmodi, Recovery und die
   64-KiB-Grenze des Transports ohne externe Anfragen. PHPMD auf dem neuen
   Stand erneut ausführen, bevor weitere Methoden allein wegen alter
   Messwerte umgebaut werden.

### Weitere Werkzeuge: Aufnahme und Prüfung

| Werkzeug | Nächster Schritt |
| --- | --- |
| Composer Require Checker | Der separate Workflow **Composer dependency checks** startet bei Pull Requests und installiert das Werkzeug getrennt von Hazuris Lockdatei. Installation und Scan werden informativ ausgewiesen. Beim Erstlauf Scanbereich und Meldungen prüfen, insbesondere die Einstiegspunkte in `public/`, `bin/` und `config/`. |
| Composer Unused | Im selben Workflow manuell mit `unused` starten. Treffer mit PHP-DI, Autowiring, Konfiguration und CLI-Einstiegspunkten abgleichen; nichts automatisch entfernen. |
| PHPCompatibility | Erst mit PHPCS 4 laden und die Regelabdeckung für PHP 8.5/8.6 prüfen. Ergänzt Laufzeittests, ersetzt sie nicht. |
| Dead Code Detector | In einem separaten Probelauf mit der vorhandenen PHPStan-Konfiguration testen. DI-Container, Routenregistrierung und CLI prüfen, bevor gemeldeter Code entfernt wird. |
| Rector | Nur für ein konkretes Refactoring zuerst im Dry-Run einsetzen. Diff und Auswirkungen auf Tests prüfen; kein Dauercheck. |
| `phpcs-security-audit` | Außerhalb des Projekts auf PHP 8.5 mit PHPCS 4 installieren und das Ruleset laden. Erst bei erfolgreichem Smoke-Test einen informativen Lauf über den Anwendungscode erwägen und Befunde mit Psalm Taint vergleichen. |

## Tests

Die Anwendung ist mit **PHPUnit 13** getestet (Composer-Dev-Dependency,
Konfiguration in `phpunit.xml`, Composer-Autoloader `vendor/autoload.php`).

### Installation

```powershell
composer install
```

### Ausführen

```powershell
# alle Tests
vendor\bin\phpunit

# oder via Composer-Script
composer test
```

### Code Coverage

Mit installiertem Xdebug und `xdebug.mode=coverage` (oder unter Linux/macOS
`XDEBUG_MODE=coverage`) den Coverage-Lauf starten:

```sh
XDEBUG_MODE=coverage composer test:coverage
```

PHPUnit zeigt die Zusammenfassung im Terminal an und schreibt den HTML-Bericht
nach `build/coverage/html/index.html` sowie Cobertura-XML nach
`build/coverage/cobertura.xml`. GitHub Actions lädt beide als Artefakt
`php-coverage` hoch. Der normale Aufruf `composer test` benötigt kein Xdebug.

Gemessen wird der PHP-Anwendungscode in `src/`, einschließlich nicht getesteter
Dateien; Tests, Bibliotheken und Einstiegsskripte außerhalb von `src/` zählen
nicht mit. Der HTTP-Smoke-Test und Chromium laufen weiterhin, ihre separaten
PHP-Prozesse fließen aber nicht in die PHPUnit-Messung ein. Zuerst wird der
Ist-Stand erhoben, ohne Mindestquote. Abdeckung zeigt ausgeführten Code, nicht
ob die Assertions fachlich ausreichend sind.

### Teststruktur

Die Tests liegen unter `tests/` und kombinieren bewusst zwei Stile:

- **Klassische Tests (Detroit / state-based)** – arbeiten mit echten
  Implementierungen und einem temporären `storage/`-Verzeichnis und prüfen das
  beobachtbare Endergebnis (Dateien, DB-Inhalt, Rückgabewerte).
  - `tests/BootstrapTest.php` – Container-Aufbau und Auflösung des `HttpKernel`.
  - `tests/Config/AppConfigTest.php` – Pfad-Ableitungen und Validierung.
  - `tests/Application/UrlFileCollectorTest.php` – Verzeichnis-Scan, Filterung
    (`.done`/`.processing`), Recovery verwaister Dateien.
  - `tests/Infrastructure/Persistence/FileUserRepositoryTest.php` – prüft das
    sha256-Verzeichnisschema (`<userhash>_<tokenhash>`).
  - `tests/Infrastructure/Security/ApiTokenAuthenticatorTest.php` – Bearer-Auth
    gegen ein echtes `FileUserRepository`.
  - `tests/Infrastructure/Http/Middleware/ApiTokenAuthMiddlewareTest.php` –
    PSR-15-Middleware: Pass-through mit gesetztem `apiToken`-Attribut, 401 bei
    fehlendem Header / falschem Token; der Handler wird im Fehlerfall **nie**
    aufgerufen.
  - `tests/Infrastructure/Http/Action/SaveUrlActionTest.php` – PSR-15-Handler:
    201 (Created), 409 (Already exists), 400 (Invalid URL/Username/JSON),
    401 (fehlendes `apiToken`-Attribut).
**Projektregel:** Bei neuen und geänderten Features projektweit beide Teststile berücksichtigen. Classic prüft beobachtbare Ergebnisse und Zustände. London prüft an Ports und Callbacks relevante Interaktionen, etwa dass bei ungültigen Daten kein Schreibzugriff erfolgt. Keine künstlichen Abhängigkeiten für reine Wertobjekte und keine doppelten Tests derselben Aussage. Tests mit echtem Dateisystem oder SQLite bleiben Integrationstests, auch wenn sie zusätzlich Interaktionen prüfen.

- **London-Style Tests (mockist / interaction-based)** – mocken die
  Hexagonal-Ports und verifizieren die Interaktionen.
  - `tests/Application/SaveUrlServiceLondonTest.php` – mockt `UrlRepository`;
    verifiziert u.a., dass `exists()` vor `save()` läuft und `save()` bei
    Duplikaten **nie** aufgerufen wird.
  - `tests/Infrastructure/Security/ApiTokenAuthenticatorLondonTest.php` – mockt
    `UserRepository`; verifiziert, dass das Repository bei fehlendem/ungültigem
    `Authorization`-Header oder leerem Username gar nicht erst befragt wird.

### Basistest vor der Runtime-Umstellung (kein Test der Zielversionen)

```
PHPUnit 10.5.63 (PHP 8.2.35)

OK (82 tests, 161 assertions)
```
