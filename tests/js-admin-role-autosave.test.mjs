/**
 * Verhaltenstests für Autosave und Umbenennen-Modus der Rollentabelle in js/admin.js.
 *
 * Lädt den unveränderten Produktivcode js/admin.js per node:vm (echte DOM-
 * Harness, siehe tests/js/dom-harness.mjs) mit gestubbtem window.fetch und
 * treibt die registrierten Handler über echte Events (change/click/keydown/drop).
 * Behauptet werden die an den Endpunkt gesendeten POST-Daten (Feld, Wert,
 * requesttoken) sowie sichtbare Zustände (hidden der Ansicht/Bearbeitung,
 * Status-Ansage, aktualisierte Option).
 */
import path from 'node:path'
import process from 'node:process'
import { Document, El, loadScript, makeSandbox } from './js/dom-harness.mjs'

const root = path.resolve(import.meta.dirname, '..')
const adminJs = path.join(root, 'js', 'admin.js')

function buildFullRolesTable(document, roleKeys, groups)
{
    const form = document.appendChild(new El('form'))
    const wrapper = form.appendChild(new El('div', { class: 'table-wrapper' }))
    const table = wrapper.appendChild(new El('table', { id: 'roles-table', class: 'roles-table', 'data-save-url': '/admin/organization/role-field', 'data-add-url': '/admin/organization/role-add', 'data-delete-url': '/admin/organization/role-delete' }))
    const tbody = table.appendChild(new El('tbody', { id: 'roles-tbody' }))
    const rows = {}
    for (const key of roleKeys)
    {
        const row = tbody.appendChild(new El('tr', { class: 'role-row', 'data-role-key': key }))
        const dragCell = row.appendChild(new El('td', { class: 'role-drag-cell' }))
        dragCell.appendChild(new El('button', { type: 'button', class: 'role-drag-handle', draggable: 'true' }))
        const labelCell = row.appendChild(new El('td'))
        labelCell.appendChild(new El('input', { type: 'text', name: `roles[${key}][label]` }))
        const shortCell = row.appendChild(new El('td'))
        shortCell.appendChild(new El('input', { type: 'text', name: `roles[${key}][shortLabel]` }))
        const keyCell = row.appendChild(new El('td'))
        keyCell.appendChild(new El('input', { type: 'text', name: `roles[${key}][roleKey]` }))
        const groupCell = row.appendChild(new El('td'))
        const view = groupCell.appendChild(new El('div', { class: 'role-group-view' }))
        const select = view.appendChild(new El('select', { name: `roles[${key}][groupId]` }))
        for (const gid of groups)
        {
            const opt = select.appendChild(new El('option', { value: gid, 'data-display-name': `Name von ${gid}` }))
            opt.textContent = `Name von ${gid}`
            if (gid === groups[0])
            {
                select.selectedIndex = select.options.indexOf(opt)
            }
        }
        view.appendChild(new El('button', { type: 'button', class: 'role-rename-button icon-rename' }))
        const edit = groupCell.appendChild(new El('div', { class: 'role-rename-edit', hidden: 'hidden' }))
        edit.hidden = true
        const renameInput = edit.appendChild(new El('input', { type: 'text', class: 'role-group-display-name', name: `roles[${key}][groupDisplayName]` }))
        renameInput.value = `Name von ${groups[0]}`
        edit.appendChild(new El('button', { type: 'button', class: 'role-rename-save icon-checkmark' }))
        const sortCell = row.appendChild(new El('td'))
        sortCell.appendChild(new El('input', { type: 'hidden', class: 'role-sort-order', name: `roles[${key}][sortOrder]` }))
        const deleteCell = row.appendChild(new El('td', { class: 'role-delete-cell' }))
        deleteCell.appendChild(new El('button', { type: 'button', class: 'role-delete-button icon-delete', 'aria-label': 'Rolle löschen' }))
        rows[key] = row
    }
    const status = form.appendChild(new El('p', { id: 'roles-table-status', role: 'status', 'aria-live': 'polite', 'data-announce-template': 'Rolle an Position {{position}} verschoben' }))
    form.appendChild(new El('button', { type: 'button', class: 'role-add-button' }))
    return { form, tbody, rows, status }
}

function makeFetchStub(body)
{
    const calls = []
    const fetch = (url, opts) =>
    {
        calls.push({ url, method: opts.method, headers: opts.headers, body: opts.body })
        return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(body) })
    }
    return { fetch, calls }
}

function loadAdminFull(roleKeys, groups, fetchImpl, dialogs)
{
    const document = new Document()
    const dom = buildFullRolesTable(document, roleKeys, groups)
    const sandbox = makeSandbox(document, { requestToken: 'tok' })
    if (fetchImpl)
    {
        sandbox.window.fetch = fetchImpl
    }
    sandbox.window.t = (app, text) => text
    if (dialogs) { sandbox.window.OC.dialogs = dialogs }
    loadScript(adminJs, sandbox)
    return { window: sandbox.window, document, ...dom }
}

function lastBody(calls)
{
    const params = new URLSearchParams(calls[calls.length - 1].body)
    const out = {}
    for (const [k, v] of params.entries())
    {
        if (k.endsWith('[]'))
        {
            const name = k.slice(0, -2)
            out[name] = out[name] || []
            out[name].push(v)
        }
        else
        {
            out[k] = v
        }
    }
    return out
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 0))

let failures = 0
function check(name, condition)
{
    if (condition)
    {
        process.stdout.write(`ok - ${name}\n`)
    }
    else
    {
        failures += 1
        process.stderr.write(`FAIL - ${name}\n`)
    }
}

// 1. Stift-Icon: zeigt das Eingabefeld statt des Dropdowns, blendet es aus und fokussiert (positiv).
{
    const { rows } = loadAdminFull(['gf_as'], ['ASN-TEAM', 'ASN-GF'])
    const row = rows.gf_as
    const view = row.querySelector('.role-group-view')
    const edit = row.querySelector('.role-rename-edit')
    check('Bearbeitungsansicht ist initial versteckt', edit.hidden === true && view.hidden === false)
    row.querySelector('.role-rename-button').click()
    const input = edit.querySelector('input.role-group-display-name')
    check('Klick auf Stift blendet Dropdown aus und Eingabe ein', view.hidden === true && edit.hidden === false)
    check('Eingabefeld wird fokussiert', input.focusCount === 1)
}

// 2. Speicher-Icon: sendet groupDisplayName als POST mit requesttoken und aktualisiert die Option (positiv).
{
    const stub = makeFetchStub({ success: true, roleKey: 'gf_as' })
    const { rows, status } = loadAdminFull(['gf_as'], ['ASN-TEAM', 'ASN-GF'], stub.fetch)
    const row = rows.gf_as
    row.querySelector('.role-rename-button').click()
    const input = row.querySelector('input.role-group-display-name')
    input.value = 'Geschäftsführung'
    row.querySelector('.role-rename-save').click()
    await flush()
    check('Speicher-Icon sendet genau einen POST an den Endpunkt', stub.calls.length === 1 && stub.calls[0].url === '/admin/organization/role-field' && stub.calls[0].method === 'POST')
    const body = lastBody(stub.calls)
    check('POST enthält roleKey/field/value', body.roleKey === 'gf_as' && body.field === 'groupDisplayName' && body.value === 'Geschäftsführung')
    check('POST enthält den requesttoken (Header und Body)', stub.calls[0].headers.requesttoken === 'tok' && body.requesttoken === 'tok')
    check('Option der Gruppe wird auf den neuen Namen aktualisiert', row.querySelector('select[name$="[groupId]"]').options[0].textContent === 'Geschäftsführung' && row.querySelector('select[name$="[groupId]"]').options[0].getAttribute('data-display-name') === 'Geschäftsführung')
    check('Nach erfolgreichem Speichern ist wieder die Dropdown-Ansicht sichtbar', row.querySelector('.role-group-view').hidden === false && row.querySelector('.role-rename-edit').hidden === true)
    check('Status meldet gespeichert', status.textContent === 'Änderung gespeichert')
}

// 3. Escape im Umbenennen-Feld stellt die Dropdown-Ansicht wieder her ohne zu speichern (negativ).
{
    const stub = makeFetchStub({ success: true })
    const { rows } = loadAdminFull(['gf_as'], ['ASN-TEAM'], stub.fetch)
    const row = rows.gf_as
    row.querySelector('.role-rename-button').click()
    row.querySelector('input.role-group-display-name').dispatch('keydown', { key: 'Escape' })
    check('Escape stellt die Dropdown-Ansicht wieder her', row.querySelector('.role-group-view').hidden === false && row.querySelector('.role-rename-edit').hidden === true)
    check('Escape sendet keinen POST', stub.calls.length === 0)
}

// 4. Enter im Umbenennen-Feld löst das Speichern aus (positiv).
{
    const stub = makeFetchStub({ success: true, roleKey: 'gf_as' })
    const { rows } = loadAdminFull(['gf_as'], ['ASN-TEAM'], stub.fetch)
    const row = rows.gf_as
    row.querySelector('.role-rename-button').click()
    const input = row.querySelector('input.role-group-display-name')
    input.value = 'GF neu'
    const event = input.dispatch('keydown', { key: 'Enter' })
    await flush()
    check('Enter wird abgefangen', event === false)
    check('Enter sendet groupDisplayName als POST', stub.calls.length === 1 && lastBody(stub.calls).field === 'groupDisplayName' && lastBody(stub.calls).value === 'GF neu')
}

// 5. change am Bezeichnungsfeld sendet Autosave für label (positiv).
{
    const stub = makeFetchStub({ success: true, roleKey: 'gf_as' })
    const { rows, status } = loadAdminFull(['gf_as', 'pdl'], ['ASN-TEAM'], stub.fetch)
    const label = rows.gf_as.querySelector('[name$="[label]"]')
    label.value = 'Geschäftsführung neu'
    label.dispatch('change')
    await flush()
    check('change am Label sendet field=label mit neuem Wert', stub.calls.length === 1 && lastBody(stub.calls).field === 'label' && lastBody(stub.calls).value === 'Geschäftsführung neu' && lastBody(stub.calls).roleKey === 'gf_as')
    check('Status meldet gespeichert', status.textContent === 'Änderung gespeichert')
    check('saving-Klasse wird nach dem Speichern entfernt', !label.classList.contains('saving'))
}

// 6. change an der Gruppen-Auswahl sendet groupId und synchronisiert den Umbenennen-Wert (positiv).
{
    const stub = makeFetchStub({ success: true, roleKey: 'gf_as' })
    const { rows } = loadAdminFull(['gf_as'], ['ASN-TEAM', 'ASN-GF'], stub.fetch)
    const select = rows.gf_as.querySelector('select[name$="[groupId]"]')
    select.selectedIndex = 1
    select.value = 'ASN-GF'
    select.dispatch('change')
    await flush()
    check('change an der Gruppe sendet field=groupId', stub.calls.length === 1 && lastBody(stub.calls).field === 'groupId' && lastBody(stub.calls).value === 'ASN-GF')
    check('Umbenennen-Feld übernimmt den Anzeigenamen der neuen Auswahl', rows.gf_as.querySelector('input.role-group-display-name').value === 'Name von ASN-GF')
}

// 7. Fehlerantwort markiert das Feld und meldet den Fehler (negativ).
{
    const stub = makeFetchStub({ success: false, errors: ['Bezeichnung darf nicht leer sein'] })
    const { rows, status } = loadAdminFull(['gf_as'], ['ASN-TEAM'], stub.fetch)
    const label = rows.gf_as.querySelector('[name$="[label]"]')
    label.value = ''
    label.dispatch('change')
    await flush()
    check('Fehlerantwort setzt save-error am Feld', label.classList.contains('save-error'))
    check('Fehlermeldung wird angesagt', status.textContent === 'Bezeichnung darf nicht leer sein')
}

// 8. Rollenschlüssel-Autosave aktualisiert data-role-key der Zeile bei Erfolg (positiv).
{
    const stub = makeFetchStub({ success: true, roleKey: 'gf_as_neu' })
    const { rows } = loadAdminFull(['gf_as'], ['ASN-TEAM'], stub.fetch)
    const keyInput = rows.gf_as.querySelector('[name$="[roleKey]"]')
    keyInput.value = 'gf_as_neu'
    keyInput.dispatch('change')
    await flush()
    check('POST für roleKey mit neuem Schlüssel', stub.calls.length === 1 && lastBody(stub.calls).field === 'roleKey' && lastBody(stub.calls).value === 'gf_as_neu')
    check('data-role-key der Zeile wird auf den serverseitigen Schlüssel gesetzt', rows.gf_as.getAttribute('data-role-key') === 'gf_as_neu')
}

// 9. Drag'n'Drop sendet die neue Reihenfolge als order[] (positiv).
{
    const stub = makeFetchStub({ success: true })
    const { tbody, rows, status } = loadAdminFull(['gf_as', 'pdl', 'bl'], ['ASN-TEAM'], stub.fetch)
    const dataTransfer = { setData() {}, effectAllowed: '', dropEffect: '' }
    rows.gf_as.querySelector('.role-drag-handle').dispatch('dragstart', { dataTransfer })
    rows.bl.dispatch('dragover', { dataTransfer, clientY: 39 })
    rows.bl.dispatch('drop', { dataTransfer, clientY: 39 })
    await flush()
    const orderCall = stub.calls.find((c) => lastBody([c]).field === 'order')
    check('Drop sendet field=order', Boolean(orderCall))
    check('order enthält die neue Schlüsselreihenfolge', JSON.stringify(lastBody([orderCall]).order) === JSON.stringify(['pdl', 'bl', 'gf_as']))
    check('Status meldet gespeicherte Reihenfolge', status.textContent === 'Reihenfolge gespeichert')
    check('Reihenfolge im DOM ist verschoben', JSON.stringify(tbody.querySelectorAll('tr.role-row').map((r) => r.getAttribute('data-role-key'))) === JSON.stringify(['pdl', 'bl', 'gf_as']))
}

// 10. Ohne data-save-url wird kein fetch abgesetzt (negativ, andere Admin-Seite).
{
    const document = new Document()
    const dom = buildFullRolesTable(document, ['gf_as'], ['ASN-TEAM'])
    dom.form.querySelector('table').setAttribute('data-save-url', '')
    const sandbox = makeSandbox(document, { requestToken: 'tok' })
    const stub = makeFetchStub({ success: true })
    sandbox.window.fetch = stub.fetch
    loadScript(adminJs, sandbox)
    const label = dom.rows.gf_as.querySelector('[name$="[label]"]')
    label.value = 'x'
    label.dispatch('change')
    await flush()
    check('Ohne save-url wird nichts gesendet', stub.calls.length === 0)
}

// 11. Zeile hinzufügen: Klick hängt leere Zeile an (data-new=1), erstes Ausfüllen postet addUrl und übernimmt den serverseitigen Schlüssel (positiv).
{
    const stub = makeFetchStub({ success: true, roleKey: 'rolle_1' })
    const { tbody, document } = loadAdminFull(['gf_as'], ['ASN-TEAM'], stub.fetch)
    document.querySelector('.role-add-button').click()
    const newRows = tbody.querySelectorAll('tr.role-row').filter((r) => r.getAttribute('data-new') === '1')
    check('Add-Button hängt genau eine neue Zeile an', newRows.length === 1)
    const newRow = newRows[0]
    check('Neue Zeile hat temporären Schlüssel new_1', newRow.getAttribute('data-role-key') === 'new_1')
    const label = newRow.querySelector('[name$="[label]"]')
    check('Neue Zeile hat Feldnamen mit temp. Schlüssel', label.getAttribute('name') === 'data[roles][new_1][label]')
    label.value = 'Smoke Neue Rolle'
    label.dispatch('change')
    await flush()
    const addCall = stub.calls.find((c) => c.url === '/admin/organization/role-add')
    check('Erstes Ausfüllen postet an addUrl mit label', Boolean(addCall) && lastBody([addCall]).label === 'Smoke Neue Rolle')
    check('Serverseitiger Schlüssel wird in data-role-key übernommen', newRow.getAttribute('data-role-key') === 'rolle_1')
    check('Feldnamen werden auf den neuen Schlüssel umgeschrieben', newRow.querySelector('[name$="[label]"]').getAttribute('name') === 'data[roles][rolle_1][label]')
    check('data-new wird entfernt', newRow.getAttribute('data-new') === null)
}

// 12. Löschen zweistufig: erster Klick armt nur, zweiter Klick postet deleteUrl und entfernt die Zeile (positiv).
{
    const stub = makeFetchStub({ success: true })
    const { tbody, rows, status } = loadAdminFull(['gf_as', 'pdl'], ['ASN-TEAM'], stub.fetch)
    const btn = rows.gf_as.querySelector('.role-delete-button')
    btn.click()
    check('Erster Klick armt nur (armed-Klasse, kein POST)', btn.classList.contains('armed') && stub.calls.length === 0)
    check('Erster Klick ändert das aria-label auf Bestätigen', btn.getAttribute('aria-label') === 'Löschen bestätigen')
    btn.click()
    await flush()
    const delCall = stub.calls.find((c) => c.url === '/admin/organization/role-delete')
    check('Zweiter Klick postet deleteUrl mit roleKey', Boolean(delCall) && lastBody([delCall]).roleKey === 'gf_as')
    check('Zeile wird nach erfolgreichem Löschen entfernt', tbody.querySelectorAll('tr.role-row').length === 1)
    check('Status meldet gelöscht', status.textContent === 'Rolle gelöscht')
    check('Armed-Zustand ist nach dem Löschen zurückgesetzt', !btn.classList.contains('armed'))
}

// 13. Löschen einer neuen (nicht persistierten) Zeile entfernt sie ohne POST (negativ).
{
    const stub = makeFetchStub({ success: true, roleKey: 'rolle_1' })
    const { tbody, document } = loadAdminFull(['gf_as'], ['ASN-TEAM'], stub.fetch)
    document.querySelector('.role-add-button').click()
    const newRow = tbody.querySelectorAll('tr.role-row').filter((r) => r.getAttribute('data-new') === '1')[0]
    const btn = newRow.querySelector('.role-delete-button')
    btn.click()
    btn.click()
    await flush()
    check('Neue Zeile wird ohne Server-POST entfernt', !tbody.querySelectorAll('tr.role-row').some((r) => r.getAttribute('data-new') === '1') && stub.calls.length === 0)
}

// 14. Umbenennen mit externer Verwaltung: Sicherheitsabfrage wird angezeigt, Abbruch sendet keinen POST (negativ).
{
    const shown = []
    const dialogs = { confirm: (msg, title, cb) => { shown.push(msg); cb(false) } }
    const stub = makeFetchStub({ success: true, roleKey: 'gf_as' })
    const { rows } = loadAdminFull(['gf_as'], ['ASN-TEAM'], stub.fetch, dialogs)
    const row = rows.gf_as
    row.querySelector('.role-rename-button').click()
    const input = row.querySelector('input.role-group-display-name')
    input.value = 'Extern verwaltet'
    row.querySelector('.role-rename-save').click()
    await flush()
    check('Sicherheitsabfrage wird bei Namensänderung angezeigt', shown.length === 1 && shown[0].includes('LDAP'))
    check('Bei Abbruch wird nichts gesendet', stub.calls.length === 0)
}

// 15. Umbenennen: Bestätigung der Sicherheitsabfrage sendet den POST (positiv).
{
    const shown = []
    const dialogs = { confirm: (msg, title, cb) => { shown.push(msg); cb(true) } }
    const stub = makeFetchStub({ success: true, roleKey: 'gf_as' })
    const { rows } = loadAdminFull(['gf_as'], ['ASN-TEAM'], stub.fetch, dialogs)
    const row = rows.gf_as
    row.querySelector('.role-rename-button').click()
    const input = row.querySelector('input.role-group-display-name')
    input.value = 'GF Team'
    row.querySelector('.role-rename-save').click()
    await flush()
    check('Sicherheitsabfrage nennt die Gruppe', shown.length === 1 && shown[0].includes('Name von ASN-TEAM'))
    check('Nach Bestätigung wird groupDisplayName gesendet', stub.calls.length === 1 && lastBody(stub.calls).field === 'groupDisplayName' && lastBody(stub.calls).value === 'GF Team')
}

// 16. Umbenennen auf gleichen Namen: keine Sicherheitsabfrage, direkter POST (positiv).
{
    const shown = []
    const dialogs = { confirm: (msg, title, cb) => { shown.push(msg); cb(true) } }
    const stub = makeFetchStub({ success: true, roleKey: 'gf_as' })
    const { rows } = loadAdminFull(['gf_as'], ['ASN-TEAM'], stub.fetch, dialogs)
    const row = rows.gf_as
    row.querySelector('.role-rename-button').click()
    // input ist vorbefüllt mit 'Name von ASN-TEAM' — unverändert lassen
    row.querySelector('.role-rename-save').click()
    await flush()
    check('Keine Sicherheitsabfrage bei unverändertem Namen', shown.length === 0)
    check('Unveränderter Name wird trotzdem gespeichert (No-op serverseitig)', stub.calls.length === 1)
}

// 17. Zwei schnelle Änderungen an einer neuen Zeile: nur ein addRole-POST, Folgeänderung wird nachgereicht (positiv).
{
    const stub = makeFetchStub({ success: true, roleKey: 'rolle_1' })
    const { tbody, document } = loadAdminFull(['gf_as'], ['ASN-TEAM'], stub.fetch)
    document.querySelector('.role-add-button').click()
    const newRow = tbody.querySelectorAll('tr.role-row').filter((r) => r.getAttribute('data-new') === '1')[0]
    const label = newRow.querySelector('[name$="[label]"]')
    const key = newRow.querySelector('[name$="[roleKey]"]')
    label.value = 'Erste Rolle'
    label.dispatch('change')
    key.value = 'erste_rolle'
    key.dispatch('change')
    await flush()
    await flush()
    const addCalls = stub.calls.filter((c) => c.url === '/admin/organization/role-add')
    check('Bei schneller Doppel-Änderung wird nur einmal addRole gesendet', addCalls.length === 1)
    check('Die Folgeänderung wird nachgereicht (roleKey-Autosave an saveUrl)', stub.calls.some((c) => c.url === '/admin/organization/role-field' && lastBody([c]).field === 'roleKey'))
    check('Zeile hat danach den serverseitigen Schlüssel', newRow.getAttribute('data-role-key') === 'rolle_1')
}

if (failures > 0)
{
    throw new Error(`${failures} Verhaltenstest(s) für Autosave/Umbenennen fehlgeschlagen`)
}
process.stdout.write('OK (js/admin.js Autosave und Umbenennen)\n')
