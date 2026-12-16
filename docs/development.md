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
2. **Import** – ein Aufruf überträgt alle bislang als Dateien gespeicherten URLs
   **aller** Benutzer in eine pro-User **SQLite**-Datenbank (Turso/libSQL-kompatibles
   Schema) und liefert eine Import-Statistik zurück.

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

storage/                         # Dateispeicher (User-/Token-Verzeichnisse, URLs, pro-User SQLite-DB, logs)
tests/                           # PHPUnit-Tests (klassisch + London-Style)
```

### Verzeichnisschema (`storage/`)

`AppConfig` ist die zentrale Quelle aller abgeleiteten Pfade. Pro Benutzer
existiert ein Verzeichnis `<sha256(username)>_<sha256(token)>`:

```
storage/
└── <userhash>_<tokenhash>/
    ├── urls/           # eine Datei je URL, Dateiname = sha256(url)
    └── db.sqlite       # pro-User SQLite-DB (wird beim Import erzeugt)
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

- `Username`, `ApiToken` und `Url` werden ausschließlich als Hex-`sha256`-Hash
  auf das Dateisystem abgebildet → keine Sonderzeichen, keine Pfad-Injection.
- `Username` verbietet zusätzlich Pfad-/Steuerzeichen (`/`, `\`, `\x00-\x1F`,
  `\x7F`) sowie `.`/`..`; `Url` wird via `filter_var(FILTER_VALIDATE_URL)`
  validiert (Länge ≤ 2048).
- `FileSystemUrlRepository` erzwingt per `realpath()`-Containment, dass der
  Userpfad innerhalb des konfigurierten `storage/`-Verzeichnisses liegt
  (Defense-in-Depth).
- Der API-Token-Vergleich erfolgt timing-safe via `hash_equals()`.

## Benutzer & API-Tokens

Benutzer und ihre Tokens werden **manuell** angelegt, indem unter `storage/`
ein Verzeichnis im Format `<sha256(username)>_<sha256(token)>` erstellt wird.
Es gibt **keine** `users.json` und **kein** CLI-Tool.

```powershell
# Beispiel: User "alice" mit Token "secret-test-token" anlegen
$u = (Get-FileHash -Algorithm SHA256 -InputStream ([IO.MemoryStream]::new([Text.Encoding]::UTF8.GetBytes("alice")))).Hash.ToLower()
$t = (Get-FileHash -Algorithm SHA256 -InputStream ([IO.MemoryStream]::new([Text.Encoding]::UTF8.GetBytes("secret-test-token")))).Hash.ToLower()
New-Item -ItemType Directory -Path "storage/${u}_${t}" | Out-Null
```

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

`SaveUrlAction` und `ImportUrlsAction` implementieren
`Psr\Http\Server\RequestHandlerInterface`. `ApiTokenAuthMiddleware` implementiert
`Psr\Http\Server\MiddlewareInterface`, prüft den Bearer-Token über den
`ApiTokenAuthenticator` und schreibt das authentifizierte `ApiToken` als
Request-Attribut `apiToken` für den nachgelagerten Handler.

## Persistenz (SQLite / Turso-kompatibel)

Beim Import überträgt `SqliteUrlStore` die URLs pro Benutzer in eine eigene
SQLite-Datei (`<userhash>_<tokenhash>/db.sqlite`, via PDO). Das Schema ist
bewusst **Turso/libSQL-kompatibel** gehalten und wird idempotent durch
`SqliteSchemaInitializer` angelegt:

- Tabelle `urls(id, url_hash UNIQUE, scheme, subdomain, domain, domainendung,
  path, created_at)` – normalisierte URL-Bestandteile (zerlegt durch
  `UrlProcessor`), dedupliziert über `url_hash`.
- Tabelle `user_urls(id, user_hash, token_hash, url_id, created_at,
  UNIQUE(user_hash, token_hash, url_id))` – Zuordnung (User, Token) → URL.

Der Insert ist idempotent (`INSERT OR IGNORE`): identische URLs bzw. bereits
vorhandene Zuordnungen werden übersprungen.

## Starten

```powershell
php -S 127.0.0.1:8123 -t public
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

Importiert alle bislang als Dateien gespeicherten URLs **aller** Benutzer in
die pro-User SQLite-DBs.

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
# URL speichern
curl -i -X POST http://127.0.0.1:8123/users/alice/urls \
  -H "Authorization: Bearer secret-test-token" \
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

## Tests

Die Anwendung ist mit **PHPUnit 10** getestet (Composer-Dev-Dependency,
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
