# Arbeitslaptop: Lesezeichen sichern und für Hazuri vorbereiten

## 1. Original unverändert sichern

- Nur freigegebene Lesezeichen und Speicherorte verwenden. Firmeninterne Links, URLs mit Zugangsdaten oder Freigabeparametern sowie persönliche Daten nicht ungeprüft an privates Hosting übertragen. Bei unklarer Freigabe bleibt der Export im genehmigten Firmenbereich.
- Im richtigen Browserprofil exportieren: Chrome/Edge → Lesezeichen-/Favoriten-Manager → Menü → Exportieren; Firefox → Lesezeichen verwalten → Importieren und Sichern → Lesezeichen nach HTML exportieren. Weitere benötigte Profile separat exportieren.
- Die Original-HTML mit Datum im freigegebenen Speicher unverändert ablegen und eine zweite, getrennt gespeicherte Kopie anlegen. Nicht an den Chat schicken oder in Git einchecken. Ordner, Titel und Mehrfacheinträge bleiben in der Originaldatei erhalten, soweit der Browser sie exportiert.
- Eine Kopie in ein leeres Testprofil ohne Synchronisierung importieren. Einige Ordner, Titel und Einträge aus jedem exportierten Profil mit dem Original vergleichen, ohne vertrauliche Links zu öffnen. Anzahl der Lesezeichen pro Profil festhalten, falls der Browser sie anzeigt. Erst nach geprüfter Wiederherstellung das alte Profil bzw. Gerät abgeben, soweit der betriebliche Ablauf es zulässt.

## 2. Hazuri V1 auf dem Zielhost abnehmen

- Den bestätigten V1-Stand `b39863e` verwenden, nicht den lokalen Arbeitsbaum mit ungestagten Änderungen. Siehe die [Hosting-Anleitung am geprüften Commit](https://github.com/c-key/hazuri/blob/b39863e84650f452fd45937b6439ed5ee28ac671/docs/hosting.md#manuelle-abnahme-vor-freigabe).
- Eine getrennte Testinstallation mit privatem Storage und Registry bereitstellen; nur `public/` öffentlich ausliefern. PHP 8.5 für Web und CLI sowie PDO SQLite prüfen. Ausschließlich erfundene Test-URIs und Wegwerf-Tokens verwenden.
- HTTPS, Annahme mit `201`/`409`/`401`, manuellen Import und Test-Cron mit anschließender Suche prüfen. Tokenwechsel, Widerruf, Sammlungstrennung und Restore gemäß Hosting-Anleitung abnehmen. Commit, CI-Lauf und Ergebnis ohne Tokens oder vertrauliche Links festhalten.

## 3. Lokale Vorschau mit Titeln

Mit PHP 8.5 und den Erweiterungen DOM und mbstring lässt sich eine Kopie des UTF-8-Browserexports lokal prüfen (maximal 8 MiB). Das Werkzeug braucht weder Composer noch eine laufende Hazuri-Instanz:

```sh
php bin/bookmark-preview.php /pfad/zur/kopie.html
```

Die JSON-Vorschau enthält URL und Titel, dazu Zähler für exakte Duplikate und übersprungene Links. Sie berücksichtigt HTTP(S)-URLs ohne eingebettete Zugangsdaten. Das bedeutet **nicht**, dass die enthaltenen URLs öffentlich oder zur Übertragung freigegeben sind. Vorschau und Original bleiben im freigegebenen Speicher; das Werkzeug öffnet keine Links, sendet nichts und verändert die Originaldatei nicht.

## 4. Freigegebene URLs übernehmen und abgleichen

- Hazuri V1 speichert URIs, nicht die ursprüngliche Browser-Ordnerstruktur, Titel oder jede Kopie derselben URL. Die HTML-Sicherung bleibt deshalb das Format für einen vollständigen Browser-Restore. `bin/import.php` verarbeitet die Hazuri-Inbox; es liest keinen HTML-Export.
- Zuerst eine kleine Auswahl freigegebener URLs per API in die vorgesehene Sammlung übernehmen. `201` heißt angenommen, nicht importiert; `409` heißt Duplikat, nicht automatisch suchbar. Erst nach dem Import die exakten URIs in der Suche prüfen.
- Vor einer Massenübernahme die freigegebenen URLs lokal aus einer Kopie filtern und die Anzahl der eindeutigen URLs, Duplikate, abgewiesenen Einträge und Fehler getrennt erfassen. Nach dem Abgleich den privaten Hazuri-Speicher inklusive Registry sichern und einen Restore prüfen.

## Geplanter Ausbau nach V1

1. **Titel in Hazuri speichern:** optionaler Titel bei der Annahme, kompatibel mit bestehenden reinen URI-Dateien. Der Import übernimmt ihn nach SQLite, die Sammlung zeigt ihn als Text und kann danach suchen. Eine separate Metadaten-Aktualisierung darf einen fehlenden Titel ergänzen; vorhandene Titel werden nicht still überschrieben. Normale Duplikate bleiben `409`.
2. **Tags statt Ordnern:** mehrere Tags pro Eintrag; beim Import nur auf Wunsch aus ausgewählten Ordnernamen ableiten. Das HTML-Original bleibt für einen vollständigen Browser-Restore erhalten.
3. **Wayback Machine pro Eintrag:** in der Sammlung eine Aktion „Archivierung anfragen“, kein Schalter für die ganze Sammlung und keine automatische Übermittlung beim Import. Vor dem Absenden die konkrete URL und den Hinweis anzeigen, dass sie an das Internet Archive gesendet wird und ein Snapshot öffentlich sein kann. Nur bewusst freigegebene öffentliche HTTP(S)-URLs zulassen; nicht anhand von HTTP(S) allein auf Öffentlichkeit schließen. Anfragen im Hintergrund bearbeiten; pro Eintrag Status und bei Erfolg den Snapshot-Link anzeigen. Fehler ändern den gespeicherten Eintrag nicht. Eine noch ausstehende Anfrage soll sich abbrechen lassen; dadurch wird kein bereits veröffentlichter Snapshot gelöscht. Tests verwenden einen simulierten Archivdienst und senden nichts nach außen.
