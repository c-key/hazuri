# PHP 8.5 und 8.6 – Portierungsstand

Zielplattform laut Composer: genau die beiden Minor-Reihen 8.5.x und 8.6.x, jeweils mit mbstring für Username, PDO und pdo_sqlite. Die SQLite-Bibliothek muss mindestens 3.35 unterstützen (RETURNING). Web-SAPI und CLI-Cron getrennt prüfen. Noch keine Freigabe auf den Zielversionen. Der letzte lokale Basistest vor dem Wechsel lief mit PHP 8.2.35 / PHPUnit 10.5.63 (82 Tests, 161 Assertions).

## Vorbereitung für Betreiber

Die Lockdatei ist versioniert. In einer getrennten Build-Umgebung `composer install` und `composer validate` verwenden. Nicht mit --ignore-platform-reqs arbeiten. Je Version composer validate, composer check-platform-reqs, PHP-Lint und PHPUnit mit E_ALL ausführen. Zusätzlich CLI-Import gegen temporären Speicher und Produktionseinrichtung mit erneuertem PHP-DI-Cache prüfen. Erst dann deployen.

## Automatische Kompatibilitätsprüfung

Der Workflow **V1 acceptance** führt dieselbe PHPUnit-Suite einschließlich
HTTP-Smoke-Test unter PHP 8.5 und 8.6 aus. Nur PHP 8.5 erzeugt das Coverage-Artefakt
`php-coverage`; PHP 8.6 benötigt dafür kein Xdebug. Der unabhängige Chromium-Job
startet die Anwendung unter PHP 8.5 mit `composer install --no-dev` und prüft
Desktop- und Mobilansicht. Ein konfigurierter Job ist kein Testnachweis:
Maßgeblich sind die Ergebnisse der einzelnen Jobs. In [Run 52595272007](https://github.com/c-key/hazuri/actions/runs/52595272007)
bestand jede PHP-Version 205 Tests mit 835 Assertions einschließlich HTTP-Smoke;
auch Chromium mit Produktionsabhängigkeiten war erfolgreich. Die Hosting-Abnahme bleibt separat.

Der manuelle Workflow **PHP architecture and mutation trial** prüft mit Deptrac
zunächst die Klassen unter `src/`. Nicht zugeordnete Abhängigkeiten und derzeitige
Schichtverstöße sind Teil der Bestandsaufnahme (etwa der direkte Zugriff von
`ProcessArchiveJob` auf SQLite-Klassen). Infection untersucht `src/Shared/Result`
und `src/Application`, ohne Mindestquote. Beide Checks sind informativ.

## Native URI: Entscheidung vor dem Umschalten

`tests/Infrastructure/Persistence/NativeUriTest.php` vergleicht RFC-3986-Komponenten mit dem bestehenden `UrlProcessor`. RFC 3986 passt besser als eine browserorientierte Normalisierung zu Mail, Telefon und URNs. Der Parser allein ersetzt keine fachliche Prüfung: absolute URI verlangen, HTTP(S) nur mit Host, separate Regeln für anklickbare Schemes. Den angenommenen Originalstring und seinen Hash unverändert übernehmen, nie aus normalisierten Komponenten rückrechnen. Die API nutzt für `tel:`, `mailto:` und `urn:` die native RFC-3986-Syntaxprüfung mit nichtleerem Pfad, für andere erlaubte Schemes FILTER_VALIDATE_URL. Das ist keine Prüfung der Erreichbarkeit oder der fachlichen Gültigkeit einer Telefonnummer. Auf beiden Zielversionen insbesondere fehlende und leere Werte unterscheiden. Danach Grenzfälle für IDN, Prozentkodierung und historische Eingabedateien ergänzen.

## Code-Entscheidungen gegenüber 8.2

- PHPUnit-Provider als Attribute statt Docblock-Metadaten. ImportStats statt Array als Anwendungsrückgabe; Serialisierung erst bei CLI-Ausgabe und Logging.
- PHP 8.3: #[Override] an Port-Implementierungen einsetzen, damit falsche Methodennamen beim Laden auffallen. Ab 8.4 implizit nullable Parameter vermeiden; PDO SQLite kann über Pdo\\Sqlite typisiert werden, wo wirklich treiberspezifische Funktionen benötigt werden. Den allgemeinen PDO-Vertrag nicht ohne Grund verengen.
- PHP 8.5: vor einem Wechsel von parse_url zu Uri\\Rfc3986\\Uri die Unterschiede bei relativen Angaben, leeren Query-/Fragmentteilen, IPv6, ungültigen Werten und hostlosen Schemes mit Vergleichstests absichern. Weder Normalisierung noch Parserwechsel dürfen Originalwert oder Hash unbemerkt ändern. Keine 8.6-exklusive Syntax im gemeinsamen Quellbaum.
- Vor Freigabe Versionshinweise und Deprecations beider Laufzeiten sowie Kompatibilität der aufgelösten Pakete prüfen. Ein gültiger Composer-Versionsbereich allein ist kein Testnachweis.
