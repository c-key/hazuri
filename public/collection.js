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
function tagEditor(entry, user, signal) {
    const editor = document.createElement('details');
    const summary = document.createElement('summary');
    const form = document.createElement('form');
    const label = document.createElement('label');
    const input = document.createElement('input');
    const save = document.createElement('button');
    const status = document.createElement('p');
    input.value = entry.tags.join(', ');
    input.maxLength = 1320;
    input.autocomplete = 'off';
    summary.textContent = input.value ? `Tags: ${input.value}` : 'Tags bearbeiten';
    label.append('Tags (durch Kommas trennen)', input);
    save.type = 'submit';
    save.textContent = 'Tags speichern';
    status.setAttribute('aria-live', 'polite');
    form.append(label, save, status);
    editor.append(summary, form);
    form.onsubmit = async event => {
        event.preventDefault();
        if (save.disabled || signal.aborted) return;
        save.disabled = input.disabled = true;
        status.textContent = 'Tags werden gespeichert …';
        try {
            const response = await fetch(`/users/${user}/tags`, {
                method: 'POST', credentials: 'omit', redirect: 'error', cache: 'no-store', signal,
                headers: {Authorization: `Bearer ${el('token').value}`, 'Content-Type': 'application/json'},
                body: JSON.stringify({url: entry.url, tags: input.value.split(',').map(tag => tag.trim()).filter(Boolean)})
            });
            if (signal.aborted) return;
            if (response.status === 400) {
                status.textContent = 'Bitte höchstens 20 gültige Tags mit je bis zu 64 UTF-8-Bytes eingeben.';
                return;
            }
            if (!response.ok) throw new Error();
            const { tags } = await response.json();
            if (signal.aborted) return;
            input.value = tags.join(', ');
            summary.textContent = input.value ? `Tags: ${input.value}` : 'Tags bearbeiten';
            status.textContent = 'Tags gespeichert.';
        } catch {
            if (!signal.aborted) status.textContent = 'Speichern nicht bestätigt. Bitte neu suchen und prüfen.';
        } finally {
            save.disabled = input.disabled = false;
        }
    };
    return editor;
}
function archiveControl(entry, user, signal) {
    const control = document.createElement('p');
    const button = document.createElement('button');
    const status = document.createElement('span');
    let pending = entry.archive.pending;
    button.type = 'button';
    status.setAttribute('aria-live', 'polite');
    const render = () => {
        button.textContent = pending ? 'Vormerkung zurückziehen' : 'Archivierung vormerken';
        status.textContent = pending ? ' Lokal vorgemerkt – nicht gesendet.' : '';
    };
    render();
    control.append(button, status);
    button.onclick = async () => {
        if (button.disabled || signal.aborted) return;
        const next = !pending;
        if (next && !window.confirm(`Diese URL lokal für die Wayback Machine vormerken?\n\n${entry.url}\n\nJetzt wird nichts gesendet. Bei einer späteren Übermittlung an das Internet Archive kann ein öffentlicher Snapshot entstehen. Bestätige nur, wenn die URL öffentlich und zur Weitergabe freigegeben ist.`)) return;
        button.disabled = true;
        try {
            const response = await fetch(`/users/${user}/archive`, {
                method: 'POST', credentials: 'omit', redirect: 'error', cache: 'no-store', signal,
                headers: {Authorization: `Bearer ${el('token').value}`, 'Content-Type': 'application/json'},
                body: JSON.stringify({url: entry.url, pending: next, confirmedPublic: next})
            });
            if (!response.ok) throw new Error();
            const data = await response.json();
            if (signal.aborted) return;
            if (data.pending !== next) throw new Error();
            pending = data.pending;
            render();
            if (!pending) status.textContent = ' Vormerkung zurückgezogen.';
        } catch {
            if (!signal.aborted) status.textContent = ' Änderung nicht bestätigt. Bitte neu suchen und prüfen.';
        } finally {
            button.disabled = false;
        }
    };
    return control;
}
function archiveDispatchControl(entry, user, signal, target) {
    const queued = entry.archive.dispatch?.state === 'queued';
    const button = document.createElement('button');
    const status = document.createElement('p');
    status.setAttribute('aria-live', 'polite');
    button.type = 'button';
    button.textContent = queued ? 'Wayback-Auftrag zurückziehen' : 'Wayback-Prüfung beauftragen';
    button.onclick = async () => {
        if (button.disabled || signal.aborted) return;
        if (!queued && !window.confirm(`Diese URL an das Internet Archive übermitteln?\n\n${entry.url}\n\nSchon die Prüfung auf einen vorhandenen Snapshot gibt diese URL weiter. Falls kein aktueller Snapshot vorliegt, kann ein neuer öffentlicher Snapshot angelegt werden. Bestätige nur, wenn die URL öffentlich und zur Weitergabe freigegeben ist.`)) return;
        button.disabled = true;
        try {
            const response = await fetch(`/users/${user}/archive-dispatch`, {
                method: 'POST', credentials: 'omit', redirect: 'error', cache: 'no-store', signal,
                headers: {Authorization: `Bearer ${el('token').value}`, 'Content-Type': 'application/json'},
                body: JSON.stringify({url: entry.url, pending: !queued, ...(!queued ? {confirmedSend: true} : {})})
            });
            if (!response.ok || (await response.json()).queued !== !queued) throw new Error();
            if (!signal.aborted) await load(target, true);
        } catch {
            if (!signal.aborted) status.textContent = 'Änderung nicht bestätigt. Bitte neu suchen und Auftragsstatus prüfen.';
        } finally {
            button.disabled = false;
        }
    };
    const control = document.createElement('div');
    control.append(button, status);
    return control;
}
function archiveDispatchStatus(entry) {
    const dispatch = entry.archive?.dispatch;
    if (!dispatch) return null;
    const text = new Map([
        ['queued', 'Zur Übermittlung eingereiht.'],
        ['sending', 'Übermittlung begonnen; Ergebnis noch offen.'],
        ['captured', 'Snapshot bestätigt.'],
        ['unconfirmed', 'Snapshot nicht bestätigt. Kein automatischer Neuversuch.'],
        ['blocked', 'Nicht übermittelt: Die URL hat sich geändert oder ist nicht zulässig.']
    ]).get(dispatch.state);
    if (!text) return null;
    const status = document.createElement('p');
    status.textContent = text;
    if (dispatch.state === 'captured' && entry.archive.eligible && /^[0-9]{14}$/.test(dispatch.capturedAt)) {
        const link = document.createElement('a');
        link.href = `https://web.archive.org/web/${dispatch.capturedAt}/${entry.url}`;
        link.rel = 'noreferrer';
        link.textContent = 'Snapshot öffnen';
        status.append(' ', link);
    }
    return status;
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
                if (Array.isArray(entry.tags)) item.append(tagEditor(entry, user, controller.signal));
                if (entry.archive?.eligible || entry.archive?.pending) item.append(archiveControl(entry, user, controller.signal));
                const dispatchStatus = archiveDispatchStatus(entry);
                if (dispatchStatus) item.append(dispatchStatus);
                if (data.archiveDispatchEnabled === true && entry.archive &&
                    (entry.archive.dispatch?.state === 'queued' || (entry.archive.eligible && !entry.archive.dispatch))) {
                    item.append(archiveDispatchControl(entry, user, controller.signal, target));
                }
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
