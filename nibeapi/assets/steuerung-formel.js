/**
 * Steuerung - Klammer-Darstellung der WENN-Bedingungen
 * assets/steuerung-formel.js
 *
 * Reine Anzeige, ausgewertet wird weiterhin in control-engine.php
 * (controlEvalConditions): UND bindet stärker als ODER.
 *  - Editor: mit UND verbundene Bedingungen stehen in einem gemeinsamen Kasten
 *  - Editor: darunter die ganze Bedingung als Formel mit Klammern
 *  - Regelliste: Klammern in der Spalte WENN
 */
(function () {
    'use strict';

    const rowsBox = document.getElementById('condRows');
    const ruleList = document.getElementById('ruleList');
    if (!rowsBox) return;

    const OP_LABEL = { '<': '<', '<=': '≤', '=': '=', '>=': '≥', '>': '>', '!=': '≠' };

    const formula = document.createElement('div');
    formula.className = 'ctl-formula';
    rowsBox.insertAdjacentElement('afterend', formula);

    function el(cls, text) {
        const s = document.createElement('span');
        s.className = cls;
        if (text !== undefined) s.textContent = text;
        return s;
    }

    /** Teilt Einträge in UND-Gruppen; jedes ODER beginnt eine neue Gruppe. */
    function groupBy(items, linkOf) {
        const groups = [];
        items.forEach((item, i) => {
            if (i === 0 || linkOf(item) === 'ODER') groups.push([]);
            groups[groups.length - 1].push(item);
        });
        return groups;
    }

    function field(row, sel) {
        const f = row.querySelector(sel);
        return f ? f.value.trim() : '';
    }

    function conditionSpan(row) {
        const id = field(row, '.c-point');
        const title = row.querySelector('.ctl-hint:not(.bad) b, .ctl-hint:not(.bad) strong');
        const name = title ? title.textContent.trim() : (id ? 'API-ID ' + id : '?');
        const op = field(row, '.c-op');
        const value = field(row, '.c-val').replace(/^-/, '−');

        const s = el('ctl-f-cond', name + ' ');
        // geschützte Leerzeichen: Vergleich und Wert bleiben in einer Zeile
        s.appendChild(el('ctl-f-cmp', (OP_LABEL[op] || op) + '\u00a0' + (value || '?')));
        return s;
    }

    function renderFormula(groups) {
        formula.textContent = '';
        formula.appendChild(el('ctl-f-label', 'So wird ausgewertet:'));
        const body = el('ctl-f-body');
        if (!groups.length) body.textContent = 'immer wahr (keine Bedingung)';

        groups.forEach((group, g) => {
            if (g > 0) body.append(' ', el('ctl-f-or', 'ODER'), ' ');
            const brackets = groups.length > 1 && group.length > 1;
            const part = el('ctl-f-group');
            if (brackets) part.append(el('ctl-f-br', '('), ' ');
            group.forEach((row, i) => {
                if (i > 0) part.append(' ', el('ctl-f-and', 'UND'), ' ');
                part.appendChild(conditionSpan(row));
            });
            if (brackets) part.append(' ', el('ctl-f-br', ')'));
            body.appendChild(part);
        });
        formula.appendChild(body);
    }

    function updateEditor() {
        const groups = groupBy(Array.from(rowsBox.querySelectorAll('.cond-row')), row => field(row, '.c-link'));
        const boxed = groups.length > 1;
        groups.forEach((group, g) => group.forEach((row, i) => {
            row.classList.toggle('grp', boxed);
            row.classList.toggle('grp-first', boxed && i === 0);
            row.classList.toggle('grp-last', boxed && i === group.length - 1);
            row.classList.toggle('grp-or', boxed && i === 0 && g > 0);
        }));
        renderFormula(groups);
    }

    /** Klammern in der Spalte WENN der Regelliste */
    function updateList() {
        ruleList.querySelectorAll('.ctl-card').forEach(card => {
            const link = card.querySelector('.ctl-col .ctl-link');
            if (!link) return;
            const lines = Array.from(link.closest('.ctl-col').children).filter(d => !d.classList.contains('ctl-col-h'));
            const linkOf = line => { const l = line.querySelector('.ctl-link'); return l ? l.textContent.trim() : ''; };
            const groups = groupBy(lines, linkOf);
            if (groups.length < 2) return;
            groups.filter(g => g.length > 1).forEach(g => {
                const l = g[0].querySelector('.ctl-link');
                if (l) l.after(' ', el('ctl-f-br', '('));
                else g[0].prepend(el('ctl-f-br', '('), ' ');
                g[g.length - 1].append(' ', el('ctl-f-br', ')'));
            });
        });
    }

    // Zeilen neu/entfernt, Name des Datenpunkts nachgeladen oder per Suche gewählt
    new MutationObserver(updateEditor).observe(rowsBox, { childList: true, subtree: true });
    rowsBox.addEventListener('input', updateEditor);
    rowsBox.addEventListener('change', updateEditor);
    updateEditor();

    if (ruleList) {
        // nur direkte Kinder beobachten: die eigenen Klammern lösen so nichts aus
        new MutationObserver(updateList).observe(ruleList, { childList: true });
        updateList();
    }
})();
