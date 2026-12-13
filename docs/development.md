# Bookmark Manager

Minimale PHP-Anwendung (PHP 8.3+) strukturiert nach **KISS**, **Domain Driven
Design** und **Ports & Adapters (Hexagonal)**. HTTP-Schicht ist konsequent
**PSR-7** (HTTP-Messages) und **PSR-15** (Server-Request-Handler/Middleware);
Routing via [`league/route`](https://route.thephpleague.com/), PSR-7-Impl via
[`nyholm/psr7`](https://github.com/Nyholm/psr7). Composer wird sowohl für
Dev-Abhängigkeiten (PHPUnit) als auch für Runtime-Dependencies (league/route,
nyholm/psr7, monolog) verwendet.

Ein authentifizierter API-Aufruf nimmt eine URL entgegen und speichert sie in einer
Datei. Dateiname = SHA-256 der URL. Bereits vorhandene URLs werden mit HTTP **409
Already exists** quittiert.

## Architektur

```
src/
├── Domain/                  # Kern (kein I/O, keine Frameworks)
│   ├── Model/Username.php   # Value Object, Whitelist-Regex
│   ├── Model/ApiToken.php   # Value Object, sha256-Hash
│   ├── Model/Url.php        # Value Object, http(s)-only, hash()
│   ├── Port/UrlRepository.php    # Port (Interface)
│   └── Port/UserRepository.php   # Port (Interface)
├── Application/
│   └── SaveUrlService.php   # Use Case
├── Infrastructure/          # Adapter
│   ├── Persistence/FileSystemUrlRepository.php
│   ├── Persistence/FileUserRepository.php
│   ├── Security/ApiTokenAuthenticator.php
│   ├── Http/Action/SaveUrlAction.php           # PSR-15 RequestHandler
│   └── Http/Middleware/ApiTokenAuthMiddleware.php  # PSR-15 Middleware
└── autoload.php             # PSR-4 Autoloader (Fallback, falls vendor/ fehlt)
public/index.php             # Front-Controller (Composition Root + Routing)
config/config.php            # Konfiguration (storage_dir)
storage/                     # Dateispeicher (User-/Token-Verzeichnisse + URLs)
tests/                       # PHPUnit-Tests (klassisch + London-Style)
```

## Sicherheit gegen Directory-Injection

- `Username` ist per Regex `^[A-Za-z0-9_-]{1,32}$` validiert → keine `..`, `/`, `\`.
- `Url` wird via `filter_var(FILTER_VALIDATE_URL)` geprüft und ist auf `http/https`
  beschränkt; Dateiname ist immer `sha256(url)` → keine Sonderzeichen im Pfad.
- Zusätzlich erzwingt `FileSystemUrlRepository` per `realpath()`-Containment, dass
  der Userpfad innerhalb des konfigurierten `storage/`-Verzeichnisses liegt.
- API-Token-Vergleich erfolgt timing-safe via `hash_equals()`.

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

## HTTP-Stack (PSR-7 / PSR-15)

- **PSR-7** (`psr/http-message`): unveränderliche HTTP-Nachrichten-Objekte.
- **PSR-15** (`psr/http-server-handler`, `psr/http-server-middleware`):
  `RequestHandlerInterface` und `MiddlewareInterface`.
- **`league/route`** (^6.2): PSR-15-konformer Router. Routenparameter werden
  als Request-Attribute gesetzt; Middlewares können pro Route, Gruppe oder
  global verdrahtet werden.
- **`nyholm/psr7`** (^1.8) + **`nyholm/psr7-server`** (^1.1): sehr schlanke
  PSR-7/PSR-17-Implementation; `ServerRequestCreator::fromGlobals()` baut den
  initialen `ServerRequest`.

`SaveUrlAction` implementiert `Psr\Http\Server\RequestHandlerInterface` und
liefert eine `Psr\Http\Message\ResponseInterface`-JSON-Antwort.
`ApiTokenAuthMiddleware` implementiert `Psr\Http\Server\MiddlewareInterface`,
prüft den Bearer-Token über den klassischen `ApiTokenAuthenticator` und
schreibt das authentifizierte `ApiToken` als Request-Attribut `apiToken` für
den nachgelagerten Handler. In `public/index.php` wird die Route
`POST /users/{username}/urls` mit der Auth-Middleware verdrahtet; der
finale Response wird über einen kleinen Mini-Emitter an PHP-SAPI ausgegeben.

## Starten

```powershell
php -S 127.0.0.1:8123 -t public
```

## Endpoint

`POST /users/{username}/urls`

Header:
- `Authorization: Bearer <API_TOKEN>`
- `Content-Type: application/json`

Body:
```json
{ "url": "https://example.com/foo" }
```

### Antworten
| Status | Bedeutung                              |
|-------:|----------------------------------------|
| 201    | Created – neu gespeichert              |
| 409    | Already exists – URL ist bereits da    |
| 400    | Invalid username / URL / JSON          |
| 401    | Unauthorized (Token fehlt/falsch)      |
| 404    | Route nicht gefunden                   |

## Beispiel (curl)

```bash
curl -i -X POST http://127.0.0.1:8123/users/alice/urls \
  -H "Authorization: Bearer secret-test-token" \
  -H "Content-Type: application/json" \
  -d '{"url":"https://example.com/foo"}'
```

## Logging (PSR-3)

Die Anwendung schreibt strukturierte Logs über die PSR-3-Schnittstelle.
Als Implementierung ist **Monolog 3** als Composer-Dependency eingebunden;
in `public/index.php` wird ein `RotatingFileHandler` verdrahtet, der nach
`storage/logs/app.YYYY-MM-DD.log` schreibt (7 Tage Retention). Fehlt der
`vendor/`-Ordner im Deployment, fällt das Wiring transparent auf einen
`Psr\Log\NullLogger` zurück.

Geloggt wird derzeit in `FileSystemUrlRepository` (KISS, nur die wirklich
sicherheits- bzw. betriebsrelevanten Stellen):

- `info`  – Storage-Verzeichnis neu angelegt; URL erfolgreich gespeichert.
- `error` – `mkdir`/`realpath`-Fehler im Konstruktor, `mkdir` für User-Dir
  scheitert, `file_put_contents` scheitert.
- `warning` – Path-Traversal-Verdacht (realpath verlässt `storage_dir`).

Domain-Klassen (`Username`, `Url`, `SaveUrlService`) bleiben bewusst
log-frei, um den Kern frei von I/O zu halten.

## Tests

Die Anwendung ist mit **PHPUnit 10** getestet. PHPUnit ist als Composer-Dev-
Dependency in `composer.json` eingebunden (`require-dev`), die PHPUnit-
Konfiguration liegt in `phpunit.xml` und nutzt den Composer-Autoloader
(`vendor/autoload.php`).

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
  Implementierungen und einem temporären `storage/`-Verzeichnis und prüfen
  das beobachtbare Endergebnis (Dateien, Rückgabewerte).
  - `tests/Domain/Model/…` – Value Objects (`Username`, `ApiToken`, `Url`).
  - `tests/Infrastructure/Persistence/FileUserRepositoryTest.php` – prüft
    das sha256-Verzeichnisschema (`<userhash>_<tokenhash>`).
  - `tests/Infrastructure/Security/ApiTokenAuthenticatorTest.php` – prüft
    die Bearer-Auth gegen ein echtes `FileUserRepository`.
  - `tests/Infrastructure/Http/Middleware/ApiTokenAuthMiddlewareTest.php` –
    PSR-15-Middleware: erfolgreicher Pass-through mit gesetztem
    `apiToken`-Attribut, 401 bei fehlendem Header / falschem Token,
    nachgelagerter Handler wird im Fehlerfall **nie** aufgerufen.
  - `tests/Infrastructure/Http/Action/SaveUrlActionTest.php` –
    PSR-15-RequestHandler: 201 (Created), 409 (Already exists), 400
    (Invalid URL/Username/JSON), 401 (fehlendes `apiToken`-Attribut).
- **London-Style Tests (mockist / interaction-based)** – mocken die
  Hexagonal-Ports und verifizieren die Interaktionen zwischen Service und
  Kollaborator.
  - `tests/Application/SaveUrlServiceLondonTest.php` – mockt
    `App\Domain\Port\UrlRepository`; verifiziert u.a., dass `exists()` vor
    `save()` aufgerufen wird und `save()` bei Duplikaten **nie** läuft.
  - `tests/Infrastructure/Security/ApiTokenAuthenticatorLondonTest.php` –
    mockt `App\Domain\Port\UserRepository`; verifiziert, dass das Repository
    bei fehlendem/ungültigem `Authorization`-Header oder leerem Username
    gar nicht erst befragt wird.

Voraussetzung für sauberes Mocking ist, dass `ApiTokenAuthenticator` gegen
den Port `UserRepository` programmiert ist (statt direkt gegen die finale
Klasse `FileUserRepository`).

### Aktueller Stand

```
PHPUnit 10.5.x

Tests: 38, Assertions: 65, OK
```
