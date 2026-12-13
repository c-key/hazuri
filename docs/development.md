# KISS URL Saver

Minimale PHP-Anwendung (PHP 8.3+) **ohne Framework und ohne Composer-Abhängigkeiten**,
strukturiert nach **KISS**, **Domain Driven Design** und **Ports & Adapters (Hexagonal)**.

Ein authentifizierter API-Aufruf nimmt eine URL entgegen und speichert sie in einer
Datei. Dateiname = SHA-256 der URL. Bereits vorhandene URLs werden mit HTTP **409
Already exists** quittiert.

## Architektur

```
src/
├── Domain/                  # Kern (kein I/O, keine Frameworks)
│   ├── Model/Username.php   # Value Object, Whitelist-Regex
│   ├── Model/Url.php        # Value Object, http(s)-only, hash()
│   └── Port/UrlRepository.php   # Port (Interface)
├── Application/
│   └── SaveUrlService.php   # Use Case
├── Infrastructure/          # Adapter
│   ├── Persistence/FileSystemUrlRepository.php
│   ├── Security/ApiTokenAuthenticator.php
│   └── Http/Action/SaveUrlAction.php
└── autoload.php             # PSR-4 Autoloader ohne Composer
public/index.php             # Front-Controller (Composition Root + Routing)
config/config.php            # Konfiguration (API_TOKEN, storage_dir)
storage/                     # Dateispeicher (wird automatisch angelegt)
```

## Sicherheit gegen Directory-Injection

- `Username` ist per Regex `^[A-Za-z0-9_-]{1,32}$` validiert → keine `..`, `/`, `\`.
- `Url` wird via `filter_var(FILTER_VALIDATE_URL)` geprüft und ist auf `http/https`
  beschränkt; Dateiname ist immer `sha256(url)` → keine Sonderzeichen im Pfad.
- Zusätzlich erzwingt `FileSystemUrlRepository` per `realpath()`-Containment, dass
  der Userpfad innerhalb des konfigurierten `storage/`-Verzeichnisses liegt.
- API-Token-Vergleich erfolgt timing-safe via `hash_equals()`.

## Starten

```powershell
$env:API_TOKEN = "secret-test-token"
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
