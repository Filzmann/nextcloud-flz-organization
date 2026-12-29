/**
 * Organization Services Admin JavaScript
 *
 * Vanilla JS (kein jQuery-Global — Nextcloud stellt window.jQuery nicht mehr
 * bereit; 2026-12-29 gegen DDEV verifiziert). Registriert:
 * - Formular-Hilfen (CSRF-Requesttoken, Submit-Feedback, Enter-Navigation)
 * - Drag'n'Drop-Sortierung der Rollentabelle (#roles-tbody)
 */

(function(window, document, undefined) {
    'use strict';

    function ready(fn) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn);
        } else {
            fn();
        }
    }

    ready(function() {
        initFormHandlers();
        initRolesTable();
    });

    function initFormHandlers() {
        var token = (window.OC && window.OC.requestToken) || '';
        var forms = document.querySelectorAll('form');
        for (var i = 0; i < forms.length; i++) {
            bindForm(forms[i], token);
        }
        var fields = document.querySelectorAll('input, select, textarea');
        for (var j = 0; j < fields.length; j++) {
            bindEnterNavigation(fields[j]);
        }
    }

    function bindForm(form, token) {
        if (!form.querySelector('input[name="requesttoken"]') && token) {
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'requesttoken';
            input.value = token;
            form.appendChild(input);
        }
        if (form.dataset.flzOrgBound) {
            return;
        }
        form.dataset.flzOrgBound = '1';
        form.addEventListener('submit', function() {
            var groups = form.querySelectorAll('.form-group');
            for (var g = 0; g < groups.length; g++) {
                groups[g].classList.remove('has-error');
            }
            var errors = form.querySelectorAll('.error-message');
            for (var e = 0; e < errors.length; e++) {
                errors[e].remove();
            }
        });
    }

    function bindEnterNavigation(field) {
        if (field.dataset.flzOrgKeyBound) {
            return;
        }
        field.dataset.flzOrgKeyBound = '1';
        field.addEventListener('keydown', function(e) {
            if (e.key !== 'Enter') {
                return;
            }
            if (this.tagName === 'TEXTAREA' || this.type === 'textarea') {
                return;
            }
            // Das Umbenennen-Feld der Rollentabelle behandelt Enter selbst (Speichern).
            if (this.closest && this.closest('.role-rename-edit')) {
                return;
            }
            // Naechstes Eingabefeld innerhalb desselben Formulars fokussieren.
            var form = this.closest('form');
            var items = form ? form.querySelectorAll('input, select, textarea, button') : [];
            var idx = Array.prototype.indexOf.call(items, this);
            var next = idx >= 0 ? items[idx + 1] : null;
            if (next) {
                next.focus();
                if (next.tagName === 'BUTTON') {
                    next.click();
                }
            }
        });
    }

    /**
     * Editierbare Rollentabelle: Zeilen per Drag'n'Drop am Griff oder per
     * Pfeiltasten (Griff fokussiert) neu sortieren. Nach jeder Verschiebung
     * werden data-index/aria-rowindex und die sortOrder-Eingaben renummeriert
     * (10, 20, 30, ...), damit die Reihenfolge mit dem Formular persistiert wird.
     */
    function initRolesTable() {
        var tbody = typeof document.getElementById === 'function' ? document.getElementById('roles-tbody') : null;
        if (!tbody || tbody.dataset.flzOrgBound) {
            return;
        }
        tbody.dataset.flzOrgBound = '1';
        var draggedRow = null;
        var lastOver = null;
        var statusEl = typeof document.getElementById === 'function' ? document.getElementById('roles-table-status') : null;
        var table = tbody && tbody.closest ? tbody.closest('table') : null;
        var saveUrl = table && table.getAttribute ? table.getAttribute('data-save-url') : null;
        var addUrl = table && table.getAttribute ? table.getAttribute('data-add-url') : null;
        var deleteUrl = table && table.getAttribute ? table.getAttribute('data-delete-url') : null;

        function tr(text) {
            return (window.t && typeof window.t === 'function') ? window.t('flz_organization', text) : text;
        }

        function say(text) {
            if (statusEl) {
                statusEl.textContent = text;
            }
        }

        /**
         * Sicherheitsabfrage vor dem Umbenennen einer Nextcloud-Gruppe: Bei externer
         * Verwaltung (z. B. LDAP) kann das Umbenennen kollidieren. OC.dialogs.confirm
         * wenn verfügbar, sonst window.confirm, sonst Durchgriff.
         */
        function confirmAction(message, onYes) {
            if (window.OC && window.OC.dialogs && typeof window.OC.dialogs.confirm === 'function') {
                window.OC.dialogs.confirm(message, tr('Sicherheitsabfrage'), function(ok) { if (ok) { onYes(); } });
            } else if (typeof window.confirm === 'function') {
                if (window.confirm(message)) { onYes(); }
            } else {
                onYes();
            }
        }

        /** Aktuellen Anzeigenamen der gewählten Gruppe einer Zeile. */
        function currentGroupDisplayName(row) {
            var select = row.querySelector('select[name$="[groupId]"]');
            if (select && select.options && select.selectedIndex >= 0) {
                var opt = select.options[select.selectedIndex];
                return opt.getAttribute('data-display-name') || opt.textContent;
            }
            return '';
        }

        /**
         * Autosave einzelner Felder an den Admin-Endpunkt (CSRF via requesttoken).
         * params: roleKey, field, value, optional order (Array von Rollenschlüsseln).
         */
        function postField(params) {
            return postTo(saveUrl, params);
        }

        /**
         * Generischer POST an einen Admin-Endpunkt (CSRF via requesttoken).
         * params: einfache Schlüssel/Werte; Arrays werden als key[] appended.
         */
        function postTo(url, params) {
            if (!url || typeof window.fetch !== 'function') {
                return Promise.resolve({ ok: false, status: 0, body: { success: false, errors: ['no-url'] } });
            }
            var token = (window.OC && window.OC.requestToken) || '';
            var body = new URLSearchParams();
            for (var key in params) {
                if (!Object.prototype.hasOwnProperty.call(params, key)) {
                    continue;
                }
                var value = params[key];
                if (Object.prototype.toString.call(value) === '[object Array]') {
                    for (var i = 0; i < value.length; i++) {
                        body.append(key + '[]', value[i]);
                    }
                } else {
                    body.append(key, value == null ? '' : String(value));
                }
            }
            body.append('requesttoken', token);
            return window.fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'requesttoken': token,
                    'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                    'Accept': 'application/json'
                },
                body: body.toString()
            }).then(function(r) {
                return r.json().then(function(j) {
                    return { ok: r.ok, status: r.status, body: j };
                });
            });
        }

        function autosave(row, field, value, onDone) {
            var fieldEl = row.querySelector('[name$="[' + field + ']"]');
            if (fieldEl && fieldEl.classList) {
                fieldEl.classList.add('saving');
            }
            postField({ roleKey: row.getAttribute('data-role-key'), field: field, value: value }).then(function(res) {
                if (fieldEl && fieldEl.classList) {
                    fieldEl.classList.remove('saving');
                }
                if (res.ok && res.body && res.body.success) {
                    if (field === 'roleKey' && res.body.roleKey) {
                        row.setAttribute('data-role-key', res.body.roleKey);
                    }
                    say(tr('Änderung gespeichert'));
                    if (onDone) { onDone(true, res); }
                } else {
                    var msg = (res.body && res.body.errors && res.body.errors[0]) || tr('Fehler beim Speichern');
                    if (fieldEl && fieldEl.classList) {
                        fieldEl.classList.add('save-error');
                    }
                    say(msg);
                    if (onDone) { onDone(false, res); }
                }
            }).catch(function() {
                if (fieldEl && fieldEl.classList) {
                    fieldEl.classList.remove('saving');
                    fieldEl.classList.add('save-error');
                }
                say(tr('Fehler beim Speichern'));
                if (onDone) { onDone(false, null); }
            });
        }

        function autosaveOrder(onDone) {
            if (!saveUrl) {
                if (onDone) { onDone(); }
                return;
            }
            var keys = [];
            var rows = roleRows();
            for (var i = 0; i < rows.length; i++) {
                keys.push(rows[i].getAttribute('data-role-key'));
            }
            postField({ roleKey: '', field: 'order', value: '', order: keys }).then(function(res) {
                if (res.ok && res.body && res.body.success) {
                    say(tr('Reihenfolge gespeichert'));
                } else {
                    var msg = (res.body && res.body.errors && res.body.errors[0]) || tr('Fehler beim Speichern');
                    say(msg);
                }
                if (onDone) { onDone(); }
            }).catch(function() {
                say(tr('Fehler beim Speichern'));
                if (onDone) { onDone(); }
            });
        }

        function setRenaming(row, on) {
            var view = row.querySelector('.role-group-view');
            var edit = row.querySelector('.role-rename-edit');
            if (!view || !edit) {
                return;
            }
            if (on) {
                view.hidden = true;
                edit.hidden = false;
                var input = edit.querySelector('input.role-group-display-name');
                if (input) {
                    input.focus();
                    if (input.select) { input.select(); }
                }
            } else {
                edit.hidden = true;
                view.hidden = false;
            }
        }

        function roleRows() {
            return tbody.querySelectorAll('tr.role-row');
        }

        function rowOf(el) {
            return el && el.closest ? el.closest('tr.role-row') : null;
        }

        function announce(row) {
            if (!statusEl) {
                return;
            }
            var position = Array.prototype.indexOf.call(roleRows(), row) + 1;
            var template = statusEl.getAttribute('data-announce-template') || '';
            statusEl.textContent = template.replace('{{position}}', String(position));
        }

        function renumberRows() {
            var rows = roleRows();
            for (var i = 0; i < rows.length; i++) {
                rows[i].setAttribute('data-index', String(i));
                rows[i].setAttribute('aria-rowindex', String(i + 1));
                var sortInput = rows[i].querySelector('input.role-sort-order');
                if (sortInput) {
                    sortInput.value = String((i + 1) * 10);
                }
            }
        }

        function moveRow(row, refRow, after) {
            if (!row || !refRow || row === refRow) {
                return false;
            }
            var ref = after ? refRow.nextSibling : refRow;
            if (ref === row) {
                ref = row.nextSibling;
            }
            tbody.insertBefore(row, ref);
            renumberRows();
            announce(row);
            autosaveOrder();
            return true;
        }

        function clearDropIndicators() {
            var rows = roleRows();
            for (var i = 0; i < rows.length; i++) {
                rows[i].classList.remove('drag-over-before');
                rows[i].classList.remove('drag-over-after');
            }
        }

        function cleanupDrag() {
            if (draggedRow) {
                draggedRow.classList.remove('dragging');
            }
            draggedRow = null;
            lastOver = null;
            clearDropIndicators();
        }

        function onDragStart(e) {
            var row = rowOf(e.target);
            if (!row) {
                return;
            }
            draggedRow = row;
            row.classList.add('dragging');
            if (e.dataTransfer) {
                e.dataTransfer.effectAllowed = 'move';
                try {
                    e.dataTransfer.setData('text/plain', 'role-row');
                } catch (err) {
                    // dataTransfer.setData kann in eingeschränkten Umgebungen fehlen — Drag funktioniert trotzdem.
                }
            }
        }

        function onDragOver(e) {
            if (!draggedRow) {
                return;
            }
            e.preventDefault();
            var row = rowOf(e.target);
            if (!row || row === draggedRow) {
                return;
            }
            if (e.dataTransfer) {
                e.dataTransfer.dropEffect = 'move';
            }
            var after = false;
            if (typeof e.clientY === 'number' && row.getBoundingClientRect) {
                var rect = row.getBoundingClientRect();
                after = e.clientY > rect.top + rect.height / 2;
            }
            clearDropIndicators();
            row.classList.add(after ? 'drag-over-after' : 'drag-over-before');
            lastOver = { row: row, after: after };
        }

        function onDrop(e) {
            if (!draggedRow) {
                return;
            }
            e.preventDefault();
            var row = rowOf(e.target);
            var target = row ? { row: row, after: lastOver && lastOver.row === row ? lastOver.after : false } : null;
            if (target) {
                moveRow(draggedRow, target.row, target.after);
            }
            cleanupDrag();
        }

        function onKeyDown(e) {
            if (e.key !== 'ArrowUp' && e.key !== 'ArrowDown') {
                return;
            }
            var row = rowOf(e.target);
            if (!row) {
                return;
            }
            e.preventDefault();
            var rows = roleRows();
            var idx = Array.prototype.indexOf.call(rows, row);
            var moved = false;
            if (e.key === 'ArrowUp' && idx > 0) {
                moved = moveRow(row, rows[idx - 1], false);
            } else if (e.key === 'ArrowDown' && idx >= 0 && idx < rows.length - 1) {
                moved = moveRow(row, rows[idx + 1], true);
            }
            // Verschieben per insertBefore kann den Fokus verlieren — Griff wieder fokussieren.
            if (moved && e.target && typeof e.target.focus === 'function' && document.activeElement !== e.target) {
                e.target.focus();
            }
        }

        function rowFieldValue(row, field) {
            var el = row.querySelector('[name$="[' + field + ']"]');
            return el ? el.value : '';
        }

        /**
         * Erste Änderung an einer neuen (noch nicht persistierten) Zeile legt die
         * Rolle serverseitig an (POST addUrl) und schreibt den zurückgemeldeten
         * Rollenschlüssel in die Zeile um.
         */
        function persistNewRow(row, field, value, onDone) {
            // Sperre gegen parallele Anlage derselben neuen Zeile (z. B. schnelles
            // Ausfüllen mehrerer Felder): Folgeänderung wird nachgereicht.
            if (row.getAttribute('data-new-pending') === '1') {
                row.__pendingChange = { field: field, value: value, onDone: onDone };
                return;
            }
            row.setAttribute('data-new-pending', '1');
            var tempKey = row.getAttribute('data-role-key') || '';
            var finish = function() {
                row.removeAttribute('data-new-pending');
                var pending = row.__pendingChange;
                row.__pendingChange = null;
                if (pending) {
                    autosaveOrCreate(row, pending.field, pending.value, pending.onDone);
                }
            };
            var params = {
                roleKey: rowFieldValue(row, 'roleKey'),
                label: rowFieldValue(row, 'label'),
                shortLabel: rowFieldValue(row, 'shortLabel'),
                groupId: rowFieldValue(row, 'groupId')
            };
            if (field && field !== 'groupDisplayName') {
                params[field] = value;
            }
            postTo(addUrl, params).then(function(res) {
                if (res.ok && res.body && res.body.success && res.body.roleKey) {
                    var realKey = res.body.roleKey;
                    var named = row.querySelectorAll('input, select');
                    for (var i = 0; i < named.length; i++) {
                        var name = named[i].getAttribute('name') || '';
                        if (name.indexOf('[' + tempKey + ']') !== -1) {
                            named[i].setAttribute('name', name.replace('[' + tempKey + ']', '[' + realKey + ']'));
                        }
                    }
                    row.setAttribute('data-role-key', realKey);
                    row.removeAttribute('data-new');
                    renumberRows();
                    say(tr('Rolle hinzugefügt'));
                    // onDone wird nur zusammen mit field='groupDisplayName' übergeben (renameSave);
                    // danach läuft der Wert über autosave in denselben onDone-Callback.
                    if (field === 'groupDisplayName') {
                        autosave(row, field, value, onDone);
                    }
                    finish();
                } else {
                    var msg = (res.body && res.body.errors && res.body.errors[0]) || tr('Fehler beim Speichern');
                    var fieldEl = row.querySelector('[name$="[' + (field || 'label') + ']"]');
                    if (fieldEl && fieldEl.classList) {
                        fieldEl.classList.add('save-error');
                    }
                    say(msg);
                    if (onDone) { onDone(false, res); }
                    finish();
                }
            }).catch(function() {
                say(tr('Fehler beim Speichern'));
                if (onDone) { onDone(false, null); }
                finish();
            });
        }

        // Autosave: neue Zeile zuerst anlegen, sonst Feld direkt speichern.
        function autosaveOrCreate(row, field, value, onDone) {
            if (row.getAttribute('data-new') === '1') {
                persistNewRow(row, field, value, onDone);
                return;
            }
            autosave(row, field, value, onDone);
        }

        /** Zweistufige Sicherheitsabfrage am Löschen-Button (erster Klick armt, zweiter löscht). */
        function bindDeleteButton(row, btn) {
            var armed = false;
            var timer = null;
            var label = btn.getAttribute('aria-label') || '';
            function disarm() {
                armed = false;
                btn.classList.remove('armed');
                btn.textContent = '';
                btn.setAttribute('aria-label', label);
                if (timer !== null && typeof clearTimeout === 'function') {
                    clearTimeout(timer);
                }
                timer = null;
            }
            btn.addEventListener('click', function() {
                if (!armed) {
                    armed = true;
                    btn.classList.add('armed');
                    btn.textContent = '!';
                    btn.setAttribute('aria-label', tr('Löschen bestätigen'));
                    if (typeof setTimeout === 'function') {
                        timer = setTimeout(disarm, 5000);
                    }
                    return;
                }
                disarm();
                if (row.getAttribute('data-new') === '1') {
                    // Noch nicht serverseitig angelegt — Zeile einfach entfernen.
                    row.remove();
                    renumberRows();
                    say(tr('Rolle gelöscht'));
                    return;
                }
                postTo(deleteUrl, { roleKey: row.getAttribute('data-role-key') }).then(function(res) {
                    if (res.ok && res.body && res.body.success) {
                        row.remove();
                        renumberRows();
                        // Erst nach der Order-Neunummerierung melden, damit die
                        // Erfolgsmeldung nicht überschrieben wird.
                        autosaveOrder(function() { say(tr('Rolle gelöscht')); });
                    } else {
                        say((res.body && res.body.errors && res.body.errors[0]) || tr('Fehler beim Speichern'));
                    }
                }).catch(function() {
                    say(tr('Fehler beim Speichern'));
                });
            });
            btn.addEventListener('blur', function() { if (armed) { disarm(); } });
            btn.addEventListener('keydown', function(e) { if (e.key === 'Escape' && armed) { disarm(); } });
        }

        /** Baut eine neue, noch nicht persistierte Zeile (temp. Schlüssel new_N). */
        function buildNewRow() {
            var tempKey = 'new_' + (++newRowCounter);
            var row = document.createElement('tr');
            row.setAttribute('class', 'role-row');
            row.setAttribute('data-role-key', tempKey);
            row.setAttribute('data-new', '1');

            var dragCell = row.appendChild(document.createElement('td'));
            dragCell.setAttribute('class', 'role-drag-cell');
            var handle = dragCell.appendChild(document.createElement('button'));
            handle.setAttribute('type', 'button');
            handle.setAttribute('class', 'role-drag-handle');
            handle.setAttribute('draggable', 'true');
            handle.setAttribute('aria-label', tr('Rolle in der Sortierreihenfolge verschieben'));

            var labelCell = row.appendChild(document.createElement('td'));
            var labelInput = labelCell.appendChild(document.createElement('input'));
            labelInput.setAttribute('type', 'text');
            labelInput.setAttribute('name', 'data[roles][' + tempKey + '][label]');
            labelInput.setAttribute('maxlength', '120');
            labelInput.setAttribute('aria-label', tr('Bezeichnung'));

            var shortCell = row.appendChild(document.createElement('td'));
            var shortInput = shortCell.appendChild(document.createElement('input'));
            shortInput.setAttribute('type', 'text');
            shortInput.setAttribute('name', 'data[roles][' + tempKey + '][shortLabel]');
            shortInput.setAttribute('maxlength', '120');
            shortInput.setAttribute('aria-label', tr('Kurzbezeichnung'));

            var groupCell = row.appendChild(document.createElement('td'));
            groupCell.setAttribute('class', 'role-group-cell');
            var view = groupCell.appendChild(document.createElement('div'));
            view.setAttribute('class', 'role-group-view');
            var select = view.appendChild(document.createElement('select'));
            select.setAttribute('name', 'data[roles][' + tempKey + '][groupId]');
            select.setAttribute('aria-label', tr('Gruppe'));
            var emptyOpt = select.appendChild(document.createElement('option'));
            emptyOpt.setAttribute('value', '');
            emptyOpt.textContent = tr('Bitte Gruppe wählen …');
            select.selectedIndex = 0;
            var firstRow = roleRows()[0] || null;
            var firstSelect = firstRow ? firstRow.querySelector('select[name$="[groupId]"]') : null;
            if (firstSelect && firstSelect.options) {
                for (var i = 0; i < firstSelect.options.length; i++) {
                    var src = firstSelect.options[i];
                    if ((src.getAttribute('value') || '') === '') {
                        continue;
                    }
                    var opt = select.appendChild(document.createElement('option'));
                    opt.setAttribute('value', src.getAttribute('value') || '');
                    opt.setAttribute('data-display-name', src.getAttribute('data-display-name') || src.textContent);
                    opt.textContent = src.textContent;
                }
            }
            var renameBtn = view.appendChild(document.createElement('button'));
            renameBtn.setAttribute('type', 'button');
            renameBtn.setAttribute('class', 'role-rename-button icon-rename');
            renameBtn.setAttribute('aria-label', tr('Ausgewählte Gruppe umbenennen'));
            var edit = groupCell.appendChild(document.createElement('div'));
            edit.setAttribute('class', 'role-rename-edit');
            edit.hidden = true;
            var renameInput = edit.appendChild(document.createElement('input'));
            renameInput.setAttribute('type', 'text');
            renameInput.setAttribute('class', 'role-group-display-name');
            renameInput.setAttribute('name', 'data[roles][' + tempKey + '][groupDisplayName]');
            renameInput.setAttribute('maxlength', '255');
            renameInput.setAttribute('aria-label', tr('Gruppenname (in Nextcloud umbenennen)'));
            var renameSave = edit.appendChild(document.createElement('button'));
            renameSave.setAttribute('type', 'button');
            renameSave.setAttribute('class', 'role-rename-save icon-checkmark');
            renameSave.setAttribute('aria-label', tr('Gruppenname speichern'));

            var keyCell = row.appendChild(document.createElement('td'));
            keyCell.setAttribute('class', 'role-key-cell');
            var keyInput = keyCell.appendChild(document.createElement('input'));
            keyInput.setAttribute('type', 'text');
            keyInput.setAttribute('name', 'data[roles][' + tempKey + '][roleKey]');
            keyInput.setAttribute('maxlength', '64');
            keyInput.setAttribute('aria-label', tr('Rollenschlüssel'));

            var sortCell = row.appendChild(document.createElement('td'));
            sortCell.setAttribute('hidden', 'hidden');
            var sortInput = sortCell.appendChild(document.createElement('input'));
            sortInput.setAttribute('type', 'hidden');
            sortInput.setAttribute('class', 'role-sort-order');
            sortInput.setAttribute('name', 'data[roles][' + tempKey + '][sortOrder]');

            var deleteCell = row.appendChild(document.createElement('td'));
            deleteCell.setAttribute('class', 'role-delete-cell');
            var deleteBtn = deleteCell.appendChild(document.createElement('button'));
            deleteBtn.setAttribute('type', 'button');
            deleteBtn.setAttribute('class', 'role-delete-button icon-delete');
            deleteBtn.setAttribute('aria-label', tr('Rolle löschen (die Nextcloud-Gruppe bleibt erhalten)'));

            return row;
        }

        function bindRow(row) {
            var handle = row.querySelector('.role-drag-handle');
            row.addEventListener('dragenter', onDragOver);
            row.addEventListener('dragover', onDragOver);
            row.addEventListener('drop', onDrop);
            if (handle) {
                handle.addEventListener('dragstart', onDragStart);
                handle.addEventListener('dragend', cleanupDrag);
                handle.addEventListener('keydown', onKeyDown);
            }
            // Autosave: Textfelder und Gruppen-Auswahl speichern beim Verlassen (change).
            var autoFields = ['label', 'shortLabel', 'roleKey', 'groupId'];
            for (var f = 0; f < autoFields.length; f++) {
                (function(field) {
                    var el = row.querySelector('[name$="[' + field + ']"]');
                    if (!el) {
                        return;
                    }
                    el.addEventListener('change', function() {
                        if (field === 'groupId') {
                            // Anzeigename des Umbenennen-Felds an die neue Auswahl anpassen.
                            var opt = el.options && el.selectedIndex >= 0 ? el.options[el.selectedIndex] : null;
                            var renameInput = row.querySelector('input.role-group-display-name');
                            if (opt && renameInput) {
                                renameInput.value = opt.getAttribute('data-display-name') || opt.textContent;
                            }
                        }
                        autosaveOrCreate(row, field, el.value);
                    });
                    el.addEventListener('input', function() {
                        el.classList.remove('save-error');
                    });
                })(autoFields[f]);
            }
            // Umbenennen-Modus: Stift zeigt statt des Dropdowns das Eingabefeld mit Speicher-Icon.
            var renameBtn = row.querySelector('.role-rename-button');
            var renameSave = row.querySelector('.role-rename-save');
            var renameInput = row.querySelector('input.role-group-display-name');
            if (renameBtn) {
                renameBtn.addEventListener('click', function() {
                    setRenaming(row, true);
                });
            }
            if (renameSave && renameInput) {
                renameSave.addEventListener('click', function() {
                    var newName = renameInput.value;
                    var current = currentGroupDisplayName(row);
                    var doSave = function() {
                        autosaveOrCreate(row, 'groupDisplayName', newName, function(ok) {
                            if (!ok) {
                                return;
                            }
                            var select = row.querySelector('select[name$="[groupId]"]');
                            if (select && select.options && select.selectedIndex >= 0) {
                                var opt = select.options[select.selectedIndex];
                                opt.setAttribute('data-display-name', newName);
                                opt.textContent = newName;
                            }
                            setRenaming(row, false);
                        });
                    };
                    // Sicherheitsabfrage: extern verwaltete Gruppen (z. B. LDAP) können kollidieren.
                    if (newName.trim() !== '' && newName !== current) {
                        var msg = tr('Die Gruppe {group} wird in Nextcloud umbenannt. Wird die Gruppe extern verwaltet (z. B. per LDAP oder andere Synchronisation), kann das Umbenennen Konflikte mit der externen Verwaltung verursachen. Trotzdem umbenennen?')
                            .replace('{group}', current || row.getAttribute('data-role-key') || '');
                        confirmAction(msg, doSave);
                    } else {
                        doSave();
                    }
                });
                renameInput.addEventListener('keydown', function(e) {
                    if (e.key === 'Escape') {
                        setRenaming(row, false);
                    } else if (e.key === 'Enter') {
                        e.preventDefault();
                        if (renameSave) { renameSave.click(); }
                    }
                });
            }
            var deleteBtn = row.querySelector('.role-delete-button');
            if (deleteBtn) {
                bindDeleteButton(row, deleteBtn);
            }
        }

        var newRowCounter = 0;
        var rows = roleRows();
        for (var i = 0; i < rows.length; i++) {
            bindRow(rows[i]);
        }

        // Zeile hinzufügen: neue leere Zeile clientseitig einhängen; das erste
        // Ausfüllen eines Feldes legt die Rolle serverseitig an (POST addUrl).
        var addBtn = typeof document.querySelector === 'function' ? document.querySelector('.role-add-button') : null;
        if (addBtn) {
            addBtn.addEventListener('click', function() {
                var row = buildNewRow();
                tbody.appendChild(row);
                bindRow(row);
                renumberRows();
                announce(row);
                var labelInput = row.querySelector('[name$="[label]"]');
                if (labelInput) {
                    labelInput.focus();
                }
            });
        }
    }

    // Expose API for other scripts
    window.FlzOrganizationAdmin = {
        init: function() {
            initFormHandlers();
            initRolesTable();
        }
    };

})(window, document);
