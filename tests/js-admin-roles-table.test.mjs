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

if (failures > 0)
{
    throw new Error(`${failures} Verhaltenstest(s) für die Rollentabelle fehlgeschlagen`)
}
process.stdout.write('OK (js/admin.js Rollentabelle)\n')
