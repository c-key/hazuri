<?php
declare(strict_types=1);
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
?>
<!doctype html>
<html lang="de"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Hazuri · Sammlung</title><link rel="stylesheet" href="/collection.css"><script defer src="/collection.js"></script>
<main><header><strong>Hazuri</strong><button type="button" id="clear">Alles leeren</button></header>
<h1>Meine Sammlung</h1><p>Durchsuche importierte URIs. Neue Einträge erscheinen nach dem nächsten Import.</p>
<form id="search" method="post" autocomplete="off">
<label>Benutzername<input id="user" required maxlength="64" autocapitalize="none" spellcheck="false"></label>
<label>API-Token<input id="token" type="password" required maxlength="512" autocomplete="off"></label>
<label class="wide">Suchbegriff<input id="term" type="search" maxlength="100" placeholder="Leer lassen für alle URIs" spellcheck="false"></label>
<button type="submit">Suchen</button></form>
<p id="status" role="status"></p><ul id="items"></ul>
<nav hidden><button id="prev">Zurück</button><button id="next">Weiter</button></nav></main></html>
