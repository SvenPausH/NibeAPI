/**
 * Datensicherung
 * assets/backup.js
 */
(function () {
    'use strict';
    const $ = (s, el) => (el || document).querySelector(s);
    const msg = $('#bkMsg');
    const dlg = $('#bkDialog');
    const LABELS = {
        nibe_settings: 'Einstellungen', nibe_device: 'Geräte', nibe_datenpunkte: 'Datenpunkte',
        nibe_datenpunkte_log: 'Historie', nibe_menuepunkte: 'Menüpunkte', nibe_notifications: 'Alarme',
        nibe_auswahl: 'Gespeicherte Auswahlen', nibe_regeln: 'Regeln', nibe_regel_log: 'Protokoll der Steuerung'
    };
    const CHUNK = 1024 * 1024;

    function el(tag, text, cls) {
        const n = document.createElement(tag);
        if (text !== undefined) n.textContent = text;
        if (cls) n.className = cls;
        return n;
    }

    function show(text, kind) {
        msg.hidden = false;
        msg.className = 'set-msg set-' + kind;
        msg.textContent = (kind === 'ok' ? '✔ ' : kind === 'err' ? '⚠ ' : '') + text;
        msg.scrollIntoView({ block: 'nearest' });
    }

    // Meldung nach dem Neuladen anzeigen
    function reload(text) {
        try { sessionStorage.setItem('bkMsg', text); } catch (e) { /* dann ohne Meldung */ }
        location.reload();
    }
    try {
        const t = sessionStorage.getItem('bkMsg');
        if (t) { sessionStorage.removeItem('bkMsg'); show(t, 'ok'); }
    } catch (e) { /* egal */ }

    async function post(action, data) {
        const fd = data instanceof FormData ? data : new FormData();
        if (!(data instanceof FormData)) Object.entries(data || {}).forEach(([k, v]) => fd.append(k, v));
        fd.set('action', action);
        fd.set('ajax', '1');
        fd.set('csrf', window.NIBE_CSRF);
        const r = await fetch('backup.php', { method: 'POST', body: fd });
        const text = await r.text();
        let res;
        try { res = JSON.parse(text); } catch (e) {
            throw new Error('Der Server hat nicht richtig geantwortet (HTTP ' + r.status + ').');
        }
        if (!res.ok) {
            const err = new Error(res.message || res.error || 'Unbekannter Fehler');
            err.passphrase = !!res.passphrase;
            throw err;
        }
        return res;
    }

    // Knöpfe während einer Aktion sperren
    async function busy(text, work) {
        const buttons = [...document.querySelectorAll('button, #bkFile')].filter(b => !b.disabled);
        buttons.forEach(b => { b.disabled = true; });
        show(text, 'info');
        try {
            return await work();
        } catch (e) {
            show(e.message, 'err');
        } finally {
            buttons.forEach(b => { b.disabled = false; });
        }
    }

    // Dialog: liefert true (OK) oder false (Abbrechen)
    function ask(title, body, okText) {
        $('#bkTitle').textContent = title;
        $('#bkBody').replaceChildren(...body);
        $('#bkOk').textContent = okText;
        $('#bkOk').disabled = $('#bkCancel').disabled = false;
        dlg.showModal();
        return new Promise(resolve => {
            const done = v => { dlg.onclose = null; dlg.close(); resolve(v); };
            $('#bkOk').onclick = () => done(true);
            $('#bkCancel').onclick = () => done(false);
            dlg.onclose = () => resolve(false);
            $('#bkBody').onkeydown = e => { if (e.key === 'Enter') { e.preventDefault(); done(true); } };
        });
    }

    // ------------------------------------------------------------------ Wiederherstellen

    async function openBackup(source) {
        let pass = '';
        for (;;) {
            try {
                return await post('open', Object.assign({ passphrase: pass }, source));
            } catch (e) {
                if (!e.passphrase) throw e;
                const p = el('p', pass === '' ? 'Diese Sicherung ist verschlüsselt.' : e.message);
                const input = el('input');
                input.type = 'password';
                input.autocomplete = 'off';
                input.setAttribute('aria-label', 'Passphrase der Sicherung');
                if (!await ask('Passphrase der Sicherung', [p, input], 'Öffnen')) return null;
                pass = input.value;
            }
        }
    }

    function preview(res) {
        const b = res.backup;
        const body = [el('p', 'Die Sicherung vom ' + b.date + ' ist in Ordnung (NibeAPI ' + b.version + ', ' + b.database + ').')];
        const table = el('table');
        const head = table.createTHead().insertRow();
        ['', 'jetzt', 'Sicherung'].forEach((t, i) => head.append(el('th', t, i ? 'num' : '')));
        const tb = table.createTBody();
        Object.keys(LABELS).forEach(t => {
            const row = tb.insertRow();
            row.append(el('td', LABELS[t]),
                el('td', (res.current[t] || 0).toLocaleString('de-DE'), 'num'),
                el('td', (b.counts[t] || 0).toLocaleString('de-DE'), 'num'));
        });
        body.push(table);
        body.push(el('p', 'Alle jetzigen Daten und Einstellungen werden ersetzt. Der jetzige Stand wird vorher automatisch gesichert.'));
        body.push(el('p', b.login
            ? 'Danach gilt die Anmeldung aus der Sicherung (Benutzer „' + b.login_user + '“).'
            : 'In der Sicherung ist die Anmeldung ausgeschaltet, danach ist NibeAPI ohne Passwort erreichbar.'));
        let off = null;
        if (b.control && b.rules_active > 0) {
            const l = el('label', undefined, 'bk-check');
            off = el('input');
            off.type = 'checkbox';
            l.append(off, el('span', 'Steuerung danach ausschalten. Wichtig, wenn die Sicherung von einem anderen Server stammt, der weiterläuft: '
                + 'Sonst steuern beide die Wärmepumpe (' + b.rules_active + ' aktive Regel' + (b.rules_active === 1 ? '' : 'n') + ').'));
            body.push(l);
        }
        return { body, off };
    }

    function restore(source, prepare) {
        return busy('Sicherung wird geprüft …', async () => {
            if (prepare) source = await prepare();
            const res = await openBackup(source);
            if (!res) { msg.hidden = true; return; }
            const p = preview(res);
            if (!await ask('Sicherung wiederherstellen', p.body, 'Wiederherstellen')) {
                msg.hidden = true;
                await post('cancel', { token: res.token });
                return;
            }
            show('Wiederherstellung läuft, bitte die Seite geöffnet lassen …', 'info');
            const r = await post('restore', { token: res.token, control_off: p.off && p.off.checked ? '1' : '0' });
            reload(r.message);
        });
    }

    async function upload(file) {
        let id = '';
        let offset = 0;
        do {
            const fd = new FormData();
            fd.append('id', id);
            fd.append('offset', offset);
            fd.append('part', file.slice(offset, offset + CHUNK), 'part');
            id = (await post('upload', fd)).id;
            offset = Math.min(offset + CHUNK, file.size);
            show('Hochladen: ' + Math.round(100 * offset / Math.max(1, file.size)) + ' %', 'info');
        } while (offset < file.size);
        return { upload: id };
    }

    const fileInput = $('#bkFile');
    if (!fileInput) return; // Sicherung nicht eingerichtet

    fileInput.addEventListener('change', () => {
        const f = fileInput.files[0];
        fileInput.value = '';
        if (f) restore(null, () => upload(f));
    });

    // ------------------------------------------------------------------ Liste

    $('#bkCreate').addEventListener('click', () => busy('Sicherung läuft …', async () => reload((await post('create')).message)));

    $('#bkList').addEventListener('click', async ev => {
        const btn = ev.target.closest('button[data-do]');
        if (!btn) return;
        const row = btn.closest('tr');
        const name = row.dataset.name;
        if (btn.dataset.do === 'open') {
            restore({ name });
        } else if (await ask('Sicherung löschen', [el('p', 'Die Sicherung vom ' + row.dataset.date
                + (row.dataset.where ? ' auf dem Server' : '') + ' endgültig löschen?')], 'Löschen')) {
            busy('Wird gelöscht …', async () => {
                await post('delete', { name, where: row.dataset.where || '' });
                reload('Sicherung gelöscht.');
            });
        }
    });

    const serverBtn = $('#bkServerFiles');
    if (serverBtn) {
        serverBtn.addEventListener('click', () => busy('Liste wird vom Server geholt …', async () => {
            const res = await post('server_files');
            document.querySelectorAll('#bkList tr[data-where]').forEach(r => r.remove());
            const local = new Set([...document.querySelectorAll('#bkList tr[data-name]')].map(r => r.dataset.name));
            const only = res.files.filter(f => !local.has(f.name));
            only.forEach(f => {
                const r = $('#bkList').insertRow();
                r.dataset.name = f.name;
                r.dataset.date = f.date;
                r.dataset.where = 'server';
                const act = el('td', undefined, 'bk-actions');
                [['open', 'Wiederherstellen', 'set-btn-test'], ['delete', 'Löschen', 'btn-reset']].forEach(([d, t, c]) => {
                    const b = el('button', t, c);
                    b.type = 'button';
                    b.dataset.do = d;
                    act.append(b, ' ');
                });
                r.append(el('td', f.date), el('td', 'auf dem Server' + (f.encrypted ? ' 🔒' : '')),
                    el('td', Math.max(1, Math.round(f.size / 1024)).toLocaleString('de-DE') + ' KB'), act);
            });
            show('Auf dem Server liegen ' + res.files.length + ' Sicherungen, davon ' + only.length + ' nur dort.', 'ok');
        }));
    }

    // ------------------------------------------------------------------ Datenbank wechseln

    const sw = $('#bkSwitch');
    if (sw) {
        sw.addEventListener('click', async () => {
            const d = sw.dataset;
            if (!await ask('Zu ' + d.label + ' wechseln', [
                el('p', 'NibeAPI sichert zuerst alles, überträgt die Daten nach ' + d.label + ' und stellt dann um. Bei einer großen Historie kann das '
                    + 'einige Minuten dauern.'),
                el('p', 'Klappt etwas nicht, bleibt es bei ' + d.from + '. Daten aus einem früheren Wechsel in ' + d.label
                    + ' werden ersetzt und vorher gesichert.')
            ], 'Jetzt wechseln')) return;
            busy('Die Daten werden übertragen, bitte die Seite geöffnet lassen …', async () =>
                reload((await post('switch', { to: d.to })).message));
        });
    }

    // ------------------------------------------------------------------ Einstellungen

    const auth = $('#svAuth');
    if (auth) {
        const toggle = () => document.querySelectorAll('[data-auth]').forEach(d => { d.hidden = d.dataset.auth !== auth.value; });
        auth.addEventListener('change', toggle);
        toggle();
    }

    async function testServer() {
        let res = await post('server_test');
        if (res.fingerprint) {
            const ok = await ask('Server bestätigen', [
                el('p', res.changed ? 'Achtung: Der Schlüssel des Servers hat sich geändert. Bestätige ihn nur, wenn du den Grund kennst.'
                    : 'Zu diesem Server besteht noch keine Verbindung. Er meldet sich mit diesem Fingerabdruck (MD5):'),
                el('p', res.fingerprint, 'bk-fp'),
                el('p', 'Zum Vergleichen auf dem Server ausführen:'),
                el('p', 'ssh-keyscan localhost 2>/dev/null | ssh-keygen -l -E md5 -f -', 'bk-fp')
            ], 'Stimmt, verbinden');
            if (!ok) throw new Error('Der Server wurde nicht bestätigt. Es wird nichts dorthin kopiert.');
            res = await post('server_test', { accept: res.fingerprint });
        }
        return res.message;
    }

    document.querySelectorAll('.bk-form').forEach(form => form.addEventListener('submit', ev => {
        ev.preventDefault();
        busy('Wird gespeichert …', async () => {
            const r = await post(form.dataset.action, new FormData(form));
            if (form.dataset.action === 'server' && form.elements.host.value.trim() !== '') {
                show('Verbindung wird getestet …', 'info');
                reload('Gespeichert. ' + await testServer());
            } else {
                reload(r.message);
            }
        });
    }));
})();
