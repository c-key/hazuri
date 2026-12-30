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

- Der geprüfte V1-Stand speichert URIs ohne Titel oder Ordnerstruktur. Auf dem Entwicklungsbranch `feature/bookmark-metadata` kann die Sammlungs-API neue Einträge mit einem optionalen `title` speichern. Nach dem CLI-Import zeigt die Oberfläche den Titel als Text und durchsucht URL und Titel. Die HTML-Sicherung bleibt für einen vollständigen Browser-Restore erhalten. `bin/import.php` verarbeitet die Hazuri-Inbox; es liest keinen HTML-Export.
- Zuerst eine kleine Auswahl freigegebener URLs per API in die vorgesehene Sammlung übernehmen. `201` heißt angenommen, nicht importiert; `409` heißt Duplikat, nicht automatisch suchbar. Erst nach dem Import die exakten URIs in der Suche prüfen.
- Für eine größere Übernahme eine **manuell geprüfte und auf freigegebene URLs reduzierte HTML-Kopie** verwenden. Das Werkzeug filtert keine vertraulichen Domains oder Freigabeparameter. Auf dem Hazuri-Host als berechtigter Betreiber mit PHP 8.5, DOM und installierten Composer-Abhängigkeiten ausführen (`COLLECTION_ID` durch die ID der vorgesehenen Sammlung ersetzen):

  ```sh
  php bin/bookmark-import.php --apply COLLECTION_ID /privat/gepruefte-lesezeichen.html
  php bin/import.php
  ```

  Neue URLs samt Titel landen zuerst in der Inbox (`queued`). Bereits importierte URLs erhalten nur dann einen Titel, wenn keiner gesetzt ist (`titlesAdded`). `alreadyKnownUnchanged` umfasst auch noch nicht importierte Duplikate: Nach Abarbeitung der Inbox kann derselbe HTML-Import erneut laufen, um dort fehlende Titel nachzutragen. Bestehende Titel bleiben unverändert. Die Ausgabe enthält nur Zähler. Exit 75 bedeutet, dass ein Import läuft; Exit 1 kann einen Teilerfolg bedeuten. Nach dem Abgleich den privaten Hazuri-Speicher inklusive Registry sichern und einen Restore prüfen. Kein Schritt kontaktiert die gespeicherten Webseiten oder die Wayback Machine.

## Firefox: offene Tabs aus einer gespeicherten Sitzung übernehmen

1. Eine **Kopie** der gewünschten `sessionstore.jsonlz4` aus dem Firefox-Profil oder einer Sicherung wie `sessionstore-backups/recovery.jsonlz4` im freigegebenen privaten Speicher ablegen. Welche Datei den gewünschten Stand enthält, hängt davon ab, wann Firefox zuletzt gespeichert wurde. Hazuri durchsucht das Profil nicht selbst. Auch bereits dekomprimiertes Firefox-Session-JSON wird unterstützt.
2. Mit `php bin/firefox-session-preview.php /privat/sitzung.jsonlz4` lokal prüfen. Pro offenem Tab zählt nur die aktuelle Seite, nicht die Zurück-/Vorwärts-Historie. Kürzlich geschlossene Tabs und Fenster, als privat markierte Tabs und Fenster, interne Browserseiten und URLs mit eingebetteten Zugangsdaten werden nicht übernommen. Exakte URL-Duplikate werden zusammengeführt. Das Werkzeug extrahiert nur URL und Titel, keine Formulardaten oder sonstigen Sitzungszustände.
3. Wenn die Auswahl passt, eine private HTML-Kopie erzeugen und **vor dem Import** auf freigegebene Links reduzieren:

   ```sh
   umask 077
   php bin/firefox-session-preview.php --bookmark-html /privat/sitzung.jsonlz4 > /privat/tabs-zur-pruefung.html
   ```

   Eine vorhandene Ausgabedatei nicht überschreiben. URLs können auch ohne sichtbare Zugangsdaten vertrauliche Pfade, Query-Parameter oder Fragmente enthalten. Nur die geprüfte HTML-Kopie wie in Abschnitt 4 importieren. Weder die Vorschau noch der Import öffnen die Tab-URLs oder senden sie an Wayback. Die Ausgabe ist keine wiederherstellbare Browsersitzung. Native Chrome- und Edge-Sitzungsdateien werden nicht unterstützt.

### Safari: lokale Vorschau für ältere Sitzungsdateien

`php bin/firefox-session-preview.php --safari /privat/LastSession.xml` liest eine lokale Kopie einer älteren Safari-`LastSession.plist` im XML-Format (`SessionWindows` / `TabStates`, maximal 8 MiB, PHP 8.5+ mit DOM). Auf macOS kann `plutil -convert xml1 -o /privat/LastSession.xml /privat/LastSession.plist` eine separate XML-Datei aus einer binären Kopie erzeugen. Aktuelle Safari-Sitzungsdatenbanken werden nicht unterstützt. Mit `--safari --bookmark-html` lässt sich dieselbe Vorschau als HTML ausgeben. Ausgabe privat halten und vor dem Import manuell prüfen.

## Geplanter Ausbau nach V1

1. **Titel für neue Einträge:** auf `feature/bookmark-metadata` umgesetzt. `POST /users/{username}/urls` akzeptiert in Sammlungen `title` als optionalen UTF-8-Text (bis 1024 Bytes, keine Steuerzeichen; `null` bedeutet ohne Titel). Alte reine URI-Inboxdateien bleiben lesbar. `POST /users/{username}/search` gibt mit `X-Bookmark-Details: 1` Einträge als `{ "url": "…", "title": null }` aus und durchsucht URL und Titel. Ohne Header bleibt die bisherige URL-Liste unverändert. Normale Duplikate bleiben `409`; der lokale HTML-Import kann fehlende Titel separat ergänzen.
2. **Tags statt Ordnern:** In der Sammlung lassen sich pro importiertem Eintrag bis zu 20 Tags bearbeiten. Kommas trennen die Tags; eine leere Liste entfernt sie. Die Suche der Sammlung berücksichtigt URL, Titel und Tags. `POST /users/{username}/tags` ersetzt die Tag-Liste eines vorhandenen Eintrags anhand von `url` und `tags`; die Detail-Suche liefert zusätzlich `tags`. Das HTML-Original bleibt für einen vollständigen Browser-Restore erhalten. Tags aus Ordnernamen werden noch nicht übernommen.
3. **Wayback Machine pro Eintrag (lokale Vormerkung):** „Archivierung vormerken“ zeigt die konkrete URL und warnt, dass eine spätere Übermittlung an das Internet Archive einen öffentlichen Snapshot erzeugen kann. Nur bewusst zur Weitergabe freigegebene öffentliche URLs vormerken. Der Filter schließt unter anderem IP-Adressen, Zugangsdaten, Query, Fragment und explizite Ports aus, beweist aber nicht, dass die URL öffentlich ist. Die Vormerkung bleibt in der Sammlung sichtbar und lässt sich zurückziehen. Hazuri sendet dabei nichts nach außen: Es gibt weder einen Hintergrundversand noch einen Snapshot-Link. Bestehende Vormerkungen dürfen bei einem späteren Ausbau nicht automatisch als Freigabe zur Übermittlung gelten.

   `POST /users/{username}/archive` nimmt JSON mit `url`, `pending` und zum Vormerken `confirmedPublic: true` an. `pending: false` zieht die Vormerkung zurück. Der Endpunkt gilt nur für bereits importierte Einträge der authentifizierten Sammlung. Die Detail-Suche liefert `archive.pending` und `archive.eligible`; `eligible` bedeutet nur, dass die URL den Eingabefilter besteht.

   **Vorbereitung für eine spätere Übermittlung:** Eine separate SQLite-Warteschlange und die Verarbeitung einzelner Aufträge sind mit einem simulierten Archivdienst getestet. Nach einer ausdrücklichen Versandfreigabe fragt der Worker zuerst den neuesten bestätigten Snapshot für die exakte URL ab. Ist er höchstens 30 Tage alt (konfigurierbarer Worker-Parameter), wird er direkt verknüpft und kein neuer Snapshot angefordert. Nur wenn die Prüfung erfolgreich war und keinen ausreichend aktuellen Treffer liefert, fordert der Worker eine neue Aufnahme an. Bei einer fehlgeschlagenen oder nicht verifizierbaren Abfrage sendet er keine Aufnahmeanfrage. Auch die Abfrage selbst übermittelt dem Archivdienst die URL.

   Bei einer bestätigten Neuaufnahme speichert Hazuri automatisch den Zeitstempel des **zu diesem Auftrag bestätigten** Snapshots beim Lesezeichen und erzeugt daraus den Link. Hazuri lädt keine Kopie der archivierten Seite herunter. Ein unklarer oder unterbrochener Versuch wird nicht automatisch wiederholt; ein alter Snapshot gilt nicht ersatzweise als Bestätigung. Alte lokale Vormerkungen werden nicht übernommen. Ein eingereihter Auftrag kann bis zur Übernahme zurückgezogen werden.

   **Drosselung für den Worker:** Die Standardkonfiguration reserviert höchstens einen neuen Aufnahmeversuch je 60 Sekunden. Das ist ein lokaler Startwert für Aufnahmeversuche, kein bestätigtes Wayback-Limit und keine Obergrenze für alle HTTP-Anfragen. Eine Recherche hat keine aktuellen, vom Internet Archive bestätigten Minuten- oder Tageskontingente für Save Page Now, Availability oder Statusabfragen ergeben. Bis zur Bestätigung keine Drittanbieterangaben als Anbieterlimit übernehmen. Alle Worker desselben Wayback-Kontos müssen dieselbe private SQLite-Drosselungsdatenbank verwenden. Bei HTTP `429` pausieren sie gemeinsam mindestens fünf Minuten und länger, wenn `Retry-After` es verlangt (Sekunden oder HTTP-Datum). Eine gedrosselte Vorabprüfung bleibt in der Warteschlange. Eine bereits abgeschickte Aufnahmeanfrage wird vorsichtshalber nicht automatisch wiederholt.

   **Optionale Versandfreigabe:** Standardmäßig bleibt die Aktion rein lokal. `archive_dispatch_enabled => true` in `config/config.php` schaltet für authentifizierte Sammlungen die separate Aktion „Wayback-Prüfung beauftragen“ und den Endpunkt `POST /users/{username}/archive-dispatch` frei. Vor dem Einreihen zeigt die Oberfläche die konkrete URL und weist auf die Datenweitergabe bereits bei der Prüfung sowie auf einen möglicherweise öffentlichen Snapshot hin. Die API verlangt zum Einreihen `pending: true` und `confirmedSend: true` als JSON-Boolean; `pending: false` zieht nur noch nicht übernommene Aufträge zurück. Lokale Vormerkungen bleiben getrennt. Der Endpunkt reiht lediglich ein; er stellt selbst keine externe Verbindung her.

   **Worker betreiben:** Standardmäßig ist der Versand deaktiviert. Für eine separate Testinstallation die Internet-Archive-Zugangsdaten als `HAZURI_WAYBACK_ACCESS_KEY` und `HAZURI_WAYBACK_SECRET_KEY` nur in der privaten Umgebung des CLI-Workers bereitstellen (nicht in Git, in der Web-Konfiguration oder auf der Kommandozeile). PHP braucht aktivierte HTTPS-Streams und einen gültigen CA-Speicher. Nach ausdrücklicher Aktivierung verarbeitet `php bin/wayback-worker.php --once COLLECTION_ID` maximal einen Auftrag. Der Worker prüft vor jedem Lauf die private Zugangsdaten-Registry: Ohne mindestens eine aktive Bindung für die angegebene Sammlung verarbeitet er keine Aufträge. Für wiederkehrende Ausführung den Worker bei Bedarf per Cron einplanen; Exit 75 bedeutet, dass bereits ein Worker derselben Installation läuft. Die Sperrdatei `.wayback.lock` im privaten Speicher muss eine reguläre Datei ohne Gruppen- oder Fremdzugriff sein (typischerweise Modus `0600`). Alle Sammlungen einer Installation teilen sich die private Drosselungsdatenbank. Dasselbe Wayback-Konto nicht parallel von getrennten Installationen mit unabhängigen Drosselungsdatenbanken nutzen.

   Der Worker übernimmt bei einer Neuaufnahme nur das Ergebnis der zurückgegebenen Wayback-Auftrags-ID und nur für die exakt freigegebene URL. Das Status-Polling ist auf fünf Abfragen begrenzt. Ist bis dahin kein Ergebnis bestätigt, bleibt der Auftrag unbestätigt; er wird weder neu eingereicht noch später automatisch abgefragt. Live-Kompatibilität und Anbieterlimits sind noch separat zu prüfen. Für einen späteren Live-Test ausschließlich eine eigene, ausdrücklich zur Archivierung freigegebene öffentliche Test-URL verwenden.
