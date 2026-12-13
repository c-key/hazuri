# Archivierung – Entwurf, nicht aktiviert

**Ziel:** Die zweite Kopie bleibt auch nach dem Import erhalten. Weniger Dateien und Inodes, kein Packen im HTTP-Request. Nur abgeschlossene `.done`-Dateien nach erfolgreichem DB-Commit archivieren. Nie offene oder `.processing`-Dateien einbeziehen.

## Vorschlag

- Pro Benutzer nach Importzeit (UTC) in `archive/2026/Q4/` ablegen. Zeit beim Import explizit erfassen: ein Rename ändert nicht verlässlich die Änderungszeit. Für Altbestände ohne belastbare Zeit einen eigenen Bereich nutzen.
- Quartalsweise abgeschlossene Bestände in unabhängigen, größenbegrenzten Teilen verpacken (Startwert 5000 Dateien oder 16 MiB Rohdaten pro Teil, auf Hosting messen). Bei Inode-Druck auch unterjährig Teile schließen. Format abhängig von vorhandenen PHP-Erweiterungen; ZIP mit Streaming und Prüflauf als Kandidat. Kein vollständiges Archiv im RAM.
- Jährlich einen Jahreskatalog mit Prüfsummen aller Teile und Dateizahlen bilden. Kein erneutes Packen von vier Quartalen in eine riesige Datei. Jahrespaket nur optional für externen Export.

## Sicherer Ablauf je Teil

1. CLI-Lock mit Import koordinieren. Freien Platz und Inode-Reserve für neue Anfragen prüfen; bei Knappheit stoppen. Auswahl und Fortschritt protokollieren, kurze Zeitfenster und Neustart einplanen.
2. Vor dem Verschieben muss der Dateieingang auch archivierte Hashes ohne SQLite erkennen. Vorschlag: pro Benutzer nach Hash-Präfix aufgeteilte, sortierte Hashlisten; exakte Suche statt alleiniger Bloom-Filter. Bei konkurrierenden Schreibern denselben Lock je Bereich nutzen. Ein erneuter Import muss trotzdem idempotent bleiben.
3. `.part` im Zielverzeichnis erzeugen, Manifest mit Benutzer-ID, Version, Empfangs-/Importzeit, Originalhash, Größe und Eintragsnamen schreiben. Keine Tokens in Pfaden oder Manifesten. Archiv erneut öffnen, jeden Inhalt streamend gegen SHA-256 und Manifest prüfen. Abbruch: Quelldateien bleiben bestehen.
4. Geprüftes Paket atomar veröffentlichen, Katalog und Hashindex atomar aktualisieren. Erst wenn Paket und Index verifiziert sind, dürfen die zugehörigen losen Kopien in einem separaten, wiederaufnehmbaren Schritt entfernt werden. Bei Fehlern nie die letzte Dateikopie aufgeben. Keine automatische Löschung ganzer Archive.
5. Restore in isoliertes Verzeichnis mit geprüften Namen, Größenlimits und Hashvergleich. Aus Originalen eine leere DB aufbauen, Hashmengen abgleichen. Jährlicher Restore-Test und unabhängiges externes Backup empfohlen.

## Aufbewahrung (geplant)

`archive_retention_days = null` bedeutet unbegrenzt. Nur explizit positive ganze Tage zulassen, ab verifiziertem Abschluss in UTC. Zuerst Vorschau mit Anzahl und Größe; nur vollständige, geprüfte Teile mit gesichertem Wiederherstellungsweg und intakter SQLite-Projektion berücksichtigen. Bei fehlender Sicherung oder unklarem Status nichts löschen. Index und Katalog unabhängig erhalten. Ablauf löscht keine URI aus der Sammlung. Noch kein Löschjob aktiv.

## Noch zu klären

Hosting-Limits für Inodes, Speicherplatz, PHP-RAM, Cronlaufzeit und Kompression; Aufbewahrungsfrist und externe Sicherung. Vor Aktivierung Abbrüche zwischen allen Schritten, beschädigte Teile, fehlenden Index, volle Platte, Duplikate bei DB-Ausfall und Benutzertrennung testen.
