<?php
declare(strict_types=1);
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
?>
<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Meine Sammlung · Hazuri</title>
    <link rel="stylesheet" href="/collection.css">
    <script defer src="/collection.js"></script>
</head>
<body>
<header><div class="bar">
    <strong>Hazuri</strong>
    <button type="button" id="clear">Eingaben leeren</button>
</div></header>
<main>
    <h1>Meine Sammlung</h1>
    <p>Neue Einträge erscheinen nach dem nächsten Import.</p>
    <noscript>Für die Suche benötigst du JavaScript.</noscript>
    <form id="search" role="search" method="post" autocomplete="off">
        <label>Benutzername<input id="user" required maxlength="64" autocapitalize="none" spellcheck="false"></label>
        <label>API-Token<input id="token" type="password" required maxlength="512" autocomplete="off"></label>
        <label class="wide">Suchbegriff<input id="term" type="search" maxlength="100" aria-describedby="hint" spellcheck="false"></label>
        <span id="hint">Leer lassen, um alle URIs anzuzeigen.</span>
        <button type="submit">Suchen</button>
    </form>
    <p id="status" role="status" aria-atomic="true" tabindex="-1"></p>
    <ul id="items" aria-label="Suchergebnisse"></ul>
    <nav hidden aria-label="Ergebnisseiten">
        <button id="prev">Zurück</button><button id="next">Weiter</button>
    </nav>
</main>
</body>
</html>
