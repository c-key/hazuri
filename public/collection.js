'use strict';
const el = id => document.getElementById(id);
const nav = document.querySelector('nav');
let page = 1;
let active;
function reset() {
    active?.abort();
    el('items').replaceChildren();
    el('status').textContent = '';
    nav.hidden = true;
    page = 1;
}
function clearAll() {
    reset();
    el('search').reset();
}
async function load(target) {
    reset();
    const controller = active = new AbortController();
    el('status').textContent = 'Suche läuft …';
    try {
        const user = encodeURIComponent(el('user').value);
        if (user === '.' || user === '..') throw new Error();
        const response = await fetch(`/users/${user}/search`, {
            method: 'POST', credentials: 'omit', redirect: 'error', cache: 'no-store',
            signal: controller.signal,
            headers: {Authorization: `Bearer ${el('token').value}`, 'X-Page': String(target), 'X-Search': encodeURIComponent(el('term').value)}
        });
        if (controller.signal.aborted) return;
        if (response.status === 401) {
            el('status').textContent = 'Bitte Benutzername und Token prüfen.';
            return;
        }
        if (!response.ok) throw new Error();
        const data = await response.json();
        if (controller.signal.aborted) return;
        for (const uri of data.items) {
            const item = document.createElement('li');
            item.textContent = uri;
            el('items').append(item);
        }
        page = target;
        el('status').textContent = data.items.length ? `Seite ${page} · ${data.items.length} Einträge` : 'Keine Treffer.';
        el('prev').disabled = page === 1;
        el('next').disabled = !data.more;
        nav.hidden = page === 1 && !data.more;
    } catch {
        if (!controller.signal.aborted) el('status').textContent = 'Suche nicht verfügbar. Bitte Eingaben prüfen oder später erneut versuchen.';
    }
}
el('search').onsubmit = event => { event.preventDefault(); load(1); };
el('search').oninput = reset;
el('prev').onclick = () => load(page - 1);
el('next').onclick = () => load(page + 1);
el('clear').onclick = clearAll;
window.addEventListener('pagehide', clearAll);
