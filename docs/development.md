# KISS URL Saver

Minimale PHP-Anwendung (PHP 8.3+) **ohne Framework**, strukturiert nach **KISS**,
**Domain Driven Design** und **Ports & Adapters (Hexagonal)**. Composer wird
ausschließlich für Dev-Abhängigkeiten (PHPUnit) verwendet; die Anwendung selbst
nutzt einen eigenen PSR-4 Autoloader (`src/autoload.php`).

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
│   └── Http/Action/SaveUrlAction.php
└── autoload.php             # PSR-4 Autoloader ohne Composer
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

Tests: 29, Assertions: 46, OK
```
