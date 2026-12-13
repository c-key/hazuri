# PHP 8.5 und 8.6 – Portierungsstand

Zielplattform laut Composer: genau die beiden Minor-Reihen 8.5.x und 8.6.x, jeweils mit mbstring für Username, PDO und pdo_sqlite. Die SQLite-Bibliothek muss mindestens 3.35 unterstützen (RETURNING). Web-SAPI und CLI-Cron getrennt prüfen. Noch keine Freigabe auf den Zielversionen. Der letzte lokale Basistest vor dem Wechsel lief mit PHP 8.2.35 / PHPUnit 10.5.63 (82 Tests, 161 Assertions).

## Vorbereitung für Betreiber

Das lokale composer.lock ist nicht im Repository. Eine bestehende 8.2-Installation nicht ungeprüft übernehmen. In einer getrennten Build-Umgebung unter PHP 8.5 die Abhängigkeiten einschließlich PHPUnit 13 neu auflösen (`composer update --with-all-dependencies`), Lockdatei prüfen und für beide Zielversionen denselben Stand installieren. Den vorbereiteten Test-Snapshot aktualisieren. Nicht mit --ignore-platform-reqs arbeiten. Je Version composer validate, composer check-platform-reqs, PHP-Lint und PHPUnit mit E_ALL ausführen. Zusätzlich CLI-Import gegen temporären Speicher und Produktionseinrichtung mit erneuertem PHP-DI-Cache prüfen. Erst dann deployen.

## Native URI: Entscheidung vor dem Umschalten

`tests/Infrastructure/Persistence/NativeUriTest.php` vergleicht RFC-3986-Komponenten mit dem bestehenden `UrlProcessor`. RFC 3986 passt besser als eine browserorientierte Normalisierung zu Mail, Telefon und URNs. Der Parser allein ersetzt keine fachliche Prüfung: absolute URI verlangen, HTTP(S) nur mit Host, separate Regeln für anklickbare Schemes. Den angenommenen Originalstring und seinen Hash unverändert übernehmen, nie aus normalisierten Komponenten rückrechnen. Die aktuelle API prüft weiterhin FILTER_VALIDATE_URL; ein bestandener Komponententest belegt deshalb noch keine Annahme durch die API. Auf beiden Zielversionen insbesondere fehlende und leere Werte unterscheiden. Danach Grenzfälle für IDN, Prozentkodierung und historische Eingabedateien ergänzen.

## Code-Entscheidungen gegenüber 8.2

- PHPUnit-Provider als Attribute statt Docblock-Metadaten. ImportStats statt Array als Anwendungsrückgabe; Serialisierung erst bei CLI-Ausgabe und Logging.
- PHP 8.3: #[Override] an Port-Implementierungen einsetzen, damit falsche Methodennamen beim Laden auffallen. Ab 8.4 implizit nullable Parameter vermeiden; PDO SQLite kann über Pdo\\Sqlite typisiert werden, wo wirklich treiberspezifische Funktionen benötigt werden. Den allgemeinen PDO-Vertrag nicht ohne Grund verengen.
- PHP 8.5: vor einem Wechsel von parse_url zu Uri\\Rfc3986\\Uri die Unterschiede bei relativen Angaben, leeren Query-/Fragmentteilen, IPv6, ungültigen Werten und hostlosen Schemes mit Vergleichstests absichern. Weder Normalisierung noch Parserwechsel dürfen Originalwert oder Hash unbemerkt ändern. Keine 8.6-exklusive Syntax im gemeinsamen Quellbaum.
- Vor Freigabe Versionshinweise und Deprecations beider Laufzeiten sowie Kompatibilität der aufgelösten Pakete prüfen. Ein gültiger Composer-Versionsbereich allein ist kein Testnachweis.
