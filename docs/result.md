# Ergebnisse statt Exceptions für erwartbare Fälle

`App\Shared\Result\Result` gehört zum Projekt und benötigt keine Fremdpakete. Inspiration: https://github.com/ArielEspinoza07/result-pattern und https://packagist.org/packages/patterns/result (eigene Implementierung). Der readonly-Container nimmt Objekte und Enums entgegen; die Unveränderlichkeit der Nutzdaten bleibt Verantwortung des Aufrufers. PHPDoc-Templates beschreiben beide Typen für statische Analyse, PHP selbst erzwingt keine Generics.

`Result<Url, DuplicateUrl>` beschreibt den Speicherauftrag. `success($url)` und `failure(DuplicateUrl::AlreadyExists)` sind die einzigen Konstruktoren. Ein früher Treffer und ein Duplikat unter Schreibsperre liefern dasselbe fachliche Ergebnis. Der HTTP-Adapter macht daraus 201 oder 409. `map` transformiert erfolgreiche Objekte, `flatMap` verkettet Result-Operationen und `fold` behandelt beide Ausgänge ohne unsichere Getter. Fehler überspringen weitere Erfolgsschritte. Keine pauschale Umwandlung von Throwable: unerwartete I/O-Fehler, Programmierfehler und verletzte Invarianten bleiben Exceptions.

## Grenzen und Regressionstests

`mapError` übersetzt fachliche Fehler, `isFailure` prüft den Fehlerzweig. `flatMap` verlangt ein Result, Callback-Fehler propagieren unverändert. Kein generisches `attempt` für beliebige Throwable. Anders als bei APIs mit direktem Wertzugriff sind beide Zweige über `fold` explizit. Result nicht als Transport-DTO oder Log-Kontext verwenden: `var_dump` zeigt nur den Status, JSON keine Nutzdaten, PHP-Serialisierung und Wiederherstellung sind gesperrt. Das schützt nicht vor Loggern mit Reflection, explizitem Auslesen oder Exception-Traces. Keine fremden Eingaben deserialisieren. Siehe `tests/Shared/ResultBoundaryTest.php`.

Migration: Aufrufer von SaveUrlService::save müssen statt bool jetzt fold oder isSuccess verwenden. Niemals das Result-Objekt selbst auf Wahrheitswert prüfen. UrlRepository::save liefert ebenfalls Result statt void. DuplicateUrl ist ein Enum, keine Exception mehr.
