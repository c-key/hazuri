# Entwurf: Tokenwechsel ohne neue Sammlung

Status: Sammlungskontext und Authentifizierungsvertrag sind auf `feature/collection-identity` implementiert und mit Classic- und London-Tests abgedeckt. Noch keine HTTP-Anbindung, keine persistente Token-Zuordnung und keine Änderung am V1-Speicher.

## Ziel und Grenzen

Jede Sammlung erhält eine stabile, zufällig erzeugte ID. Ein Benutzer kann mehrere getrennte, einzeln widerrufbare Tokens für dieselbe Sammlung haben. Neue Tokens werden vor dem Widerruf des alten ausgegeben, damit Clients kontrolliert umgestellt werden können. Dateibasierte Annahme, Duplikatprüfung und HTTP 201/409 bleiben unverändert; die Schreib-API öffnet für diese Schritte keine SQLite-Datenbank. Archivierung, Web-Cron und öffentliche Tokenverwaltung sind nicht Teil dieses Entwurfs.

## Modell und Betrieb

- Authentifizierung löst Benutzername und gültigen Token in einen Sammlungskontext auf. Speicherung, Import und Suche verwenden die Sammlungs-ID, nie den Token als Pfadbestandteil. Der Kontext wird serverseitig erzeugt und stammt nicht aus einem Client-Parameter.
- Vorerst eine private, atomar aktualisierte dateibasierte Zuordnung, außerhalb des Webroots. Administration nur per CLI. Tokens mit mindestens 256 Bit Zufall; nur Hashes speichern, Klartext einmalig an den Betreiber ausgeben, nicht als CLI-Argument annehmen oder protokollieren. Fehler oder widersprüchliche Zuordnungen führen zur Ablehnung. Keine automatische Anlage von Sammlungen durch HTTP oder Import.
- Widerruf blockiert neue Authentifizierungen. Ein bereits authentifizierter Request kann noch laufen; für einen sofortigen betrieblichen Schnitt Requests anhalten und auslaufen lassen. Authentifizierung, Annahme und Suche müssen denselben Sammlungskontext verwenden.

## Migration aus V1

1. Nur manuell und zunächst im Trockenlauf: alte Benutzer-/Token-Hashpaare inventarisieren, Ziel-IDs und Zuordnung überprüfen und Konflikte melden. Klartext-Tokens sind für die Bestandsaufnahme nicht erforderlich. Mehrere alte Sammlungen desselben Benutzers niemals automatisch zusammenführen; Standard ist 1:1.
2. Annahme und Cron anhalten, laufende Prozesse abwarten, vollständiges Backup erstellen und Wiederherstellung verifizieren. Inbox-Zustände einschließlich `.done`, `.processing` und `.invalid` erhalten. SQLite konsistent sichern und die bestehende Zuordnung der Zeilen auf die neue Sammlungsidentität übertragen; ein bloßes Umbenennen der Verzeichnisse genügt nicht.
3. Neue Struktur getrennt aufbauen. Anzahl und Identität der Einträge, Duplikaterkennung, Suche, Tokenbindung und Wiederanlauf prüfen. Erst nach manueller Freigabe umschalten; alten Stand unverändert aufbewahren. Bei Abbruch vor dem Umschalten bleibt V1 aktiv. Nach Umschalten sind neue Einträge separat zu sichern; ein Rückweg darf sie nicht still verwerfen.

## Testplan vor Implementierung

- **Classic:** Zwei Tokens sehen dieselben importierten Daten. Nach Rotation bleiben Inbox, Suche und Duplikaterkennung gleich. Verschiedene Sammlungen bleiben getrennt.
- **London:** Ungültiger oder widerrufener Token erreicht weder Annahme noch Suche. Die Annahme ruft keinen SQLite-Schreibadapter auf. Ein fehlgeschlagener Trockenlauf publiziert keine Zuordnung.
- **Integration:** V1-Fixtures mit allen Inbox-Zuständen und SQLite migrieren; unbekannte Schemata, Kollisionen und Abbruch vor Umschaltung prüfen. Import und Restore auf echter SQLite-Datenbank, inkl. Erhalt neuer Einträge im Rückweg, prüfen.

Nächster Umsetzungsschritt: einen explizit konfigurierten, privaten Datei-Adapter für die Token-Zuordnung implementieren und separat testen. HTTP-Anbindung und manuelle Migration folgen getrennt; der V1-Stand bleibt unverändert.
