# V1: Tokenwechsel ohne neue Sammlung

Status: Registry-CLI, HTTP-Authentifizierung, dateibasierte Annahme, CLI-Import und Suche mit stabiler Sammlungs-ID sind Bestandteil von V1. Die ausgelieferte Konfiguration verwendet standardmäßig `storage/credentials/registry.json`. Für Neuinstallationen ist keine Migration nötig; Einrichtung und Abnahme stehen in der [Hosting-Anleitung](hosting.md).

## Ziel und Grenzen

Jede Sammlung erhält eine stabile, zufällig erzeugte ID. Ein Benutzer kann mehrere getrennte, einzeln widerrufbare Tokens für dieselbe Sammlung haben. Neue Tokens werden vor dem Widerruf des alten ausgegeben, damit Clients kontrolliert umgestellt werden können. Dateibasierte Annahme, Duplikatprüfung und HTTP 201/409 bleiben unverändert; die Schreib-API öffnet für diese Schritte keine SQLite-Datenbank. Archivierung, Web-Cron und öffentliche Tokenverwaltung sind nicht Teil dieses Entwurfs.

## Modell und Betrieb

- Authentifizierung löst Benutzername und gültigen Token in einen Sammlungskontext auf. Speicherung, Import und Suche verwenden die Sammlungs-ID, nie den Token als Pfadbestandteil. Der Kontext wird serverseitig erzeugt und stammt nicht aus einem Client-Parameter.
- Vorerst eine private, atomar aktualisierte dateibasierte Zuordnung, außerhalb des Webroots. Administration nur per CLI. Tokens mit mindestens 256 Bit Zufall; nur Hashes speichern, Klartext einmalig an den Betreiber ausgeben, nicht als CLI-Argument annehmen oder protokollieren. Fehler oder widersprüchliche Zuordnungen führen zur Ablehnung. Keine automatische Anlage von Sammlungen durch HTTP oder Import.
- Widerruf blockiert neue Authentifizierungen. Ein bereits authentifizierter Request kann noch laufen; für einen sofortigen betrieblichen Schnitt Requests anhalten und auslaufen lassen. Authentifizierung, Annahme und Suche müssen denselben Sammlungskontext verwenden.

## Dateiregister und administrative CLI

Der Adapter erhält einen absoluten, explizit konfigurierten Pfad. Datei und Verzeichnisse gehören außerhalb des Webroots in einen privaten Bereich; die Datei muss regulär sein, darf kein Symlink sein und keine Gruppen- oder Weltrechte haben (z. B. `0600`). Das Register ist JSON mit `version: 1` und einer Liste `bindings`; jede Bindung enthält `usernameHash`, `tokenHash` (je 64 Kleinbuchstaben-Hexzeichen), `collectionId` (32 Kleinbuchstaben-Hexzeichen) und `active` (Boolean). Maximale Dateigröße: 1 MiB. Fehlende oder beschädigte Register und widersprüchliche Zuordnungen sind Betriebsfehler; es gibt keinen Rückfall auf alte Anmeldedaten. Die Zuordnung wird bei jedem Aufruf neu gelesen. Änderungen als vollständigen Snapshot im selben Verzeichnis atomar ersetzen, nicht die vorhandene Datei überschreiben.

### Bedienung

```sh
php bin/collection-credentials.php init /privat/hazuri/registry.json
php bin/collection-credentials.php issue /privat/hazuri/registry.json alice
php bin/collection-credentials.php issue /privat/hazuri/registry.json alice COLLECTION_ID
php bin/collection-credentials.php list /privat/hazuri/registry.json alice COLLECTION_ID
php bin/collection-credentials.php revoke /privat/hazuri/registry.json alice COLLECTION_ID TOKEN_ID
```

Das direkte Elternverzeichnis muss vorab privat angelegt sein (z. B. `0700`). Admin-Aufrufe müssen denselben Registry-Pfad verwenden; die dauerhafte `.lock`-Datei darf nicht gelöscht oder ausgetauscht werden. Änderungen erfolgen unter exklusiver Sperre über eine private temporäre Datei und atomare Umbenennung. `init` überschreibt nichts. `issue` ohne Sammlungs-ID legt nur eine neue Identität im Register an, noch keinen Datenspeicher. Mit Sammlungs-ID erzeugt es ein zusätzliches Token für denselben Benutzer. `list` und `revoke` verwenden die Verwaltungs-ID `tokenId`, nicht den API-Token oder den gespeicherten Token-Hash.

Nur `issue` gibt den Klartext-Token über stdout aus. Ausgabe nicht protokollieren und nicht in Shell-Argumente übernehmen. Bei verlorener Ausgabe zuerst mit `list` prüfen und den ungenutzten Token widerrufen, statt blind erneut auszustellen. Das private Register mit sichern; ein Restore eines älteren Snapshots kann Widerrufe rückgängig machen, daher vor Wiederfreigabe abgleichen.

## Abnahme vor der Freigabe

Die PHP-Integrationstests prüfen Tokenwechsel, Widerruf, Sammlungstrennung und den Import mit der ausgelieferten Konfiguration. Die [Hosting-Abnahme](hosting.md#manuelle-abnahme-vor-freigabe) prüft zusätzlich Web-PHP, Cron, Dateirechte sowie Backup und Restore auf dem Zielhost. Der frühere Modus mit Benutzer-/Token-Hash-Verzeichnissen wird für V1-Neuinstallationen nicht benötigt; ein Migrationswerkzeug ist nicht Teil der Freigabe.
