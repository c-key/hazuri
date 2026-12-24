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
async function load(target, paging = false) {
    reset();
    const controller = active = new AbortController();
    el('status').textContent = 'Suche läuft …';
    try {
        const user = encodeURIComponent(el('user').value);
        if (user === '.' || user === '..') throw new Error();
        const response = await fetch(`/users/${user}/search`, {
            method: 'POST', credentials: 'omit', redirect: 'error', cache: 'no-store',
            signal: controller.signal,
            headers: {Authorization: `Bearer ${el('token').value}`, 'X-Bookmark-Details': '1', 'X-Page': String(target), 'X-Search': encodeURIComponent(el('term').value)}
        });
        if (controller.signal.aborted) return;
        if (response.status === 401) {
            el('status').textContent = 'Bitte Benutzername und Token prüfen.';
            return;
        }
        if (!response.ok) throw new Error();
        const data = await response.json();
        if (controller.signal.aborted) return;
        for (const entry of data.items) {
            const item = document.createElement('li');
            if (typeof entry === 'string') {
                item.textContent = entry;
            } else {
                if (entry.title) {
                    const title = document.createElement('strong');
                    title.textContent = entry.title;
                    item.append(title, document.createElement('br'));
                }
                item.append(document.createTextNode(entry.url));
            }
            el('items').append(item);
        }
        page = target;
        el('status').textContent = data.items.length
            ? `Seite ${page} · ${data.items.length} ${data.items.length === 1 ? 'Eintrag' : 'Einträge'}`
            : (page > 1 ? 'Keine weiteren Einträge.' : el('term').value ? 'Keine Treffer. Versuche einen kürzeren Suchbegriff.' : 'Noch keine URIs importiert.');
        el('prev').disabled = page === 1;
        el('next').disabled = !data.more;
        nav.hidden = page === 1 && !data.more;
    } catch {
        if (!controller.signal.aborted) el('status').textContent = 'Suche nicht verfügbar. Bitte Eingaben prüfen oder später erneut versuchen.';
    } finally {
        if (!controller.signal.aborted && paging) el('status').focus();
    }
}
el('search').onsubmit = event => { event.preventDefault(); load(1); };
el('search').oninput = reset;
el('prev').onclick = () => load(page - 1, true);
el('next').onclick = () => load(page + 1, true);
el('clear').onclick = () => { clearAll(); el('user').focus(); };
window.addEventListener('pagehide', clearAll);
