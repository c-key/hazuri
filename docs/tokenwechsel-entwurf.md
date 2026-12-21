# Entwurf: Tokenwechsel ohne neue Sammlung

Status: Auf `feature/collection-identity` sind Registry-CLI, HTTP-Authentifizierung, dateibasierte Annahme, CLI-Import und Suche im opt-in Sammlungsmodus implementiert. V1 bleibt der Standard. Bestehende Daten werden nicht automatisch migriert.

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

## Migration aus V1

Noch nicht für Bestandsinstallationen umschalten: Dieser Ablauf ist ein Entwurf, kein verfügbares Werkzeug.

1. Nur manuell und zunächst im Trockenlauf: alte Benutzer-/Token-Hashpaare inventarisieren, Ziel-IDs und Zuordnung überprüfen und Konflikte melden. Klartext-Tokens sind für die Bestandsaufnahme nicht erforderlich. Mehrere alte Sammlungen desselben Benutzers niemals automatisch zusammenführen; Standard ist 1:1.
2. Annahme und Cron anhalten, laufende Prozesse abwarten, vollständiges Backup erstellen und Wiederherstellung verifizieren. Inbox-Zustände einschließlich `.done`, `.processing` und `.invalid` erhalten. SQLite konsistent sichern und die bestehende Zuordnung der Zeilen auf die neue Sammlungsidentität übertragen; ein bloßes Umbenennen der Verzeichnisse genügt nicht.
3. Neue Struktur getrennt aufbauen. Anzahl und Identität der Einträge, Duplikaterkennung, Suche, Tokenbindung und Wiederanlauf prüfen. Erst nach manueller Freigabe umschalten; alten Stand unverändert aufbewahren. Bei Abbruch vor dem Umschalten bleibt V1 aktiv. Nach Umschalten sind neue Einträge separat zu sichern; ein Rückweg darf sie nicht still verwerfen.

## Testabdeckung und offene Prüfungen

- **Classic:** Zwei Tokens sehen dieselben importierten Daten. Nach Rotation bleiben Inbox, Suche und Duplikaterkennung gleich. Verschiedene Sammlungen bleiben getrennt.
- **London:** Ungültiger oder widerrufener Token erreicht weder Annahme noch Suche. Die Annahme ruft keinen SQLite-Schreibadapter auf. Ein fehlgeschlagener Trockenlauf publiziert keine Zuordnung.
- **Integration:** V1-Fixtures mit allen Inbox-Zuständen und SQLite migrieren; unbekannte Schemata, Kollisionen und Abbruch vor Umschaltung prüfen. Import und Restore auf echter SQLite-Datenbank, inkl. Erhalt neuer Einträge im Rückweg, prüfen.

## Sammlungsmodus für eine neue Installation

1. Register initialisieren und ein Token ausstellen. Das Register außerhalb des Webroots halten; HTTP muss es lesen können.
2. Für die ausgegebene ID das Verzeichnis `<storage_dir>/collection-<ID>` manuell mit privaten Rechten (z. B. `0700`) anlegen. HTTP und CLI-Import benötigen passenden Zugriff. HTTP legt nur die Inbox innerhalb einer vorhandenen Sammlung an; der Import erzeugt dort die SQLite-Datei.
3. In `config/config.php` `collection_registry_path` auf den absoluten Registerpfad setzen. Bei aktivierter Container-Kompilierung den generierten DI-Cache vor dem Neustart neu erstellen lassen. HTTP und CLI müssen dieselbe Konfiguration verwenden. Der Modus akzeptiert keine V1-Zugangsdaten als Fallback, und der Import scannt keine V1-Inboxen.
4. Beim Wechsel ein neues Token für dieselbe ID ausstellen, Clients umstellen und dann das alte Token widerrufen. Pfade und importierte URIs bleiben gleich.

Für Bestandsinstallationen zuerst den oben beschriebenen Migrationsablauf umsetzen und prüfen.
