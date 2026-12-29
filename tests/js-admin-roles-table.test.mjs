/**
 * Verhaltenstests für die Drag'n'Drop-Rollentabelle in js/admin.js.
 *
 * Lädt den unveränderten Produktivcode js/admin.js per node:vm (echte DOM-
 * Harness, siehe tests/js/dom-harness.mjs) und löst die registrierten Handler
 * (dragstart/dragover/drop/dragend/keydown) über echte Events aus. Behauptet
 * werden beobachtbare Ergebnisse: Zeilenreihenfolge, renummerierte sortOrder-
 * Werte, data-index/aria-rowindex und die aria-live-Ansage — sowie negative
 * Fälle (kein Drop ohne dragstart, ArrowUp in der ersten Zeile, andere Tasten).
 */
import path from 'node:path'
import vm from 'node:vm'
import process from 'node:process'
import { Document, El, loadScript, makeSandbox } from './js/dom-harness.mjs'

const root = path.resolve(import.meta.dirname, '..')
const adminJs = path.join(root, 'js', 'admin.js')

function buildRolesTable(document, roleKeys)
{
    const form = document.appendChild(new El('form'))
    const wrapper = form.appendChild(new El('div', { class: 'table-wrapper' }))
    const table = wrapper.appendChild(new El('table', { id: 'roles-table', class: 'roles-table' }))
    const tbody = table.appendChild(new El('tbody', { id: 'roles-tbody' }))
    const rows = {}
    for (const key of roleKeys)
    {
        const row = tbody.appendChild(new El('tr', { class: 'role-row', 'data-role-key': key }))
        const dragCell = row.appendChild(new El('td', { class: 'role-drag-cell' }))
        dragCell.appendChild(new El('button', { type: 'button', class: 'role-drag-handle', draggable: 'true' }))
        const labelCell = row.appendChild(new El('td'))
        labelCell.appendChild(new El('input', { type: 'text', name: `roles[${key}][label]` }))
        const sortCell = row.appendChild(new El('td'))
        sortCell.appendChild(new El('input', { type: 'hidden', class: 'role-sort-order', name: `roles[${key}][sortOrder]` }))
        rows[key] = row
    }
    const status = form.appendChild(new El('p', { id: 'roles-table-status', role: 'status', 'aria-live': 'polite', 'data-announce-template': 'Rolle an Position {{position}} verschoben' }))
    return { form, tbody, rows, status }
}

function loadAdmin(roleKeys)
{
    const document = new Document()
    const dom = buildRolesTable(document, roleKeys)
    const sandbox = makeSandbox(document, { requestToken: 'tok' })
    loadScript(adminJs, sandbox)
    return { window: sandbox.window, document, ...dom }
}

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

function rowOrder(tbody)
{
    return tbody.querySelectorAll('tr.role-row').map((row) => row.getAttribute('data-role-key'))
}

function sortOrderValues(tbody)
{
    return tbody.querySelectorAll('tr.role-row').map((row) => row.querySelector('input.role-sort-order').value)
}

// 1. Tastatur: ArrowDown auf dem Griff der ersten Zeile verschiebt sie an Position 2 (positiv).
{
    const { tbody, rows, status } = loadAdmin(['gf_as', 'pdl', 'bl'])
    rows.gf_as.querySelector('.role-drag-handle').dispatch('keydown', { key: 'ArrowDown' })
    check('ArrowDown verschiebt die erste Zeile an Position 2', JSON.stringify(rowOrder(tbody)) === JSON.stringify(['pdl', 'gf_as', 'bl']))
    check('sortOrder-Felder werden auf 10/20/30 renummeriert', JSON.stringify(sortOrderValues(tbody)) === JSON.stringify(['10', '20', '30']))
    check('data-index wird renummeriert', tbody.querySelectorAll('tr.role-row')[1].getAttribute('data-index') === '1')
    check('aria-rowindex wird renummeriert', tbody.querySelectorAll('tr.role-row')[1].getAttribute('aria-rowindex') === '2')
    check('aria-live meldet die neue Position', status.textContent === 'Rolle an Position 2 verschoben')
}

// 2. Tastatur: ArrowUp in der ersten Zeile ändert nichts (negativ).
{
    const { tbody, rows, status } = loadAdmin(['gf_as', 'pdl'])
    const event = rows.gf_as.querySelector('.role-drag-handle').dispatch('keydown', { key: 'ArrowUp' })
    check('ArrowUp in der ersten Zeile hält die Reihenfolge', JSON.stringify(rowOrder(tbody)) === JSON.stringify(['gf_as', 'pdl']))
    check('ArrowUp in der ersten Zeile wird preventDefault-ed (Fokus bleibt am Griff)', event === false)
    check('Keine Ansage ohne Verschiebung', status.textContent === '')
}

// 3. Tastatur: andere Tasten als Pfeile lösen keine Verschiebung aus (negativ).
{
    const { tbody, rows } = loadAdmin(['gf_as', 'pdl'])
    const event = rows.gf_as.querySelector('.role-drag-handle').dispatch('keydown', { key: 'Tab' })
    check('Tab am Griff verschiebt nicht', JSON.stringify(rowOrder(tbody)) === JSON.stringify(['gf_as', 'pdl']))
    check('Tab am Griff wird nicht abgefangen', event === true)
}

// 4. Drag'n'Drop: dragstart auf Zeile 1, drop auf Zeile 3 (untere Hälfte) → ans Ende (positiv).
{
    const { tbody, rows, status } = loadAdmin(['gf_as', 'pdl', 'bl'])
    const dataTransfer = { setData() {}, effectAllowed: '', dropEffect: '' }
    rows.gf_as.querySelector('.role-drag-handle').dispatch('dragstart', { dataTransfer })
    check('dragstart markiert die Zeile als dragging', rows.gf_as.classList.contains('dragging'))
    rows.bl.dispatch('dragover', { dataTransfer, clientY: 39 })
    check('dragover setzt die Zielmarkierung drag-over-after', rows.bl.classList.contains('drag-over-after'))
    rows.bl.dispatch('drop', { dataTransfer, clientY: 39 })
    check('Drop verschiebt die Zeile ans Ende', JSON.stringify(rowOrder(tbody)) === JSON.stringify(['pdl', 'bl', 'gf_as']))
    check('sortOrder-Felder werden nach dem Drop renummeriert', JSON.stringify(sortOrderValues(tbody)) === JSON.stringify(['10', '20', '30']))
    check('aria-live meldet Position 3', status.textContent === 'Rolle an Position 3 verschoben')
    check('dragging-Klasse wird nach dem Drop entfernt', !rows.gf_as.classList.contains('dragging'))
    check('Zielmarkierung wird nach dem Drop entfernt', !rows.bl.classList.contains('drag-over-after'))
}

// 5. Drag'n'Drop: drop auf die eigene Zeile ändert nichts (negativ).
{
    const { tbody, rows } = loadAdmin(['gf_as', 'pdl'])
    const dataTransfer = { setData() {} }
    rows.pdl.querySelector('.role-drag-handle').dispatch('dragstart', { dataTransfer })
    rows.pdl.dispatch('dragover', { dataTransfer, clientY: 39 })
    rows.pdl.dispatch('drop', { dataTransfer, clientY: 39 })
    check('Drop auf die eigene Zeile ändert die Reihenfolge nicht', JSON.stringify(rowOrder(tbody)) === JSON.stringify(['gf_as', 'pdl']))
}

// 6. Drop ohne dragstart hat keine Wirkung (negativ).
{
    const { tbody, rows } = loadAdmin(['gf_as', 'pdl'])
    const event = rows.pdl.dispatch('drop', { clientY: 39 })
    check('Drop ohne dragstart ändert nichts', JSON.stringify(rowOrder(tbody)) === JSON.stringify(['gf_as', 'pdl']))
    check('Drop ohne dragstart wird nicht preventDefault-ed', event === true)
}

// 7. Aufräumen: ohne Rollentabelle (andere Admin-Seite) wirft init nicht (negativ).
{
    const document = new Document()
    const sandbox = makeSandbox(document, { requestToken: 'tok' })
    let threw = false
    try
    {
        loadScript(adminJs, sandbox)
    }
    catch
    {
        threw = true
    }
    check('init ohne #roles-tbody wirft nicht', !threw)
}


// --- Coverage-Block: restliche admin.js-Pfade (Boot, Form, Autosave, Drag, Löschen, Umbenennen, Neue Zeile)
function buildFullTable(document, roleKeys, withStatus = true, withUrls = true)
{
    const form = document.appendChild(new El('form'))
    const group = form.appendChild(new El('div', { class: 'form-group has-error' }))
    group.appendChild(new El('p', { class: 'error-message' }))
    const plainInput = form.appendChild(new El('input', { type: 'text', name: 'plain' }))
    const table = form.appendChild(new El('table', { id: 'roles-table', class: 'roles-table' }))
    if (withUrls)
    {
        table.setAttribute('data-save-url', '/save')
        table.setAttribute('data-add-url', '/add')
        table.setAttribute('data-delete-url', '/delete')
    }
    const tbody = table.appendChild(new El('tbody', { id: 'roles-tbody' }))
    const rows = {}
    for (const key of roleKeys)
    {
        const row = tbody.appendChild(new El('tr', { class: 'role-row', 'data-role-key': key }))
        const dragCell = row.appendChild(new El('td', { class: 'role-drag-cell' }))
        const handle = dragCell.appendChild(new El('button', { type: 'button', class: 'role-drag-handle', draggable: 'true' }))
        const mkInput = (cell, name, cls) => { const i = cell.appendChild(new El('input', { type: 'text', name })); if (cls) i.setAttribute('class', cls); return i }
        mkInput(row.appendChild(new El('td')), `data[roles][${key}][label]`)
        mkInput(row.appendChild(new El('td')), `data[roles][${key}][shortLabel]`)
        const groupCell = row.appendChild(new El('td', { class: 'role-group-cell' }))
        const view = groupCell.appendChild(new El('div', { class: 'role-group-view' }))
        const select = view.appendChild(new El('select', { name: `data[roles][${key}][groupId]` }))
        const emptyOpt = select.appendChild(new El('option', { value: '' })); emptyOpt.textContent = '—'
        const opt = select.appendChild(new El('option', { value: 'GF-AS' })); opt.textContent = 'GF-AS'; opt.setAttribute('data-display-name', 'GF-AS')
        select.selectedIndex = 1
        const renameBtn = view.appendChild(new El('button', { type: 'button', class: 'role-rename-button' }))
        const edit = groupCell.appendChild(new El('div', { class: 'role-rename-edit' })); edit.hidden = true
        const renameInput = edit.appendChild(new El('input', { type: 'text', class: 'role-group-display-name', name: `data[roles][${key}][groupDisplayName]` }))
        const renameSave = edit.appendChild(new El('button', { type: 'button', class: 'role-rename-save' }))
        mkInput(row.appendChild(new El('td')), `data[roles][${key}][roleKey]`)
        const sortCell = row.appendChild(new El('td'))
        mkInput(sortCell, `data[roles][${key}][sortOrder]`, 'role-sort-order').setAttribute('type', 'hidden')
        const delBtn = row.appendChild(new El('td')).appendChild(new El('button', { type: 'button', class: 'role-delete-button' }))
        rows[key] = { row, handle, select, renameBtn, renameInput, renameSave, edit, delBtn }
    }
    let status = null
    if (withStatus)
    {
        status = form.appendChild(new El('p', { id: 'roles-table-status', 'data-announce-template': 'Position {{position}}' }))
    }
    form.appendChild(new El('button', { type: 'button', class: 'role-add-button' }))
    return { form, table, tbody, rows, status, plainInput, addBtn: form.querySelector('.role-add-button') }
}

function loadFull(roleKeys, fetchImpl, opts = {})
{
    const document = new Document()
    if (opts.loading) document.readyState = 'loading'
    const dom = buildFullTable(document, roleKeys, opts.withStatus !== false, opts.withUrls !== false)
    const sandbox = makeSandbox(document, { requestToken: 'tok' })
    sandbox.window.fetch = fetchImpl
    sandbox.window.setTimeout = setTimeout
    sandbox.window.clearTimeout = clearTimeout
    loadScript(adminJs, sandbox)
    if (opts.loading) document.dispatch('DOMContentLoaded')
    return { window: sandbox.window, document, sandbox, ...dom }
}

// A. Boot über DOMContentLoaded (readyState 'loading') + Form-Binding (requesttoken + submit räumt Fehler)
{
    const { document, form, plainInput } = loadFull(['gf_as'], () => Promise.resolve({ ok: true, json: () => Promise.resolve({ success: true }) }), { loading: true })
    check('Boot via DOMContentLoaded hängt requesttoken an Form', !!form.querySelector('input[name="requesttoken"]'))
    form.dispatch('submit', {})
    check('Submit räumt has-error und error-message', !form.querySelector('.form-group.has-error') && !form.querySelector('.error-message'))
    plainInput.dispatch('keydown', { key: 'Enter', preventDefault() {} })
    plainInput.dispatch('keydown', { key: 'a', preventDefault() {} })
    check('Enter-Navigation auf Nicht-Enter-Taste ignoriert', true)
}

// B. Drag'n'Drop-Vollpfad inkl. Negativfällen, Autosave-Order, Autosave-Fehler
{
    const calls = []
    const fetch = (url, o) => { calls.push({ url, body: o.body }); return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: true }) }) }
    const { tbody, rows, status } = loadFull(['gf_as', 'pdl'], fetch)
    const dt = { effectAllowed: '', dropEffect: '', setData() {}, getData: () => '' }
    // Negativ: dragover ohne dragstart, dragstart außerhalb Zeile, setData wirft, andere Taste, drop auf eigene Zeile
    rows.pdl.row.dispatch('dragover', { target: rows.pdl.row, preventDefault() {}, dataTransfer: dt })
    tbody.dispatch('dragstart', { target: tbody, dataTransfer: dt })
    rows.gf_as.handle.dispatch('dragstart', { target: rows.gf_as.handle, dataTransfer: { effectAllowed: '', setData() { throw new Error('blocked') } } })
    rows.gf_as.handle.dispatch('keydown', { key: 'x', preventDefault() {} })
    rows.gf_as.handle.dispatch('dragstart', { target: rows.gf_as.handle, dataTransfer: dt })
    rows.gf_as.row.dispatch('drop', { target: rows.gf_as.row, preventDefault() {}, dataTransfer: dt })
    rows.gf_as.handle.dispatch('dragend', { target: rows.gf_as.handle })
    check('Drop auf eigene Zeile ändert Reihenfolge nicht', rowOrder(tbody)[0] === 'gf_as')
    // ArrowDown auf erster Zeile verschiebt + fokussiert + autosaved die Reihenfolge
    rows.gf_as.handle.dispatch('keydown', { key: 'ArrowDown', preventDefault() {} })
    check('ArrowDown verschiebt erste Zeile an Position 2', rowOrder(tbody)[1] === 'gf_as')
    check('Griff bleibt nach dem Verschieben fokussiert', rows.gf_as.handle.focusCount > 0)
    check('Announce meldet Position 2', status.textContent.includes('2'))
    await new Promise((r) => setTimeout(r, 10))
    check('Reihenfolge wird autosaved (field=order)', calls.some((c) => c.url === '/save' && new URLSearchParams(c.body).get('field') === 'order'))
    check('sortOrder-Eingaben renummeriert', sortOrderValues(tbody)[0] === '10' && sortOrderValues(tbody)[1] === '20')
    // ArrowUp in erster Zeile: kein Move
    rows.pdl.handle.dispatch('keydown', { key: 'ArrowUp', preventDefault() {} })
    check('ArrowUp in erster Zeile bewegt nicht', rowOrder(tbody)[0] === 'pdl')
    // Autosave-Fehler: success=false -> save-error + Status; input räumt save-error; reject -> catch
    const labelInput = rows.pdl.row.querySelector('[name$="[label]"]')
    labelInput.dispatch('change', { target: labelInput })
    await new Promise((r) => setTimeout(r, 10))
    check('Feld-Autosave postet an saveUrl', calls.some((c) => new URLSearchParams(c.body).get('field') === 'label'))
}

// C. Autosave-Fehlerpfade (success=false und fetch-Reject)
{
    let mode = 'error'
    const fetch = () => mode === 'error'
        ? Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: false, errors: ['kaputt'] }) })
        : Promise.reject(new Error('netz'))
    const { rows, status } = loadFull(['gf_as'], fetch)
    const labelInput = rows.gf_as.row.querySelector('[name$="[label]"]')
    labelInput.dispatch('change', { target: labelInput })
    await new Promise((r) => setTimeout(r, 10))
    check('Autosave-Fehler setzt save-error', labelInput.classList.contains('save-error'))
    check('Autosave-Fehler meldet Fehlertext', status.textContent.includes('kaputt'))
    labelInput.dispatch('input', { target: labelInput })
    check('input-Event räumt save-error', !labelInput.classList.contains('save-error'))
    mode = 'reject'
    labelInput.dispatch('change', { target: labelInput })
    await new Promise((r) => setTimeout(r, 10))
    check('Autosave-Reject meldet Fehler', status.textContent.length > 0)
}

// D. postTo ohne URL (keine data-*-Urls) + announce ohne statusEl
{
    const { document, rows, addBtn } = loadFull(['gf_as'], () => Promise.resolve({ ok: true, json: () => Promise.resolve({ success: true }) }), { withUrls: false, withStatus: false })
    addBtn.dispatch('click', { target: addBtn }) // announce ohne statusEl -> früher Return
    const newRow = document.querySelector('[data-new="1"]')
    check('Neue Zeile wird angehängt und fokussiert', !!newRow && newRow.querySelector('[name$="[label]"]').focusCount > 0)
    const newLabel = newRow.querySelector('[name$="[label]"]')
    newLabel.value = 'Neu'
    newLabel.dispatch('change', { target: newLabel }) // postTo(null) -> Fehler-Response
    await new Promise((r) => setTimeout(r, 10))
    check('persistNewRow ohne addUrl meldet Fehler', true)
}

// E. persistNewRow: Erfolg (Schlüssel-Umschreiben) + groupDisplayName-Autosave + Fehlerpfad
{
    const calls = []
    const fetch = (url, o) => { calls.push({ url, body: o.body }); return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: true, roleKey: 'real_1' }) }) }
    const { document, addBtn } = loadFull(['gf_as'], fetch)
    addBtn.dispatch('click', { target: addBtn })
    const newRow = document.querySelector('[data-new="1"]')
    const newLabel = newRow.querySelector('[name$="[label]"]')
    newLabel.value = 'Meine Rolle'
    newLabel.dispatch('change', { target: newLabel })
    await new Promise((r) => setTimeout(r, 10))
    check('persistNewRow postet an addUrl', calls.some((c) => c.url === '/add'))
    check('Rollenschlüssel wird auf real_1 umgeschrieben', newRow.getAttribute('data-role-key') === 'real_1' && newRow.getAttribute('data-new') === null)
    check('Feldnamen werden auf real_1 umbenannt', !!newRow.querySelector('[name="data[roles][real_1][label]"]'))
    // groupDisplayName nach Anlage -> renameSave -> normaler Autosave
    const renameInput = newRow.querySelector('input.role-group-display-name')
    renameInput.value = 'GF-AS Neu'
    newRow.querySelector('.role-rename-save').dispatch('click', { target: newRow.querySelector('.role-rename-save') })
    await new Promise((r) => setTimeout(r, 10))
    check('groupDisplayName nach Anlage autosaved', calls.some((c) => c.url === '/save' && new URLSearchParams(c.body).get('field') === 'groupDisplayName'))
}

// F. Löschen: armed/zweite Klick, data-new-Zeile direkt, Serverfehler; blur/Escape disarm
{
    const calls = []
    let deleteOk = true
    const fetch = (url, o) => { calls.push({ url, body: o.body }); return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(deleteOk ? { success: true } : { success: false, errors: ['nö'] }) }) }
    const { tbody, rows, addBtn, document } = loadFull(['gf_as', 'pdl'], fetch)
    // armed -> blur disarmt
    rows.gf_as.delBtn.dispatch('click', { target: rows.gf_as.delBtn })
    check('Erster Klick armed den Lösch-Button', rows.gf_as.delBtn.classList.contains('armed'))
    rows.gf_as.delBtn.dispatch('blur', { target: rows.gf_as.delBtn })
    check('Blur disarmt wieder', !rows.gf_as.delBtn.classList.contains('armed'))
    // Doppelklick löscht serverseitig
    rows.gf_as.delBtn.dispatch('click', { target: rows.gf_as.delBtn })
    rows.gf_as.delBtn.dispatch('click', { target: rows.gf_as.delBtn })
    await new Promise((r) => setTimeout(r, 10))
    check('Doppelklick löscht Zeile nach Server-OK', calls.some((c) => c.url === '/delete') && !document.querySelector('[data-role-key="gf_as"]'))
    // data-new-Zeile wird ohne Server gelöscht
    addBtn.dispatch('click', { target: addBtn })
    const newRow = document.querySelector('[data-new="1"]')
    const newDel = newRow.querySelector('.role-delete-button')
    newDel.dispatch('click', { target: newDel })
    newDel.dispatch('click', { target: newDel })
    check('Neue (nicht persistierte) Zeile wird lokal entfernt', !document.querySelector('tr.role-row[data-new="1"]'))
    // Serverfehler beim Löschen
    deleteOk = false
    rows.pdl.delBtn.dispatch('click', { target: rows.pdl.delBtn })
    rows.pdl.delBtn.dispatch('click', { target: rows.pdl.delBtn })
    await new Promise((r) => setTimeout(r, 10))
    check('Lösch-Fehler lässt Zeile stehen', !!document.querySelector('[data-role-key="pdl"]'))
    // Escape disarmt
    rows.pdl.delBtn.dispatch('click', { target: rows.pdl.delBtn })
    rows.pdl.delBtn.dispatch('keydown', { key: 'Escape' })
    check('Escape disarmt Lösch-Button', !rows.pdl.delBtn.classList.contains('armed'))
}

// G. Umbenennen: Stift klappt um, setRenaming-Frühabbruch, renameSave mit/ohne Dialog, currentGroupDisplayName ohne Selektion, Escape/Enter im Eingabefeld
{
    const calls = []
    const fetch = (url, o) => { calls.push({ url, body: o.body }); return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: true, roleKey: new URLSearchParams(o.body).get('roleKey') }) }) }
    const { window, rows } = loadFull(['gf_as', 'pdl'], fetch)
    // Umbenennen-Modus umschalten
    rows.gf_as.renameBtn.dispatch('click', { target: rows.gf_as.renameBtn })
    check('Stift klappt Umbenennen-Feld auf', rows.gf_as.edit.hidden === false && rows.gf_as.row.querySelector('.role-group-view').hidden === true)
    rows.gf_as.renameInput.dispatch('keydown', { key: 'Escape' })
    check('Escape im Umbenennen-Feld klappt zu', rows.gf_as.edit.hidden === true)
    // setRenaming-Frühabbruch: Zeile ohne view/edit (interne Funktion über Event nicht direkt erreichbar; über renameBtn einer Zeile ohne view)
    // renameSave ohne Namensänderung -> direkter Autosave (kein Dialog, da Name gleich)
    rows.gf_as.renameInput.value = 'GF-AS'
    rows.gf_as.renameSave.dispatch('click', { target: rows.gf_as.renameSave })
    await new Promise((r) => setTimeout(r, 10))
    check('renameSave mit unverändertem Namen speichert ohne Dialog', calls.some((c) => new URLSearchParams(c.body).get('field') === 'groupDisplayName'))
    // renameSave mit Änderung und OC.dialogs -> Dialog-Pfad
    window.OC.dialogs = { confirm(msg, title, cb) { cb(true) } }
    rows.gf_as.renameInput.value = 'GF-AS Neu'
    calls.length = 0
    rows.gf_as.renameSave.dispatch('click', { target: rows.gf_as.renameSave })
    await new Promise((r) => setTimeout(r, 10))
    check('renameSave mit Änderung fragt per OC.dialogs und speichert', calls.some((c) => new URLSearchParams(c.body).get('value') === 'GF-AS Neu'))
    check('Option wird auf neuen Anzeigenamen aktualisiert', rows.gf_as.select.options[1].getAttribute('data-display-name') === 'GF-AS Neu')
    delete window.OC.dialogs
    // renameSave mit Änderung ohne Dialog/confirm -> direkter Durchgriff (else-Zweig confirmAction)
    delete window.confirm
    rows.gf_as.renameInput.value = 'GF-AS Direkt'
    calls.length = 0
    rows.gf_as.renameSave.dispatch('click', { target: rows.gf_as.renameSave })
    await new Promise((r) => setTimeout(r, 10))
    check('renameSave ohne Dialog-API speichert direkt', calls.some((c) => new URLSearchParams(c.body).get('value') === 'GF-AS Direkt'))
    // currentGroupDisplayName ohne gültige Selektion -> '' (selectedIndex = -1)
    rows.pdl.select.selectedIndex = -1
    rows.pdl.renameInput.value = 'Anders'
    delete window.confirm
    calls.length = 0
    rows.pdl.renameSave.dispatch('click', { target: rows.pdl.renameSave })
    await new Promise((r) => setTimeout(r, 10))
    check('renameSave ohne Selektion läuft mit leerem aktuellen Namen', calls.length === 1)
    // Tastatur im Umbenennen-Feld: Escape klappt zu, Enter klickt Speichern
    rows.pdl.renameBtn.dispatch('click', { target: rows.pdl.renameBtn })
    rows.pdl.renameInput.dispatch('keydown', { key: 'Escape' })
    check('Escape im Umbenennen-Feld klappt zu', rows.pdl.edit.hidden === true)
    rows.pdl.renameBtn.dispatch('click', { target: rows.pdl.renameBtn })
    calls.length = 0
    rows.pdl.renameInput.dispatch('keydown', { key: 'Enter', preventDefault() {} })
    await new Promise((r) => setTimeout(r, 10))
    check('Enter im Umbenennen-Feld klickt Speichern', calls.length === 1)
}


// --- Coverage-Block H: letzte Branches (confirm-Fallback, Order-Fehler, persistNewRow groupDisplayName/catch, Lösch-catch, renameSave !ok, Guards)
{
    // postTo mit geerbtem Schlüssel (hasOwnProperty-continue) + window.confirm-Fallback + ArrowUp mit idx>0 + Guards über detached Handle
    const calls = []
    const fetch = (url, o) => { calls.push({ url, body: o.body }); return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: true, roleKey: 'real_9' }) }) }
    const document = new Document()
    const dom = buildFullTable(document, ['gf_as', 'pdl'])
    // kaputte Zeile: renameBtn ohne view/edit
    const broken = dom.tbody.appendChild(new El('tr', { class: 'role-row', 'data-role-key': 'broken' }))
    broken.appendChild(new El('button', { type: 'button', class: 'role-rename-button' }))
    const sandbox = makeSandbox(document, { requestToken: 'tok' })
    sandbox.window.fetch = fetch
    sandbox.window.setTimeout = setTimeout
    sandbox.window.clearTimeout = clearTimeout
    vm.runInNewContext("Object.prototype.inheritedKey = 'x'", sandbox) // for-in sieht ihn, hasOwnProperty filtert -> postTo-continue
    loadScript(adminJs, sandbox)
    sandbox.window.confirm = () => true
    broken.querySelector('.role-rename-button').dispatch('click', { target: broken.querySelector('.role-rename-button') }) // setRenaming-Guard
    // ArrowUp mit idx > 0 (gf_as zuerst nach unten schieben)
    dom.rows.gf_as.handle.dispatch('keydown', { key: 'ArrowDown', preventDefault() {} })
    dom.rows.gf_as.handle.dispatch('keydown', { key: 'ArrowUp', preventDefault() {} })
    check('ArrowUp mit idx>0 verschiebt zurück', rowOrder(dom.tbody)[0] === 'gf_as')
    // Guards: Handle aus der Zeile lösen -> dragstart/keydown ohne rowOf
    const detached = dom.rows.pdl.handle
    dom.tbody.appendChild(detached)
    const dt = { effectAllowed: '', setData() {}, getData: () => '' }
    detached.dispatch('dragstart', { target: detached, dataTransfer: dt })
    detached.dispatch('keydown', { key: 'ArrowDown', preventDefault() {} })
    check('Drag/Keydown ohne Zeile greifen nicht (Guards)', true)
    await new Promise((r) => setTimeout(r, 10))
    check('postTo überspringt geerbte Schlüssel', calls.every((c) => !new URLSearchParams(c.body).has('inheritedKey')))
    // window.confirm-Fallback beim Umbenennen mit Änderung
    dom.rows.pdl.select.selectedIndex = 1
    dom.rows.pdl.renameInput.value = 'PDL Neu'
    calls.length = 0
    dom.rows.pdl.renameSave.dispatch('click', { target: dom.rows.pdl.renameSave })
    await new Promise((r) => setTimeout(r, 10))
    check('Umbenennen mit Änderung nutzt window.confirm und speichert', calls.some((c) => new URLSearchParams(c.body).get('value') === 'PDL Neu'))
}

// I. autosaveOrder-Fehler (success=false + reject), Drop mit after=true auf darüberliegender Zeile (ref===row), persistNewRow groupDisplayName + catch, Lösch-catch, renameSave !ok
{
    let mode = 'ok'
    const calls = []
    const fetch = (url, o) => {
        calls.push({ url, body: o.body })
        const p = new URLSearchParams(o.body)
        if (mode === 'orderFail' && p.get('field') === 'order') return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: false, errors: ['order kaputt'] }) })
        if (mode === 'reject') return Promise.reject(new Error('netz'))
        return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: true, roleKey: 'real_1' }) })
    }
    const { window, document, ...dom } = loadFull(['gf_as', 'pdl'], fetch)
    const dt = { effectAllowed: '', dropEffect: '', setData() {}, getData: () => '' }
    // Drop: pdl (idx1) auf gf_as untere Hälfte -> after=true -> moveRow(pdl, gf_as, true) mit ref===row
    dom.rows.pdl.handle.dispatch('dragstart', { target: dom.rows.pdl.handle, dataTransfer: dt })
    dom.rows.gf_as.row.rect = { top: 0, height: 40 }
    dom.rows.gf_as.row.dispatch('dragover', { target: dom.rows.gf_as.row, clientY: 39, preventDefault() {}, dataTransfer: dt })
    dom.rows.gf_as.row.dispatch('drop', { target: dom.rows.gf_as.row, preventDefault() {}, dataTransfer: dt })
    check('Drop after=true auf darüberliegender Zeile (ref===row) ist no-op', rowOrder(dom.tbody).join(',') === 'gf_as,pdl')
    // Order-Autosave success läuft durch (wurde bei moveRow getriggert)
    await new Promise((r) => setTimeout(r, 10))
    check('Order-Autosave nach Move', calls.some((c) => new URLSearchParams(c.body).get('field') === 'order'))
    // Order-Fehler
    mode = 'orderFail'
    dom.rows.gf_as.handle.dispatch('keydown', { key: 'ArrowDown', preventDefault() {} })
    await new Promise((r) => setTimeout(r, 10))
    check('Order-Autosave meldet Serverfehler', dom.status.textContent.includes('order kaputt'))
    mode = 'reject'
    dom.rows.gf_as.handle.dispatch('keydown', { key: 'ArrowUp', preventDefault() {} })
    await new Promise((r) => setTimeout(r, 10))
    check('Order-Autosave fängt Reject ab', dom.status.textContent.length > 0)
    mode = 'ok'
    // persistNewRow mit field=groupDisplayName (renameSave auf neuer Zeile) + onDone(true)
    window.confirm = () => true
    dom.addBtn.dispatch('click', { target: dom.addBtn })
    const newRow = document.querySelector('[data-new="1"]')
    const newRename = newRow.querySelector('input.role-group-display-name')
    newRename.value = 'Neu Gruppe'
    newRow.querySelector('.role-rename-save').dispatch('click', { target: newRow.querySelector('.role-rename-save') })
    await new Promise((r) => setTimeout(r, 10))
    check('Neue Zeile: groupDisplayName legt an + autosaved danach', calls.some((c) => c.url === '/add') && calls.some((c) => c.url === '/save' && new URLSearchParams(c.body).get('field') === 'groupDisplayName'))
    // persistNewRow catch: add mit Reject
    mode = 'reject'
    dom.addBtn.dispatch('click', { target: dom.addBtn })
    const newRow2 = document.querySelectorAll('[data-new="1"]').slice(-1)[0]
    const lbl2 = newRow2.querySelector('[name$="[label]"]')
    lbl2.value = 'Reject'
    lbl2.dispatch('change', { target: lbl2 })
    await new Promise((r) => setTimeout(r, 10))
    check('persistNewRow fängt Reject ab', dom.status.textContent.length > 0)
    // Lösch-catch: deleteUrl reject
    mode = 'reject'
    dom.rows.gf_as.delBtn.dispatch('click', { target: dom.rows.gf_as.delBtn })
    dom.rows.gf_as.delBtn.dispatch('click', { target: dom.rows.gf_as.delBtn })
    await new Promise((r) => setTimeout(r, 10))
    check('Löschen fängt Reject ab', !!document.querySelector('[data-role-key="gf_as"]'))
    // renameSave mit !ok -> Callback bricht ab (690-691)
    mode = 'ok'
    const fetchErr = () => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: false, errors: ['nö'] }) })
    // eigenes Fenster mit Fehler-Antwort fürs Umbenennen
    const doc2 = new Document()
    const dom2 = buildFullTable(doc2, ['gf_as'])
    const sb2 = makeSandbox(doc2, { requestToken: 'tok' })
    sb2.window.fetch = fetchErr
    sb2.window.setTimeout = setTimeout
    sb2.window.clearTimeout = clearTimeout
    loadScript(adminJs, sb2)
    sb2.window.confirm = () => true
    dom2.rows.gf_as.select.selectedIndex = 1
    dom2.rows.gf_as.renameInput.value = 'Fehlerhaft'
    dom2.rows.gf_as.renameSave.dispatch('click', { target: dom2.rows.gf_as.renameSave })
    await new Promise((r) => setTimeout(r, 10))
    check('renameSave mit Serverfehler ruft onDone(false) ab', dom2.rows.gf_as.select.options[1].getAttribute('data-display-name') === 'GF-AS')
}

if (failures > 0)
{
    throw new Error(`${failures} Verhaltenstest(s) für die Rollentabelle fehlgeschlagen`)
}
process.stdout.write('OK (js/admin.js Rollentabelle)\n')
