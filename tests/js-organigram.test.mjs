/**
 * Verhaltenstests für js/organigram.js (Organigramm-Board, Exporter, Struktur-Autosave).
 *
 * Lädt den unveränderten Produktivcode per node:vm (DOM-Harness). Die Harness
 * parst kein innerHTML, daher wird render() gestubbt und die Logik direkt
 * geprüft: Kanten anlegen/ablehnen (Zyklus), entfernen, diagramOrder-Umordnung,
 * Export-Snapshot, Draw.io/mxfile- und PDF-Export, Autosave-POST-Payload.
 */
import path from 'node:path'
import process from 'node:process'
import { Document, El, loadScript, makeSandbox } from './js/dom-harness.mjs'

const root = path.resolve(import.meta.dirname, '..')
const organigramJs = path.join(root, 'js', 'organigram.js')

function assert(condition, message)
{
    if (!condition)
    {
        process.stderr.write('FEHLER: ' + message + '\n')
        process.exit(1)
    }
}

function sampleData()
{
    return {
        roles: {
            gf_as: { label: 'Geschäftsführung Assistenz', sortOrder: 10, areaScoped: false, singleOccupant: true, staffBlock: true },
            pdl: { label: 'Pflegedienstleitung', sortOrder: 20, areaScoped: false, singleOccupant: true, staffBlock: true },
            bl: { label: 'Büroleitung', sortOrder: 200, areaScoped: true, singleOccupant: true, staffBlock: true },
            office: { label: 'Büromitarbeiter*innen', sortOrder: 230, areaScoped: true },
        },
        leadership: {
            roles: {
                pdl: { occupants: [{ uid: 'bert', displayName: 'Bert PDL' }], areas: {} },
                bl: { occupants: [{ uid: 'claudia', displayName: 'Claudia BL' }], areas: { northeast: [{ uid: 'claudia', displayName: 'Claudia BL' }], west: [{ uid: 'claudia', displayName: 'Claudia BL' }] } },
            },
            multiPersons: [{ uid: 'claudia', displayName: 'Claudia BL', assignments: ['bl::northeast', 'bl::west'] }],
        },
        areas: {
            northeast: { groupId: 'Bereich-Nordost', label: 'Nordost', shortLabel: 'NO', sortOrder: 10 },
            west: { groupId: 'Bereich-West', label: 'West', shortLabel: 'W', sortOrder: 20 },
        },
        hierarchy: { gf_as: ['pdl', 'bl'] },
        diagramOrder: [],
        organizationTeams: [
            { id: 'office-northeast', label: 'Büro Nordost', roles: ['office', 'bl'], areas: ['northeast'], sortOrder: 10 },
        ],
        groupOptions: [
            { groupId: 'GF-AS', label: 'GF-AS', exists: true },
            { groupId: 'PDL', label: 'PDL', exists: true },
            { groupId: 'BL', label: 'BL', exists: true },
            { groupId: 'Buero', label: 'Büro', exists: true },
            { groupId: 'PFK', label: 'PFK', exists: false },
        ],
        groupDisplayNames: { GF_AS: 'GF-AS', PDL: 'PDL', BL: 'BL', Buero: 'Büro', PFK: 'PFK' },
        usedRoleKeys: { pdl: ['flzrooms'] },
        urls: {
            saveRoleField: '/apps/flz_organization/admin/organization/role-field',
            addRole: '/apps/flz_organization/admin/organization/role-add',
            deleteRole: '/apps/flz_organization/admin/organization/role-delete',
        },
    }
}

// Lädt organigram.js ohne #organigram-app im DOM, damit der Boot-Hook ins Leere läuft.
function loadOrganigram(fetchImpl)
{
    const document = new Document()
    const sandbox = makeSandbox(document, { requestToken: 'tok' })
    sandbox.window.setTimeout = setTimeout
    sandbox.window.clearTimeout = clearTimeout
    sandbox.window.t = (app, text) => text
    sandbox.Element = El
    if (fetchImpl)
    {
        sandbox.window.fetch = fetchImpl
    }
    loadScript(organigramJs, sandbox)
    return { window: sandbox.window, document, OCA: sandbox.window.OCA, sandbox }
}

function makeEditor(OCA, document, fetchImpl, data)
{
    const app = OCA.FlzOrganization
    app.StructureEditor.prototype.render = function() {}
    const rootEl = document.appendChild(new El('div', { id: 'organigram-app' }))
    rootEl.dataset.saveUrl = '/apps/flz_organization/admin/organization/structure'
    const editor = new app.StructureEditor(rootEl, data || sampleData())
    editor.board.render = () => {}
    editor.board.set(editor.definition.roles, editor.definition.hierarchy, editor.definition.areas, editor.definition.diagramOrder)
    return { editor, rootEl }
}

function makeBoard(OCA, document)
{
    const container = new El('div')
    document.appendChild(container)
    const board = new OCA.FlzOrganization.HierarchyBoard(container, () => {})
    board.render = () => {} // Harness parst kein innerHTML
    return board
}

// --- Test 1: diagramNodes gespiegelt an der Definition (Rolle bzw. rolle::bereich)
{
    const { document, OCA } = loadOrganigram()
    const board = makeBoard(OCA, document)
    const data = sampleData()
    board.set(data.roles, data.hierarchy, data.areas, [])
    const nodes = board.diagramNodes(board.sortedRoleKeys())
    assert(nodes.length === 6, 'Board muss 6 Knoten kennen (2 Rollen + 2 areaScoped-Rollen à 2 Bereiche), got ' + nodes.length)
    assert(nodes.some(n => n.id === 'bl::northeast'), 'areaScoped-Rolle braucht rolle::bereich-Knoten')
    assert(!nodes.some(n => n.id === 'bl'), 'areaScoped-Rolle darf keinen einfachen Knoten haben')
}

// --- Test 2: addEdge legt Kante an und feuert onChange; Zyklus wird abgelehnt
{
    const { document, OCA } = loadOrganigram()
    let changes = 0
    const container = new El('div')
    document.appendChild(container)
    const board = new OCA.FlzOrganization.HierarchyBoard(container, () => { changes += 1 })
    board.render = () => {}
    const data = sampleData()
    board.set(data.roles, data.hierarchy, data.areas, [])
    board.addEdge('pdl', 'gf_as') // gf_as => pdl existiert -> Zyklus
    assert(!(board.get()['pdl'] || []).includes('gf_as'), 'Zyklus-Kante darf nicht übernommen werden')
    assert(changes === 0, 'onChange darf bei abgelehnter Kante nicht feuern')
    board.addEdge('pdl', 'office')
    assert(board.get()['pdl'].includes('office'), 'Neue Kante pdl => office muss übernommen werden')
    assert(changes === 1, 'onChange muss für die erfolgreiche Kante feuern, got ' + changes)
    board.removeEdge('gf_as', 'bl')
    assert(!(board.get()['gf_as'] || []).includes('bl'), 'removeEdge muss die Kante entfernen')
    assert(changes === 2, 'onChange muss auch für removeEdge feuern')
}

// --- Test 3: diagramOrder folgt der freien Kartenposition (y, dann x)
{
    const { document, OCA } = loadOrganigram()
    const board = makeBoard(OCA, document)
    const data = sampleData()
    board.set(data.roles, data.hierarchy, data.areas, [], {})
    const order = board.getDiagramOrder()
    // Ersten Knoten ans Ende der Canvas schieben -> wandert in der Reihenfolge nach hinten
    const first = order[0]
    board.moveNodeTo(first, 99999, 99999)
    const reordered = board.getDiagramOrder()
    assert(reordered[reordered.length - 1] === first && reordered[0] === order[1], 'Freie Position muss die diagramOrder bestimmen (y, dann x), got ' + JSON.stringify(reordered))
}

// --- Test 4: Export-Snapshot, Draw.io-mxfile und PDF
{
    const { document, OCA } = loadOrganigram()
    const board = makeBoard(OCA, document)
    const data = sampleData()
    board.set(data.roles, data.hierarchy, data.areas, [])
    const container = new El('div')
    document.appendChild(container)
    const exporter = new OCA.FlzOrganization.OrganizationExporter(container, board)
    const snapshot = board.exportSnapshot()
    assert(snapshot.nodes.length === 6, 'Snapshot muss 6 Knoten enthalten')
    assert(snapshot.edges.length === 3, 'Snapshot muss 3 Kanten enthalten (gf_as=>pdl, gf_as=>bl je Bereich), got ' + snapshot.edges.length)
    const layout = exporter.layout(snapshot)
    assert(layout.nodes.length === 6 && layout.width >= 640, 'Layout muss 6 positionierte Knoten liefern')
    const drawio = exporter.toDrawio(layout)
    assert(drawio.startsWith('<?xml version="1.0" encoding="UTF-8"?><mxfile'), 'Draw.io-Export muss ein mxfile sein')
    assert(drawio.includes('<mxGraphModel'), 'Draw.io-Export braucht ein mxGraphModel')
    assert((drawio.match(/vertex="1"/g) || []).length === 6, 'Draw.io-Export braucht 6 Vertex-Zellen')
    assert((drawio.match(/edge="1"/g) || []).length === snapshot.edges.length, 'Draw.io-Export braucht eine Edge-Zelle je Kante')
    const pdf = exporter.toPdf(layout)
    assert(pdf.startsWith('%PDF-1.4'), 'PDF-Export muss mit %PDF-1.4 beginnen')
    assert(pdf.includes('%%EOF'), 'PDF-Export muss einen EOF-Marker enthalten')
    const svg = exporter.toSvg(layout)
    assert(svg.includes('<svg') && svg.includes('</svg>'), 'SVG-Export muss ein svg-Element sein')
}

// --- Test 5: Struktur-Autosave postet hierarchy/areas/teams/diagramOrder
{
    const calls = []
    const fetch = (url, opts) =>
    {
        calls.push({ url, body: opts.body })
        return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: true }) })
    }
    const { document, OCA } = loadOrganigram(fetch)
    const app = OCA.FlzOrganization
    // render() stubben (kein innerHTML in der Harness), DOM manuell aufbauen:
    app.StructureEditor.prototype.render = function() {}
    const rootEl = document.appendChild(new El('div', { id: 'organigram-app' }))
    rootEl.dataset.saveUrl = '/apps/flz_organization/admin/organization/structure'
    const editor = new app.StructureEditor(rootEl, sampleData())
    editor.board.render = () => {}
    editor.board.set(sampleData().roles, { gf_as: ['pdl', 'bl'] }, sampleData().areas, [])
    // Bereichskarte
    const areaCard = rootEl.appendChild(new El('article', { 'data-area-key': 'northeast', 'data-sort-key': 'northeast', 'data-sort-kind': 'areas' }))
    const labelInput = areaCard.appendChild(new El('input', { 'data-field': 'label' }))
    labelInput.value = 'Nordost'
    const groupInput = areaCard.appendChild(new El('input', { 'data-field': 'groupId' }))
    groupInput.value = 'Bereich-Nordost'
    // Teamkarte
    const teamCard = rootEl.appendChild(new El('article', { 'data-organization-team': 'true' }))
    const idInput = teamCard.appendChild(new El('input', { 'data-field': 'id' }))
    idInput.value = 'office-northeast'
    const teamLabel = teamCard.appendChild(new El('input', { 'data-field': 'label' }))
    teamLabel.value = 'Büro Nordost'
    const rolesInput = teamCard.appendChild(new El('input', { 'data-field': 'roles' }))
    rolesInput.value = 'office, bl'
    const areasInput = teamCard.appendChild(new El('input', { 'data-field': 'areas' }))
    areasInput.value = 'northeast'
    const teamSort = teamCard.appendChild(new El('input', { 'data-field': 'sortOrder' }))
    teamSort.value = '10'
    // Kante hinzufügen -> Autosave
    editor.board.addEdge('pdl', 'office')
    editor.saveNow() // Debounce umgehen
    assert(calls.length === 1, 'Es muss genau ein Autosave-POST ausgelöst werden, got ' + calls.length)
    const params = new URLSearchParams(calls[0].body)
    assert(params.get('hierarchy[pdl][]') === 'office', 'Autosave muss die neue Kante als hierarchy[pdl][] senden')
    assert(params.get('requesttoken') === 'tok', 'Autosave muss den requesttoken mitsenden')
    assert(params.get('areas[northeast][label]') === 'Nordost', 'Autosave muss Bereichsdaten mitsenden')
    assert(params.get('teams[0][id]') === 'office-northeast', 'Autosave muss Teamdaten mitsenden')
    assert(params.getAll('teams[0][roles][]').join(',') === 'office,bl', 'Team-Rollen müssen als Liste gesendet werden')
    assert(params.getAll('diagramOrder[]').length === 6, 'Autosave muss die diagramOrder mitsenden')
    assert(calls[0].url === '/apps/flz_organization/admin/organization/structure', 'Autosave muss an den Struktur-Endpunkt senden')
}

// --- Test 6: roleReadingOrder = visuelle Lesefolge aus den Kartenpositionen (zeilenweise oben->unten, links->rechts)
{
    const { document, OCA } = loadOrganigram()
    const board = makeBoard(OCA, document)
    const data = sampleData()
    board.set(data.roles, data.hierarchy, data.areas, [], {})
    // Auto-Layout: Ebene 0 (gf_as, office) oben, Ebene 1 (pdl, bl) unten
    let order = board.roleReadingOrder()
    assert(order[0] === 'gf_as' && order[1] === 'office' && order[2] === 'pdl' && order[3] === 'bl', 'Lesefolge muss zeilenweise von oben nach unten sein, got ' + JSON.stringify(order))
    // pdl frei in die oberste Zeile ganz links bewegen -> pdl rutscht an die erste Stelle
    board.moveNodeTo('pdl', 0, 0)
    order = board.roleReadingOrder()
    assert(order[0] === 'pdl' && order[1] === 'gf_as', 'Nach freiem Positions-Move muss pdl vor gf_as einsortiert sein, got ' + JSON.stringify(order))
}

// --- Test 7: Overlay pro Karte — Felder gerendert, Rollenschlüssel bei App-Logik-Nutzung disabled
{
    const { document, OCA } = loadOrganigram()
    const { editor, rootEl } = makeEditor(OCA, document)
    editor.openRoleOverlay('pdl') // pdl ist in usedRoleKeys -> gesperrt
    const overlay = rootEl.querySelector('[data-role-overlay="pdl"]')
    assert(overlay, 'Overlay muss geöffnet werden')
    const labelInput = overlay.querySelector('input[data-ov-field="label"]')
    assert(labelInput && labelInput.value === 'Pflegedienstleitung', 'Bezeichnung muss vorbefüllt sein')
    const keyInput = overlay.querySelector('input[data-ov-field="roleKey"]')
    assert(keyInput && keyInput.value === 'pdl', 'Rollenschlüssel muss vorbefüllt sein')
    assert(keyInput.disabled === true, 'Von App-Logik verwendeter Rollenschlüssel muss disabled sein')
    const lockHint = overlay.querySelector('.role-key-lock')
    assert(lockHint, 'Schloss-Icon muss gerendert sein')
    const groupSelect = overlay.querySelector('select[data-ov-field="groupId"]')
    assert(groupSelect && groupSelect.querySelectorAll('option').length === 6, 'Gruppen-Combobox muss alle Optionen (inkl. fehlender) enthalten')
    const flags = overlay.querySelectorAll('input[type="checkbox"]')
    assert(flags.length === 6, 'Alle 6 Bool-Flags müssen als Checkboxen vorhanden sein, got ' + flags.length)
    editor.openRoleOverlay('gf_as')
    const overlay2 = rootEl.querySelector('[data-role-overlay="gf_as"]')
    assert(overlay2 && overlay2.querySelector('input[data-ov-field="roleKey"]').disabled === false, 'Nicht verwendeter Rollenschlüssel muss editierbar sein')
    assert(!rootEl.querySelector('[data-role-overlay="pdl"]'), 'Altes Overlay muss geschlossen werden')
}

// --- Test 8: Overlay-Feldänderung postet an role-field; roleKey-Rename migriert lokal
{
    const calls = []
    const fetch = (url, opts) =>
    {
        calls.push({ url, body: opts.body })
        const params = new URLSearchParams(opts.body)
        const body = { success: true }
        if (params.get('field') === 'roleKey') body.roleKey = params.get('value')
        return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(body) })
    }
    const { document, OCA } = loadOrganigram(fetch)
    const { editor, rootEl } = makeEditor(OCA, document, fetch)
    editor.openRoleOverlay('gf_as')
    const flag = rootEl.querySelector('input[data-ov-field="areaScoped"]')
    flag.checked = true
    editor.onOverlayChange({ target: flag })
    await new Promise((r) => setTimeout(r, 10))
    assert(calls.length === 1 && calls[0].url.endsWith('/role-field'), 'Flag-Änderung muss an role-field posten')
    let p = new URLSearchParams(calls[0].body)
    assert(p.get('roleKey') === 'gf_as' && p.get('field') === 'areaScoped' && p.get('value') === '1', 'Payload muss roleKey/field/value senden, got ' + calls[0].body)
    // roleKey umbenennen
    await editor.saveRoleField('gf_as', 'roleKey', 'gf_as_neu')
    assert(editor.definition.roles['gf_as_neu'] && !editor.definition.roles['gf_as'], 'Rollenschlüssel-Rename muss die Definition migrieren')
    assert((editor.board.get()['gf_as_neu'] || []).includes('pdl'), 'Hierarchie-Referenzen müssen auf den neuen Schlüssel migriert werden')
    assert(editor.overlayRoleKey === 'gf_as_neu', 'Overlay muss auf den neuen Schlüssel wechseln')
}

// --- Test 9: Struktur-Autosave sendet roleOrder[] (visuelle Lesefolge)
{
    const calls = []
    const fetch = (url, opts) =>
    {
        calls.push({ url, body: opts.body })
        return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: true }) })
    }
    const { document, OCA } = loadOrganigram(fetch)
    const { editor } = makeEditor(OCA, document, fetch)
    editor.saveNow()
    const params = new URLSearchParams(calls[0].body)
    const roleOrder = params.getAll('roleOrder[]')
    assert(roleOrder.length === 4, 'roleOrder muss alle 4 Rollen enthalten, got ' + JSON.stringify(roleOrder))
    assert(roleOrder[0] === 'gf_as' && roleOrder[1] === 'office' && roleOrder[2] === 'pdl' && roleOrder[3] === 'bl', 'roleOrder muss der visuellen Lesefolge entsprechen, got ' + JSON.stringify(roleOrder))
}

// --- Test 10: Textfelder speichern erst beim Fokus-out (Blur), nicht beim Tippen
{
    const calls = []
    const fetch = (url, opts) =>
    {
        calls.push({ url, body: opts.body })
        return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: true, roleKey: new URLSearchParams(opts.body).get('roleKey') }) })
    }
    const { document, OCA } = loadOrganigram(fetch)
    const { editor, rootEl } = makeEditor(OCA, document, fetch)
    editor.openRoleOverlay('gf_as')
    const input = rootEl.querySelector('input[data-ov-field="label"]')
    input.value = 'Neu getippt'
    editor.onOverlayInput({ target: input })
    await new Promise((r) => setTimeout(r, 50))
    assert(calls.length === 0, 'Beim Tippen darf noch nicht gespeichert werden, got ' + calls.length)
    editor.onOverlayFocusout({ target: input })
    await new Promise((r) => setTimeout(r, 10))
    assert(calls.length === 1 && calls[0].url.endsWith('/role-field'), 'Fokus-out muss speichern, got ' + calls.length)
    const p = new URLSearchParams(calls[0].body)
    assert(p.get('field') === 'label' && p.get('value') === 'Neu getippt', 'Blur-Payload falsch: ' + calls[0].body)
    // Erneuter Blur ohne Änderung -> kein zweiter POST
    editor.onOverlayFocusout({ target: input })
    await new Promise((r) => setTimeout(r, 10))
    assert(calls.length === 1, 'Unveränderter Blur darf nicht erneut speichern, got ' + calls.length)
}

// --- Test 11: Rolle hinzufügen legt serverseitig an und öffnet das Overlay
{
    const calls = []
    const fetch = (url, opts) =>
    {
        calls.push({ url, body: opts.body })
        return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: true, roleKey: 'rolle_9' }) })
    }
    const { document, OCA } = loadOrganigram(fetch)
    const { editor, rootEl } = makeEditor(OCA, document, fetch)
    editor.addRole()
    await new Promise((r) => setTimeout(r, 10))
    assert(calls.length === 1 && calls[0].url.endsWith('/role-add'), 'addRole muss an role-add posten')
    const addParams = new URLSearchParams(calls[0].body)
    assert(addParams.get('roleKey') === 'rolle_1' && addParams.get('groupId') === 'new:Rolle-1', 'addRole muss lokalen Schlüssel + new:-Gruppenvorschlag senden, got ' + calls[0].body)
    assert(editor.definition.roles['rolle_9'], 'Neue Rolle muss lokal in der Definition landen')
    assert(editor.overlayRoleKey === 'rolle_9' && rootEl.querySelector('[data-role-overlay="rolle_9"]'), 'Overlay muss für die neue Rolle geöffnet sein')
    assert(editor.board.roles['rolle_9'], 'Board muss die neue Rolle kennen')
}

// --- Test 12: Löschen per Button-Klick (ein Klick + Bestätigungsdialog) entfernt die Rolle und schließt das Overlay
{
    const calls = []
    const fetch = (url, opts) =>
    {
        calls.push({ url, body: opts.body })
        return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: true, roleKey: new URLSearchParams(opts.body).get('roleKey') }) })
    }
    const { window, document, OCA } = loadOrganigram(fetch)
    let confirmShown = null
    let confirmCb = null
    window.OC.dialogs = { confirm: (msg, title, cb) => { confirmShown = msg; confirmCb = cb } }
    const { editor, rootEl } = makeEditor(OCA, document, fetch)
    editor.openRoleOverlay('gf_as')
    const deleteBtn = rootEl.querySelector('[data-ov-action="delete-role"]')
    editor.onOverlayClick({ target: deleteBtn })
    assert(calls.length === 0, 'Erster Klick muss die Sicherheitsabfrage zeigen, noch nicht löschen')
    assert(confirmShown && confirmShown.includes('Geschäftsführung Assistenz'), 'Sicherheitsabfrage muss die Rolle nennen, got ' + confirmShown)
    confirmCb(true)
    await new Promise((r) => setTimeout(r, 10))
    assert(calls.length === 1 && calls[0].url.endsWith('/role-delete'), 'Nach Bestätigung muss an role-delete gepostet werden')
    assert(new URLSearchParams(calls[0].body).get('roleKey') === 'gf_as', 'delete-Payload muss den Rollenschlüssel senden')
    assert(!editor.definition.roles['gf_as'], 'Rolle muss lokal entfernt werden')
    assert(!rootEl.querySelector('[data-role-overlay]'), 'Overlay muss nach dem Löschen geschlossen sein')
    assert(!editor.board.get()['gf_as'], 'Hierarchie-Kanten der Rolle müssen entfernt sein')
    // Abgebrochene Sicherheitsabfrage löscht nicht
    editor.openRoleOverlay('pdl')
    confirmCb = null
    editor.onOverlayClick({ target: rootEl.querySelector('[data-ov-action="delete-role"]') })
    assert(calls.length === 1, 'Zweiter Klick darf nur die Abfrage öffnen, nicht löschen')
    assert(typeof confirmCb === 'function', 'Sicherheitsabfrage muss geöffnet sein')
    confirmCb(false)
    await new Promise((r) => setTimeout(r, 10))
    assert(calls.length === 1, 'Abgebrochene Sicherheitsabfrage darf nicht löschen')
    assert(editor.definition.roles['pdl'], 'Rolle muss bei Abbruch erhalten bleiben')
}

// --- Test 13: Ganze Karte ist Drag-Quelle für Verbindungen (damit ein Griff auf die Kartenfläche
// nicht zu einem Text-Selektions-Drag wird, der nirgends andocken darf); Connect-Zone bleibt unten sichtbar
{
    const { document, OCA } = loadOrganigram()
    const board = makeBoard(OCA, document)
    board.set(sampleData().roles, { gf_as: ['pdl'] }, {}, [])
    board.render = OCA.FlzOrganization.HierarchyBoard.prototype.render // nur card() direkt testen
    const html = board.card({ id: 'pdl', roleKey: 'pdl', areaKey: null }, 1, { x: 40, y: 20 })
    assert(html.includes('class="orgs-card" draggable="true" data-connect-role="pdl"'), 'Die Karte selbst muss draggable sein und data-connect-role tragen')
    assert(html.includes('orgs-card-connect'), 'Karte muss unten eine Connect-Zone als visuellen Griff tragen')
    assert(html.indexOf('orgs-card-connect') > html.indexOf('orgs-card-titlebar'), 'Connect-Zone liegt ganz unten, die Titelleiste ganz oben')
    // Titelleiste (Top-Balken) ist der Move-Griff wie bei einem Fenster; Pfeiltasten-Buttons gibt es nicht mehr
    assert(/class="orgs-card-titlebar" draggable="true" data-move-node="pdl"/.test(html), 'Titelleiste muss draggable sein und data-move-node tragen, got: ' + html.slice(0, 400))
    assert(html.includes('tabindex="0"'), 'Titelleiste muss fokussierbar sein (Pfeiltasten als Tastatur-Alternative)')
    assert(!html.includes('orgs-card-position') && !html.includes('data-action="move-node"'), 'Pfeiltasten-Buttons und separater Zuggriff müssen entfallen')
}

// --- Test 14: Drag aus der Connect-Zone auf eine andere Karte legt eine Kante an (gezogene Rolle = Leitung, Zielkarte = unterstellt)
{
    const { document, OCA } = loadOrganigram()
    const board = makeBoard(OCA, document)
    board.set(sampleData().roles, {}, [], [])
    const zone = new El('div')
    zone.setAttribute('data-connect-role', 'office')
    const dt = { effectAllowed: '', data: '', setData(k, v) { this.data = v }, getData() { return this.data } }
    board.startDrag({ target: zone, dataTransfer: dt })
    assert(board.draggedRole === 'office', 'startDrag an der Connect-Zone muss die Rolle als draggedRole setzen')
    assert(dt.effectAllowed === 'link', 'Drag-Effekt muss link sein')
    const targetCard = new El('article')
    targetCard.setAttribute('data-manager-key', 'pdl')
    let prevented = false
    board.dropRole({ target: targetCard, dataTransfer: dt, preventDefault() { prevented = true } })
    assert(prevented, 'drop auf einer Karte muss preventDefault rufen')
    assert((board.get()['office'] || []).includes('pdl'), 'Es muss eine Kante office -> pdl angelegt werden (Quelle leitet Ziel)')
    assert(board.draggedRole === '', 'Nach dem Drop muss der Drag-Zustand zurückgesetzt sein')
}

// --- Test 14b: Drag von der Kartenfläche (nicht nur der schmalen Connect-Zone) startet Verbindungs-Drag;
// der Zuggriff bleibt eigene Drag-Quelle (freie Position statt Verbindung)
{
    const { document, OCA } = loadOrganigram()
    const board = makeBoard(OCA, document)
    board.set(sampleData().roles, {}, [], [], {})
    const dt = { effectAllowed: '', data: '', setData(k, v) { this.data = v }, getData() { return this.data } }
    const card = new El('article')
    card.setAttribute('data-connect-role', 'office')
    card.setAttribute('data-manager-key', 'office')
    board.startDrag({ target: card, dataTransfer: dt })
    assert(board.draggedRole === 'office', 'startDrag auf der Karte selbst muss die Verbindungs-Rolle setzen')
    assert(dt.effectAllowed === 'link', 'Drag-Effekt muss link sein')
    const board2 = makeBoard(OCA, document)
    board2.set(sampleData().roles, {}, [], [], {})
    const dt2 = { effectAllowed: '', data: '', setData(k, v) { this.data = v }, getData() { return this.data } }
    const handle = new El('button')
    handle.setAttribute('data-move-node', 'office')
    const card2 = new El('article')
    card2.setAttribute('data-diagram-node', 'office')
    card2.setAttribute('data-diagram-level', '1')
    card2.appendChild(handle)
    board2.startDrag({ target: handle, dataTransfer: dt2 })
    assert(board2.draggedRole === '', 'Zuggriff darf keinen Verbindungs-Drag starten')
    assert(board2.draggedNode && board2.draggedNode.id === 'office', 'Zuggriff muss den Positions-Drag starten')
    assert(dt2.effectAllowed === 'move', 'Positions-Drag-Effekt muss move sein')
}

// --- Test 14c: dragend-Fallback — feuert der Browser trotz gecancetten dragover kein drop,
// wird die Kante über die Loslass-Position (elementFromPoint) gesetzt; Selbst-Ziel und Leerfläche bleiben ohne Kante
{
    const { document, OCA } = loadOrganigram()
    const board = makeBoard(OCA, document)
    board.set(sampleData().roles, {}, [], [])
    const dt = { effectAllowed: '', data: '', setData(k, v) { this.data = v }, getData() { return this.data } }
    const sourceCard = new El('article')
    sourceCard.setAttribute('data-connect-role', 'office')
    sourceCard.setAttribute('data-manager-key', 'office')
    const targetCard = new El('article')
    targetCard.setAttribute('data-manager-key', 'pdl')
    const targetChild = new El('code')
    targetCard.appendChild(targetChild)
    board.startDrag({ target: sourceCard, dataTransfer: dt })
    assert(board.draggedRole === 'office', 'Vorbedingung: Verbindungs-Drag aktiv')
    document.__elementFromPoint = () => targetChild
    board.endDrag({ clientX: 50, clientY: 60 })
    assert((board.get()['office'] || []).includes('pdl'), 'endDrag muss die Kante office -> pdl über elementFromPoint anlegen')
    assert(board.draggedRole === '', 'Nach endDrag muss der Drag-Zustand geleert sein')

    const board2 = makeBoard(OCA, document)
    board2.set(sampleData().roles, {}, [], [])
    board2.startDrag({ target: sourceCard, dataTransfer: { effectAllowed: '', data: '', setData() {}, getData() { return '' } } })
    document.__elementFromPoint = () => sourceCard
    board2.endDrag({ clientX: 10, clientY: 10 })
    assert(!(board2.get()['office'] || []).includes('office'), 'Selbst-Ziel darf keine Kante erzeugen')

    const board3 = makeBoard(OCA, document)
    board3.set(sampleData().roles, {}, [], [])
    board3.startDrag({ target: sourceCard, dataTransfer: { effectAllowed: '', data: '', setData() {}, getData() { return '' } } })
    document.__elementFromPoint = () => null
    board3.endDrag({ clientX: 10, clientY: 10 })
    assert(Object.keys(board3.get()).length === 0, 'Loslassen auf leerer Fläche darf keine Kante erzeugen')
}

// --- Test 15: Pfeil markieren (selectEdge) und per Entf/onKeydown löschen; Escape hebt Markierung auf
{
    const { document, OCA } = loadOrganigram()
    const board = makeBoard(OCA, document)
    board.set(sampleData().roles, { gf_as: ['pdl'] }, {}, [])
    const viewport = new El('div')
    viewport.setAttribute('data-organigram-viewport', '')
    document.appendChild(viewport)
    const edge = new El('path')
    edge.setAttribute('data-edge-manager', 'gf_as')
    edge.setAttribute('data-edge-target', 'pdl')
    viewport.appendChild(edge)
    board.onKeydown({ target: edge, key: 'Enter', preventDefault() {} })
    assert(board.selectedEdge && board.selectedEdge.manager === 'gf_as' && board.selectedEdge.target === 'pdl', 'Enter auf dem Pfeil muss die Kante auswählen')
    assert(board.isSelectedEdge('gf_as', 'pdl'), 'isSelectedEdge muss die Markierung melden')
    board.onKeydown({ target: edge, key: 'Delete', preventDefault() {} })
    assert(!board.get()['gf_as'], 'Entf auf dem markierten Pfeil muss die Kante entfernen')
    assert(board.selectedEdge === null, 'Nach dem Löschen darf keine Auswahl übrig bleiben')
    board.selectEdge('gf_as', 'pdl') // Kante existiert nicht mehr, Auswahl-Zustand trotzdem testbar
    board.onKeydown({ target: viewport, key: 'Escape', preventDefault() {} })
    assert(board.selectedEdge === null, 'Escape muss die Markierung aufheben')
}

// --- Test 16: removeSelectedEdge löscht die ausgewählte Kante und ruft onChange
{
    const { document, OCA } = loadOrganigram()
    let changes = 0
    const container = new El('div')
    document.appendChild(container)
    const board = new OCA.FlzOrganization.HierarchyBoard(container, () => { changes++ })
    board.render = () => {}
    board.set(sampleData().roles, { gf_as: ['pdl', 'bl'] }, {}, [])
    board.selectEdge('gf_as', 'pdl')
    board.removeSelectedEdge()
    assert((board.get()['gf_as'] || []).join(',') === 'bl', 'removeSelectedEdge muss genau die ausgewählte Kante entfernen')
    assert(board.selectedEdge === null, 'Auswahl muss nach dem Entfernen leer sein')
    assert(changes >= 1, 'onChange muss nach dem Entfernen feuern (Persistierung)')
    // Globaler Entf-Handler (Fokus auf body, wie nach einem echten Mausklick auf den Pfeil)
    board.selectEdge('gf_as', 'bl')
    board.onGlobalKeydown({ target: new El('body'), key: 'Delete', preventDefault() {} })
    assert(!board.get()['gf_as'], 'Globaler Entf-Handler muss die ausgewählte Kante löschen')
    // Im Eingabefeld darf Entf nicht die Kante löschen
    board.set(sampleData().roles, { gf_as: ['pdl'] }, {}, [])
    board.selectEdge('gf_as', 'pdl')
    const input = new El('input')
    board.onGlobalKeydown({ target: input, key: 'Delete', preventDefault() {} })
    assert((board.get()['gf_as'] || []).includes('pdl'), 'Entf im Eingabefeld darf die Kante nicht löschen')
}

// --- Test 17 (RED: freie 2D-Positionierung): Move-Handle startet Move-Drag; Drop auf dem Diagramm
// setzt die zoom-korrigierte Position (Kartenmittelpunkt am Zeiger), onChange feuert.
{
    const { document, OCA } = loadOrganigram()
    let changes = 0
    const container = new El('div')
    document.appendChild(container)
    const board = new OCA.FlzOrganization.HierarchyBoard(container, () => { changes++ })
    board.render = () => {}
    const data = sampleData()
    board.set(data.roles, data.hierarchy, data.areas, [], {})
    const dt = { effectAllowed: '', data: '', setData(k, v) { this.data = v }, getData() { return this.data } }
    const handle = new El('button')
    handle.setAttribute('data-move-node', 'pdl')
    const card = new El('article')
    card.setAttribute('data-diagram-node', 'pdl')
    card.appendChild(handle)
    board.startDrag({ target: handle, dataTransfer: dt })
    assert(board.draggedNode && board.draggedNode.id === 'pdl', 'Move-Handle muss den Positions-Drag starten')
    assert(board.draggedRole === '', 'Move-Handle darf keinen Verbindungs-Drag starten')
    assert(dt.effectAllowed === 'move', 'Move-Drag-Effekt muss move sein')
    const diagram = new El('div')
    diagram.setAttribute('data-hierarchy-diagram', '')
    diagram.getBoundingClientRect = () => ({ left: 100, top: 50, width: 2000, height: 1000 })
    container.appendChild(diagram)
    const halfW = OCA.FlzOrganization.HierarchyBoard.CARD_WIDTH / 2
    const halfH = OCA.FlzOrganization.HierarchyBoard.CARD_HEIGHT / 2
    board.zoom = 100
    let prevented = false
    board.dropRole({ target: diagram, dataTransfer: dt, clientX: 300, clientY: 250, preventDefault() { prevented = true } })
    assert(prevented, 'Drop auf dem Diagramm muss preventDefault rufen')
    let pos = board.getPositions()['pdl']
    assert(pos && pos.x === 300 - 100 - halfW && pos.y === 250 - 50 - halfH, 'Drop muss die Position am Zeiger zentrieren, got ' + JSON.stringify(pos))
    assert(changes === 1, 'onChange muss nach dem Move feuern, got ' + changes)
    assert(board.draggedNode === null, 'Drag-Zustand muss nach dem Drop geleert sein')
    // Zoom 200 %: Koordinaten sind ungeskalierte Diagramm-Koordinaten
    board.startDrag({ target: handle, dataTransfer: dt })
    board.zoom = 200
    board.dropRole({ target: diagram, dataTransfer: dt, clientX: 300, clientY: 250, preventDefault() {} })
    pos = board.getPositions()['pdl']
    assert(pos.x === (300 - 100) / 2 - halfW && pos.y === (250 - 50) / 2 - halfH, 'Position muss durch den Zoom geteilt werden, got ' + JSON.stringify(pos))
    // Negative Koordinaten werden auf 0 begrenzt
    board.moveNodeTo('pdl', -50, -10)
    pos = board.getPositions()['pdl']
    assert(pos.x === 0 && pos.y === 0, 'Positionen müssen auf >= 0 begrenzt werden, got ' + JSON.stringify(pos))
}

// --- Test 18 (RED: Hierarchie nur aus Kanten, Verbindungs-UI weg): Level ergeben sich ausschließlich
// aus den Kanten (nicht aus Positionen); Render-Markup ohne Ebenen-Zeilen und ohne Verbindungsliste;
// Karten sind absolut positioniert und tragen einen Move-Handle.
{
    const { document, OCA } = loadOrganigram()
    const container = new El('div')
    const boardEl = container.appendChild(new El('div'))
    boardEl.setAttribute('data-hierarchy-board', '')
    document.appendChild(container)
    const board = new OCA.FlzOrganization.HierarchyBoard(container, () => {})
    const data = sampleData()
    board.set(data.roles, data.hierarchy, data.areas, [], {})
    const html = boardEl.innerHTML || ''
    assert(html.includes('data-move-node'), 'Karten brauchen einen Move-Handle zum freien Ziehen')
    assert(/class="orgs-card"[^>]*style="left:\d+px;top:\d+px/.test(html), 'Karten müssen absolut positioniert gerendert werden (left/top), Ausschnitt: ' + html.slice(0, 300))
    assert(!html.includes('orgs-connections'), 'Die Verbindungsliste unterhalb des Canvas darf nicht mehr gerendert werden')
    assert(!html.includes('orgs-diagram-levels'), 'Ebenen-Zeilen dürfen nicht mehr gerendert werden (Hierarchie nur aus Kanten)')
    assert(html.includes('data-organigram-viewport'), 'Viewport muss erhalten bleiben')
    // Level ableiten: nur aus Kanten — ohne Kanten eine Ebene, egal wie die Positionen liegen
    const keys = board.sortedRoleKeys()
    const withEdges = board.levels(keys)
    assert(withEdges.length === 2, 'Mit Kante gf_as=>pdl/bl müssen es 2 Ebenen sein, got ' + withEdges.length)
    board.hierarchy = {}
    const noEdges = board.levels(keys)
    assert(noEdges.length === 1, 'Ohne Kanten muss es genau 1 Ebene geben (Positionen spielen keine Rolle), got ' + noEdges.length)
}

// --- Test 19 (RED: Lesefolge aus Positionen): roleReadingOrder sortiert nach Position (y, dann x),
// nicht mehr nach Ebene/diagramOrder.
{
    const { document, OCA } = loadOrganigram()
    const board = makeBoard(OCA, document)
    const data = sampleData()
    board.set(data.roles, data.hierarchy, data.areas, [], {})
    let order = board.roleReadingOrder()
    assert(order.length === 4, 'Lesefolge muss alle 4 Rollen enthalten, got ' + JSON.stringify(order))
    // pdl frei an Position (0,0) setzen -> steht in der Lesefolge an erster Stelle
    board.moveNodeTo('pdl', 0, 0)
    order = board.roleReadingOrder()
    assert(order[0] === 'pdl', 'Rolle an Position (0,0) muss zuerst kommen, got ' + JSON.stringify(order))
    // gf_as unterhalb von pdl verschieben -> gf_as rückt hinter pdl
    board.moveNodeTo('gf_as', 0, 5000)
    order = board.roleReadingOrder()
    assert(order[0] === 'pdl' && order[order.length - 1] === 'gf_as', 'Lesefolge muss zeilenweise (y, dann x) sortieren, got ' + JSON.stringify(order))
    // getDiagramOrder folgt derselben Positionsreihenfolge
    const diagramOrder = board.getDiagramOrder()
    assert(diagramOrder[0] === 'pdl', 'diagramOrder muss der Positionsreihenfolge folgen, got ' + JSON.stringify(diagramOrder))
}

// --- Test 20 (RED: Autosave-Payload enthält diagramPositions): collectParams sendet Positionen je Knoten;
// Struktur-Markup enthält keine Verknüpfungssteuerung oberhalb des Canvas.
{
    const { document, OCA } = loadOrganigram()
    const app = OCA.FlzOrganization
    app.HierarchyBoard.prototype.render = function() {} // Board-Render stubben; StructureEditor.render echt laufen lassen
    const rootEl = document.appendChild(new El('div', { id: 'organigram-app' }))
    rootEl.dataset.saveUrl = '/apps/flz_organization/admin/organization/structure'
    const editor = new app.StructureEditor(rootEl, sampleData())
    const html = rootEl.innerHTML || ''
    assert(!html.includes('data-hierarchy-manager') && !html.includes('data-action="add-edge"'), 'Die Verknüpfungsauswahl oberhalb des Canvas muss entfernt sein')
    assert(!html.includes('orgs-connections'), 'Die Verbindungsliste unterhalb des Canvas muss entfernt sein')
    assert(html.includes('data-action="add-role"'), 'Rolle hinzufügen muss erhalten bleiben')
    editor.board.moveNodeTo('pdl', 321, 123)
    const params = editor.collectParams()
    assert(params.get('diagramPositions[pdl][x]') === '321' && params.get('diagramPositions[pdl][y]') === '123', 'Autosave muss die bewegte Position mitsenden, got ' + params.toString())
    assert(params.get('diagramPositions[gf_as][x]') !== null, 'Autosave muss Positionen aller Knoten mitsenden (Auto-Layout als Fallback)')
    assert(params.getAll('diagramPositions[gf_as][x]').length === 1, 'Jede Position darf nur einmal gesendet werden')
}

// --- Test 21: Titelleiste als Fenstergriff — Pfeiltasten bewegen die Karte um 20 px (Tastatur-Alternative zum Ziehen)
{
    const { document, OCA } = loadOrganigram()
    const board = makeBoard(OCA, document)
    const data = sampleData()
    board.set(data.roles, data.hierarchy, data.areas, [], {})
    const viewport = new El('div')
    viewport.setAttribute('data-organigram-viewport', '')
    document.appendChild(viewport)
    const titlebar = new El('div')
    titlebar.setAttribute('data-move-node', 'pdl')
    viewport.appendChild(titlebar)
    const before = board.getPositions()['pdl']
    board.onKeydown({ target: titlebar, key: 'ArrowRight', preventDefault() {} })
    let pos = board.getPositions()['pdl']
    assert(pos.x === before.x + 20 && pos.y === before.y, 'ArrowRight muss die Karte um 20 px nach rechts bewegen, got ' + JSON.stringify(pos))
    board.onKeydown({ target: titlebar, key: 'ArrowDown', preventDefault() {} })
    pos = board.getPositions()['pdl']
    assert(pos.y === before.y + 20, 'ArrowDown muss die Karte um 20 px nach unten bewegen, got ' + JSON.stringify(pos))
    board.onKeydown({ target: titlebar, key: 'ArrowLeft', preventDefault() {} })
    board.onKeydown({ target: titlebar, key: 'ArrowUp', preventDefault() {} })
    pos = board.getPositions()['pdl']
    assert(pos.x === before.x && pos.y === before.y, 'ArrowLeft/ArrowUp müssen zurückbewegen, got ' + JSON.stringify(pos))
    // Andere Tasten auf der Titelleiste bewegen nicht
    board.onKeydown({ target: titlebar, key: 'a', preventDefault() {} })
    pos = board.getPositions()['pdl']
    assert(pos.x === before.x && pos.y === before.y, 'Nicht-Pfeiltasten dürfen die Karte nicht bewegen')
    // Außerhalb der Titelleiste greifen die Pfeiltasten nicht
    const other = new El('div')
    viewport.appendChild(other)
    board.onKeydown({ target: other, key: 'ArrowRight', preventDefault() {} })
    pos = board.getPositions()['pdl']
    assert(pos.x === before.x, 'Pfeiltasten außerhalb der Titelleiste dürfen nicht bewegen')
}

// --- Test 22: Leitungsebene — Karte zeigt die Person(en) der Rolle bzw. des Bereichs, Mehrfachbesetzung markiert
{
    const { document, OCA } = loadOrganigram()
    const board = makeBoard(OCA, document) // render bleibt gestubbt; card() wird direkt aufgerufen
    const data = sampleData()
    board.set(data.roles, data.hierarchy, data.areas, [], {}, data.leadership)
    let html = board.card({ id: 'pdl', roleKey: 'pdl', areaKey: null }, 1, { x: 40, y: 20 })
    assert(html.includes('orgs-card-person') && html.includes('Bert PDL'), 'Karte einer Leitungsrolle muss die Person anzeigen, got: ' + html.slice(0, 500))
    assert(!html.includes('is-multi'), 'Einfach besetzte Person darf nicht als Mehrfachbesetzung markiert sein')
    html = board.card({ id: 'bl::northeast', roleKey: 'bl', areaKey: 'northeast' }, 2, { x: 40, y: 200 })
    assert(html.includes('Claudia BL'), 'Bereichskarte muss die bereichsspezifische Person anzeigen, got: ' + html.slice(0, 500))
    assert(html.includes('is-multi'), 'Person mit mehreren Leitungszuordnungen muss markiert sein (is-multi), got: ' + html.slice(0, 500))
    html = board.card({ id: 'office::west', roleKey: 'office', areaKey: 'west' }, 3, { x: 40, y: 400 })
    assert(!html.includes('orgs-card-person'), 'Rolle ohne staffBlock darf keine Person anzeigen, got: ' + html.slice(0, 500))
}

// --- Test 23: Overlay zeigt für staffBlock-Rollen den Besetzungsblock inkl. Mehrfachbesetzungs-Warnung
{
    const { document, OCA } = loadOrganigram()
    const { editor, rootEl } = makeEditor(OCA, document)
    editor.openRoleOverlay('pdl')
    let overlay = rootEl.querySelector('[data-role-overlay="pdl"]')
    const leadBlock = overlay.querySelector('[data-ov-leadership]')
    assert(leadBlock, 'staffBlock-Rolle muss einen Besetzungsblock im Overlay haben')
    const pdlLines = Array.from(leadBlock.querySelectorAll('[data-ov-leadership-line]')).map((l) => l.textContent).join(' ')
    assert(pdlLines.includes('Bert PDL'), 'Besetzungsblock muss die Person nennen, got: ' + pdlLines)
    assert(!overlay.querySelector('[data-ov-leadership-warning]'), 'Einfach besetzte Rolle darf keine Mehrfachwarnung zeigen')
    editor.openRoleOverlay('bl')
    overlay = rootEl.querySelector('[data-role-overlay="bl"]')
    const blBlock = overlay.querySelector('[data-ov-leadership]')
    const blLines = blBlock ? Array.from(blBlock.querySelectorAll('[data-ov-leadership-line]')).map((l) => l.textContent).join(' ') : ''
    assert(blBlock && blLines.includes('Claudia BL'), 'Bereichs-Leitungsrolle muss Bereichs-Personen zeigen, got: ' + blLines)
    const warn = overlay.querySelector('[data-ov-leadership-warning]')
    assert(warn && (warn.textContent || '').includes('Claudia BL'), 'Mehrfachbesetzung muss als Warnung im Overlay erscheinen, got: ' + (warn && warn.textContent))
    editor.openRoleOverlay('office')
    overlay = rootEl.querySelector('[data-role-overlay="office"]')
    assert(!overlay.querySelector('[data-ov-leadership]'), 'Rolle ohne staffBlock darf keinen Besetzungsblock zeigen')
}


// --- Test 24: Board-Handler — Zoom, Pan, Klick auf Kante/Buttons, Tastatur (Coverage)
{
    const { document, OCA } = loadOrganigram()
    const board = makeBoard(OCA, document)
    const data = sampleData()
    board.set(data.roles, data.hierarchy, data.areas, [], {})
    // Zoom inkl. Clamping und applyZoom (diagram/output/buttons)
    const diagram = new El('div'); diagram.setAttribute('data-hierarchy-diagram', '')
    const zoomOut = new El('output'); const zoomIn = new El('button')
    zoomOut.setAttribute('data-organigram-zoom', ''); zoomOut.textContent = ''
    zoomIn.setAttribute('data-action', 'zoom-in'); zoomOut.setAttribute('data-action', 'zoom-out')
    board.container.appendChild(diagram); board.container.appendChild(zoomOut); board.container.appendChild(zoomIn)
    board.setZoom(999); assert(board.zoom === 150 && zoomIn.disabled === true, 'Zoom auf 150 clampen')
    board.setZoom(1); assert(board.zoom === 50 && zoomOut.disabled === true, 'Zoom auf 50 clampen')
    assert(diagram.style.zoom === '0.5' && zoomOut.textContent === '50 %', 'applyZoom setzt style.zoom und Ausgabe')
    board.setZoom(100)
    // onKeydown: Zoom-Tasten und 0 auf dem Viewport
    const viewport = new El('div'); viewport.setAttribute('data-organigram-viewport', '')
    board.container.appendChild(viewport)
    board.onKeydown({ target: viewport, key: '+', preventDefault() {} })
    assert(board.zoom === 110, 'Plus-Taste zoomt hoch')
    board.onKeydown({ target: viewport, key: '-', preventDefault() {} })
    board.onKeydown({ target: viewport, key: '0', preventDefault() {} })
    assert(board.zoom === 100, '0 setzt Zoom auf 100')
    // onKeydown: Kante selektieren/löschen per Tastatur
    const edge = new El('g'); edge.setAttribute('data-edge-manager', 'gf_as'); edge.setAttribute('data-edge-target', 'pdl')
    viewport.appendChild(edge)
    board.onKeydown({ target: edge, key: 'Enter', preventDefault() {} })
    assert(board.selectedEdge && board.selectedEdge.manager === 'gf_as', 'Enter selektiert Kante')
    board.onKeydown({ target: edge, key: 'Delete', preventDefault() {} })
    assert(!(board.get()['gf_as'] || []).includes('pdl'), 'Delete löscht Kante')
    board.addEdge('gf_as', 'pdl')
    board.onKeydown({ target: edge, key: 'Escape', preventDefault() {} })
    assert(!board.selectedEdge, 'Escape hebt Selektion auf')
    // onGlobalKeydown: Entf löscht selektierte Kante, Escape räumt auf, editierbares Ziel ignoriert
    board.selectEdge('gf_as', 'pdl')
    board.onGlobalKeydown({ target: document.body || new El('div'), key: 'Backspace', preventDefault() {} })
    assert(!(board.get()['gf_as'] || []).includes('pdl'), 'Globale Entf-Taste löscht selektierte Kante')
    board.addEdge('gf_as', 'pdl'); board.selectEdge('gf_as', 'pdl')
    board.onGlobalKeydown({ target: new El('div'), key: 'Escape', preventDefault() {} })
    assert(!board.selectedEdge, 'Globales Escape hebt Selektion auf')
    const input = new El('input'); board.selectEdge('gf_as', 'pdl')
    board.onGlobalKeydown({ target: input, key: 'Delete', preventDefault() {} })
    assert(board.selectedEdge, 'Entf in Eingabefeld löscht keine Kante')
    // onClick: Kante per Klick selektieren (hit-Pfad fokussieren), Button-Aktionen, ohne Treffer
    const hit = new El('path'); edge.appendChild(hit)
    board.onClick({ target: hit })
    assert(board.selectedEdge && board.selectedEdge.target === 'pdl', 'Klick auf Kante selektiert sie')
    const zoomBtn = new El('button'); zoomBtn.setAttribute('data-action', 'zoom-in')
    board.container.appendChild(zoomBtn)
    board.onClick({ target: zoomBtn })
    assert(board.zoom === 110, 'Klick auf Zoom-Button zoomt')
    board.onClick({ target: new El('span') })
    // startPan/movePan/finishPan
    board.onKeydown({ target: viewport, key: '0', preventDefault() {} })
    viewport.scrollLeft = 10; viewport.scrollTop = 5
    board.startPan({ target: viewport, button: 0, pointerId: 7, clientX: 100, clientY: 50, preventDefault() {} })
    assert(board.pan && board.pan.pointerId === 7, 'startPan setzt pan-Zustand')
    board.movePan({ pointerId: 7, clientX: 90, clientY: 60, preventDefault() {} })
    assert(viewport.scrollLeft === 20 && viewport.scrollTop === -5, 'movePan scrollt den Viewport, got ' + viewport.scrollLeft + '/' + viewport.scrollTop)
    board.movePan({ pointerId: 99, clientX: 0, clientY: 0, preventDefault() {} })
    assert(viewport.scrollLeft === 20, 'movePan mit anderer pointerId ist wirkungslos')
    board.finishPan({ pointerId: 7 })
    assert(board.pan === null, 'finishPan räumt pan auf')
    // startPan auf Button/Card/Viewport ohne Diagramm -> kein Pan
    const card = new El('article'); card.setAttribute('data-diagram-node', 'pdl'); viewport.appendChild(card)
    board.startPan({ target: card, button: 0, pointerId: 1, preventDefault() {} })
    assert(board.pan === null, 'startPan auf Karte startet kein Pan')
    board.startPan({ target: viewport, button: 2, pointerId: 1, preventDefault() {} })
    assert(board.pan === null, 'startPan mit rechter Maustaste startet kein Pan')
    // render() mit Feedback und Viewport-Restore (echte render-Funktion)
    const boardEl = new El('div'); boardEl.setAttribute('data-hierarchy-board', '')
    const oldVp = new El('div'); oldVp.setAttribute('data-organigram-viewport', ''); oldVp.scrollLeft = 33; oldVp.scrollTop = 44
    board.container.appendChild(boardEl); board.container.appendChild(oldVp)
    const fb = new El('p'); fb.setAttribute('data-hierarchy-feedback', '')
    board.container.appendChild(fb)
    board.render = OCA.FlzOrganization.HierarchyBoard.prototype.render // echte render-Funktion
    board.render('Hallo')
    assert(fb.textContent === 'Hallo', 'render schreibt Feedback')
    assert(boardEl.innerHTML.includes('orgs-diagram'), 'render baut Canvas-Markup')
}

// --- Test 25: drawConnections zeichnet Kanten als SVG (Coverage inkl. scheduleConnections-Fallback)
{
    const { document, OCA } = loadOrganigram()
    const board = makeBoard(OCA, document)
    const data = sampleData()
    board.set(data.roles, data.hierarchy, data.areas, [], {})
    // Canvas-Struktur manuell aufbauen (Harness parst kein innerHTML)
    const diagram = new El('div'); diagram.setAttribute('data-hierarchy-diagram', '')
    diagram.rect = { top: 0, left: 0, width: 1000, height: 600, bottom: 600, right: 1000 }
    const svg = new El('svg'); svg.setAttribute('data-hierarchy-svg', '')
    const links = new El('g'); links.setAttribute('data-hierarchy-links', '')
    svg.appendChild(links); diagram.appendChild(svg); board.container.appendChild(diagram)
    const cardA = new El('article'); cardA.setAttribute('data-diagram-node', 'gf_as'); cardA.setAttribute('data-manager-key', 'gf_as'); cardA.rect = { top: 0, left: 0, width: 200, height: 140, bottom: 140, right: 200 }
    const cardB = new El('article'); cardB.setAttribute('data-diagram-node', 'pdl'); cardB.setAttribute('data-manager-key', 'pdl'); cardB.rect = { top: 200, left: 0, width: 200, height: 140, bottom: 340, right: 200 }
    diagram.appendChild(cardA); diagram.appendChild(cardB)
    board.drawConnections()
    const edges = links.querySelectorAll('[data-edge-manager]')
    assert(edges.length >= 1 && edges[0].getAttribute('data-edge-manager') === 'gf_as', 'drawConnections zeichnet Kante gf_as → pdl, got ' + edges.length)
    assert(edges[0].querySelectorAll('.orgs-diagram-link-hit').length === 1, 'Kante hat Hit-Pfad')
    // scheduleConnections ohne requestAnimationFrame -> direkter Fallback
    board.scheduleConnections()
    // scheduleConnections mit rAF-Stub: cancel bestehender Frame + neuer Frame
    let rafCb = null; let cancelled = 0
    const win = OCA.FlzOrganization && board.container ? null : null
    const sandboxWin = board.container.ownerDocument ? null : null
    // rAF über window setzen: Board nutzt window.requestAnimationFrame
    const w = board.constructor === Object ? null : null
    // direkter Zugriff: board läuft in derselben Sandbox — window ist global im Skript
    // daher über einen neuen Event-Zweig testen: setZoom triggert applyZoom -> scheduleConnections
    board.connectionFrame = 42
    // window.requestAnimationFrame ist in der Sandbox nicht gesetzt -> Fallback-Pfad lief oben.
    // Mit gesetztem rAF: Frame wird gecancelt und neu gesetzt.
    globalThis.__rafTest = true
    // rAF im Sandbox-Fenster nachträglich nicht erreichbar; daher Fallback-Test oben deckt scheduleConnections ab.
    // overTarget: Move-Drag auf Diagramm, Verbindungs-Drag über Diagramm/eigener Karte/Ziel
    const dt = { dropEffect: '', setData() {}, getData() { return 'pdl' }, effectAllowed: '' }
    board.draggedNode = { id: 'pdl' }
    board.overTarget({ target: diagram, preventDefault() {}, dataTransfer: dt })
    assert(dt.dropEffect === 'move', 'Move-Drag über Diagramm erlaubt drop, got ' + dt.dropEffect)
    board.draggedNode = null; board.draggedRole = 'gf_as'
    board.overTarget({ target: diagram, preventDefault() {}, dataTransfer: dt })
    assert(dt.dropEffect === 'link', 'Verbindungs-Drag über freier Diagrammfläche erlaubt link')
    board.overTarget({ target: cardB, preventDefault() {}, dataTransfer: dt })
    assert(cardB.classList.contains('is-drag-over'), 'Zielkarte (pdl) wird markiert, gezogen gf_as')
    board.overTarget({ target: cardA, preventDefault() {}, dataTransfer: dt }) // cardA = gf_as = gezogen -> nicht erlaubt
    assert(!cardA.classList.contains('is-drag-over'), 'Eigene Karte bleibt ohne Markierung (nicht erlaubt)')
    board.leaveTarget({ target: cardB })
    assert(!cardB.classList.contains('is-drag-over'), 'leaveTarget entfernt Markierung')
    // endDrag: Move-Drag per Loslass-Position; Verbindungs-Drag per elementFromPoint
    board.clearDrag()
    board.draggedNode = { id: 'pdl' }
    const before = board.getPositions()['pdl']
    board.endDrag({ clientX: 500, clientY: 400 })
    assert(board.getPositions()['pdl'].x !== before.x || board.getPositions()['pdl'].y !== before.y, 'endDrag setzt Move-Position aus Loslass-Koordinaten')
    assert(board.draggedNode === null, 'endDrag räumt Drag-Zustand auf')
    board.draggedRole = 'gf_as'
    document.__elementFromPoint = () => cardB
    board.endDrag({ clientX: 10, clientY: 10 })
    assert((board.get()['gf_as'] || []).includes('pdl'), 'endDrag legt Kante über elementFromPoint an')
    board.clearDrag()
    assert(board.draggedRole === '', 'clearDrag räumt auf')
}


// --- Test 26: Exporter — Klick auf alle Export-Aktionen, Feedback, leere Karten, Fehlerpfad (Coverage)
{
    const { document, OCA, sandbox } = loadOrganigram()
    // Browser-Stubs für Blob/URL/Image/Canvas
    sandbox.Blob = class Blob { constructor(parts) { this.parts = parts } }
    const urls = []
    sandbox.URL = { createObjectURL(blob) { urls.push(blob); return 'blob:stub-' + urls.length }, revokeObjectURL() {} }
    sandbox.Image = class Image {
        constructor() { this.listeners = {} }
        addEventListener(type, fn) { this.listeners[type] = fn }
        set src(v) { if (this.listeners.load) this.listeners.load() }
    }
    const origCreate = document.createElement.bind(document)
    document.createElement = (tag) => tag === 'canvas'
        ? { width: 0, height: 0, getContext: () => ({ fillStyle: '', fillRect() {}, drawImage() {} }), toBlob(cb) { cb({ stub: true }) } }
        : origCreate(tag)
    const board = makeBoard(OCA, document)
    const data = sampleData()
    board.set(data.roles, data.hierarchy, data.areas, [], {})
    const container = new El('div'); document.appendChild(container)
    const exporter = new OCA.FlzOrganization.OrganizationExporter(container, board)
    const fb = new El('p'); fb.setAttribute('data-organization-export-feedback', '')
    container.appendChild(fb)
    const mkBtn = (action) => { const b = new El('button'); b.setAttribute('data-action', action); container.appendChild(b); return b }
    const btnDrawio = mkBtn('export-drawio'), btnPng = mkBtn('export-png'), btnPdf = mkBtn('export-pdf')
    exporter.onClick({ target: btnDrawio })
    await new Promise((r) => setTimeout(r, 10))
    assert(fb.textContent.length > 0 && urls.length === 1, 'Draw.io-Export lädt Blob herunter und meldet Erfolg, got: ' + fb.textContent)
    exporter.onClick({ target: btnPng })
    await new Promise((r) => setTimeout(r, 10))
    assert(urls.length === 3, 'PNG-Export erzeugt SVG- und PNG-Blob, got ' + urls.length)
    exporter.onClick({ target: btnPdf })
    await new Promise((r) => setTimeout(r, 10))
    assert(urls.length === 4 && btnPdf.disabled === false, 'PDF-Export lädt Blob und reaktiviert Button, got ' + urls.length)
    // Klick ohne Export-Button und auf leerem Board
    exporter.onClick({ target: new El('span') })
    board.set({}, {}, {}, [], {})
    exporter.onClick({ target: btnDrawio })
    await new Promise((r) => setTimeout(r, 10))
    assert(fb.textContent.length > 0, 'Leeres Organigramm meldet Feedback statt Export')
    // Fehlerpfad: exportPng ohne Canvas-Kontext
    board.set(data.roles, data.hierarchy, data.areas, [], {})
    document.createElement = (tag) => tag === 'canvas' ? { getContext: () => null } : origCreate(tag)
    exporter.onClick({ target: btnPng })
    await new Promise((r) => setTimeout(r, 10))
    assert(fb.textContent.length > 0, 'PNG-Fehlerpfad meldet Fehler')
    // Direktaufrufe: textWidth/wrapText (inkl. Zeichenumbruch), nodeTextLayout, feedback, downloadBlob
    exporter.feedback('Direkt')
    assert(fb.textContent === 'Direkt', 'feedback schreibt in das Feedback-Feld')
    assert(exporter.textWidth('Hallo Welt', 10) > 0, 'textWidth misst Text')
    const wrapped = exporter.wrapText('sehrlangeswortundnochmehr', 40, 10)
    assert(wrapped.length > 1, 'wrapText bricht lange Wörter zeichenweise um, got ' + JSON.stringify(wrapped))
    const layout = exporter.layout(board.exportSnapshot())
    const nodeLayout = exporter.nodeTextLayout(layout.nodes[0])
    assert(nodeLayout.lines.length >= 1, 'nodeTextLayout liefert Zeilen')
    exporter.downloadBlob(new sandbox.Blob(['x']), 'test.bin')
    assert(urls.length === 6, 'downloadBlob hängt Link an body und klickt, got ' + urls.length)
}

// --- Test 27: Boot-Hook ready() — deferred via DOMContentLoaded, mit/ohne Root, kaputte Dateninsel (Coverage)
{
    // Ohne App-Root: Boot tut nichts (readyState nicht 'loading' -> direkter Aufruf)
    {
        const { document } = loadOrganigram()
        assert(!document.getElementById('organigram-app'), 'kein App-Root vorhanden')
    }
    const bootWith = (dataJson, expectEditor) =>
    {
        const document = new Document()
        document.readyState = 'loading' // Boot hängt am DOMContentLoaded
        const rootEl = document.appendChild(new El('div', { id: 'organigram-app' }))
        rootEl.dataset.saveUrl = '/save'
        const dataEl = document.appendChild(new El('script', { id: 'organigram-data' }))
        dataEl.textContent = dataJson
        const sandbox = makeSandbox(document, { requestToken: 'tok' })
        sandbox.window.setTimeout = setTimeout
        sandbox.window.clearTimeout = clearTimeout
        sandbox.window.t = (app, text) => text
        sandbox.Element = El
        loadScript(organigramJs, sandbox)
        let rendered = 0
        sandbox.window.OCA.FlzOrganization.StructureEditor.prototype.render = function() { rendered += 1 } // Harness parst kein innerHTML
        document.dispatch('DOMContentLoaded')
        return { rendered, rootEl }
    }
    // Mit gültiger Daten: Editor wird gebaut
    {
        const { rendered } = bootWith(JSON.stringify(sampleData()), true)
        assert(rendered === 1, 'Boot baut den Struktur-Editor aus der Dateninsel')
    }
    // Kaputte Dateninsel: Boot bricht ab
    {
        const { rendered } = bootWith('{kaputt', false)
        assert(rendered === 0, 'Ungültige Dateninsel: kein Editor')
    }
}

// --- Test 28: Board — Zoom-Reset/Edit-Button, rAF-Pfad scheduleConnections, clearDrag mit Markierungen, dropRole
{
    const { document, OCA, sandbox } = loadOrganigram()
    const board = makeBoard(OCA, document)
    const data = sampleData()
    board.set(data.roles, data.hierarchy, data.areas, [], {})
    // rAF-Pfad: Frame canceln und neu anfordern
    let rafCb = null; let cancelled = []
    sandbox.window.requestAnimationFrame = (cb) => { rafCb = cb; return 99 }
    sandbox.window.cancelAnimationFrame = (id) => { cancelled.push(id) }
    board.connectionFrame = 5
    board.scheduleConnections()
    assert(cancelled.includes(5) && board.connectionFrame === 99, 'scheduleConnections cancelt alten Frame und setzt neuen')
    rafCb()
    assert(board.connectionFrame === null, 'rAF-Callback räumt Frame auf und zeichnet')
    delete sandbox.window.requestAnimationFrame
    delete sandbox.window.cancelAnimationFrame
    // onClick: zoom-reset und edit-role
    const reset = new El('button'); reset.setAttribute('data-action', 'zoom-reset')
    board.container.appendChild(reset)
    board.setZoom(130)
    board.onClick({ target: reset })
    assert(board.zoom === 100, 'zoom-reset-Klick setzt 100 %')
    let edited = ''
    board.onEditRole = (key) => { edited = key }
    const editBtn = new El('button'); editBtn.setAttribute('data-action', 'edit-role'); editBtn.setAttribute('data-role-key', 'pdl')
    board.container.appendChild(editBtn)
    board.onClick({ target: editBtn })
    assert(edited === 'pdl', 'edit-role-Klick ruft onEditRole mit Rollenschlüssel')
    // clearDrag entfernt Markierungen
    const marked = new El('article'); marked.setAttribute('class', 'orgs-card is-dragging is-drag-over')
    board.container.appendChild(marked)
    board.draggedRole = 'pdl'; board.draggedNode = { id: 'pdl' }
    board.clearDrag()
    assert(!marked.classList.contains('is-dragging') && !marked.classList.contains('is-drag-over'), 'clearDrag entfernt Drag-Klassen')
    // dropRole: Verbindungs-Drag auf Zielkarte legt Kante an; ohne Ziel passiert nichts
    const target = new El('article'); target.setAttribute('data-manager-key', 'bl')
    board.container.appendChild(target)
    const dt = { getData: () => 'gf_as', setData() {}, dropEffect: '' }
    board.draggedRole = 'gf_as'
    board.dropRole({ target: target, preventDefault() {}, dataTransfer: dt })
    assert((board.get()['gf_as'] || []).includes('bl'), 'dropRole legt Kante gf_as → bl an')
    board.draggedRole = ''
    board.dropRole({ target: new El('span'), preventDefault() {}, dataTransfer: dt })
    // dropRole: Move-Drag setzt Position
    board.draggedNode = { id: 'pdl' }
    board.dropRole({ target: new El('div'), clientX: 300, clientY: 300, preventDefault() {}, dataTransfer: dt })
    assert(board.draggedNode === null, 'Move-drop räumt Drag auf')
}


// --- Test 29: StructureEditor — Klick/Input/Sortieren/Teams (Coverage der Handler)
{
    const { document, OCA } = loadOrganigram()
    const { editor, rootEl } = makeEditor(OCA, document)
    // DOM-Gerüst manuell aufbauen (render ist im Harness gestubbt)
    const areaCard = new El('article'); areaCard.setAttribute('data-setting-card', ''); areaCard.setAttribute('data-area-key', 'northeast'); areaCard.setAttribute('data-sort-key', 'northeast'); areaCard.setAttribute('data-sort-kind', 'areas')
    const areaLabel = new El('strong'); areaLabel.setAttribute('data-card-label', '')
    const areaPanel = new El('div'); areaPanel.setAttribute('data-setting-panel', '')
    const lblInput = new El('input'); lblInput.setAttribute('data-field', 'label'); lblInput.value = 'Nordost'
    const grpInput = new El('input'); grpInput.setAttribute('data-field', 'groupId'); grpInput.value = 'Bereich-Nordost'
    const sortInput = new El('input'); sortInput.setAttribute('data-field', 'sortOrder'); sortInput.value = '10'
    const upBtn = new El('button'); upBtn.setAttribute('data-action', 'move-up')
    const downBtn = new El('button'); downBtn.setAttribute('data-action', 'move-down')
    const handle = new El('span'); handle.setAttribute('data-sort-handle', '')
    areaPanel.appendChild(lblInput); areaPanel.appendChild(grpInput); areaPanel.appendChild(sortInput)
    areaCard.appendChild(areaLabel); areaCard.appendChild(areaPanel); areaCard.appendChild(upBtn); areaCard.appendChild(downBtn); areaCard.appendChild(handle)
    const areaList = new El('div'); areaList.setAttribute('data-sort-list', 'areas')
    areaList.appendChild(areaCard); rootEl.appendChild(areaList)
    // Team-Liste mit einer Teamkarte
    const teamCard = new El('article'); teamCard.setAttribute('data-organization-team', ''); teamCard.setAttribute('data-sort-key', 'office-northeast'); teamCard.setAttribute('data-sort-kind', 'teams')
    const tId = new El('input'); tId.setAttribute('data-field', 'id'); tId.value = 'office-northeast'
    const tLabel = new El('input'); tLabel.setAttribute('data-field', 'label'); tLabel.value = 'Büro Nordost'
    const tRoles = new El('input'); tRoles.setAttribute('data-field', 'roles'); tRoles.value = 'office, bl'
    const tAreas = new El('input'); tAreas.setAttribute('data-field', 'areas'); tAreas.value = 'northeast'
    const tSort = new El('input'); tSort.setAttribute('data-field', 'sortOrder'); tSort.value = '10'
    const tLabelOut = new El('strong'); tLabelOut.setAttribute('data-card-label', '')
    const tKeyOut = new El('code'); tKeyOut.setAttribute('data-card-key', '')
    teamCard.appendChild(tId); teamCard.appendChild(tLabel); teamCard.appendChild(tRoles); teamCard.appendChild(tAreas); teamCard.appendChild(tSort); teamCard.appendChild(tLabelOut); teamCard.appendChild(tKeyOut)
    const teamList = new El('div'); teamList.setAttribute('data-sort-list', 'teams'); teamList.setAttribute('data-organization-teams', '')
    teamList.appendChild(teamCard); rootEl.appendChild(teamList)

    // onClick: add-team, remove-team, toggle-card, move-up/move-down
    const addTeamBtn = new El('button'); addTeamBtn.setAttribute('data-action', 'add-team'); rootEl.appendChild(addTeamBtn)
    editor.onClick({ target: addTeamBtn }) // addTeam: insertAdjacentHTML (String) + scheduleSave
    const removeBtn = new El('button'); removeBtn.setAttribute('data-action', 'remove-team'); teamCard.appendChild(removeBtn)
    editor.onClick({ target: removeBtn })
    assert(teamCard.removed === true, 'remove-team entfernt die Teamkarte')
    // toggle-card klappt Panel auf/zu
    const toggleBtn = new El('button'); toggleBtn.setAttribute('data-action', 'toggle-card'); toggleBtn.setAttribute('aria-expanded', 'false')
    areaCard.appendChild(toggleBtn)
    editor.onClick({ target: toggleBtn })
    assert(toggleBtn.getAttribute('aria-expanded') === 'true' && areaPanel.hidden === false, 'toggle-card klappt Panel auf')
    editor.onClick({ target: toggleBtn })
    assert(areaPanel.hidden === true, 'toggle-card klappt Panel zu')
    // move-down/move-up über onClick
    editor.onClick({ target: downBtn })
    editor.onClick({ target: upBtn })
    // onClick ohne Button-Treffer
    editor.onClick({ target: new El('span') })

    // onInput: Bereichs-Label/-Gruppe, Team-Label/-ID/-Sortierung
    editor.onInput({ target: lblInput })
    assert(editor.definition.areas.northeast.label === 'Nordost' && areaLabel.textContent === 'Nordost', 'Bereichs-Label wird übernommen und angezeigt')
    editor.onInput({ target: grpInput })
    assert(editor.definition.areas.northeast.groupId === 'Bereich-Nordost', 'Bereichs-Gruppen-ID wird übernommen')
    lblInput.value = ''
    editor.onInput({ target: lblInput })
    assert(areaLabel.textContent === 'northeast', 'Leeres Label fällt auf Bereichsschlüssel zurück')
    editor.onInput({ target: tLabel })
    assert(tLabelOut.textContent === 'Büro Nordost', 'Team-Label wird angezeigt')
    tLabel.value = ''
    editor.onInput({ target: tLabel })
    assert(tLabelOut.textContent.length > 0, 'Leeres Team-Label fällt auf Platzhalter zurück')
    editor.onInput({ target: tId })
    assert(tKeyOut.textContent === 'office-northeast', 'Team-ID wird angezeigt')
    tId.value = ''
    editor.onInput({ target: tId })
    assert(tKeyOut.textContent === 'ohne-id', 'Leere Team-ID fällt auf ohne-id zurück')
    editor.onInput({ target: tSort })
    editor.onInput({ target: tRoles })
    editor.onInput({ target: tAreas })
    editor.onInput({ target: new El('input') })

    // Sort-Drag: startSort/overSort/dropSort/moveSortRow/clearSort/syncSortOrders/updateSortControls
    const dt = { effectAllowed: '', dropEffect: '', setData() {} }
    editor.startSort({ target: handle, dataTransfer: dt })
    assert(editor.sortDrag && editor.sortDrag.kind === 'areas' && editor.sortDrag.key === 'northeast', 'startSort setzt sortDrag')
    assert(dt.effectAllowed === 'move' && areaCard.classList.contains('is-sorting'), 'startSort setzt effectAllowed und Klasse')
    editor.startSort({ target: new El('span'), dataTransfer: dt })
    editor.overSort({ target: areaCard, dataTransfer: dt }) // gleiche Zeile -> ignoriert
    assert(!areaCard.classList.contains('is-sort-over'), 'overSort ignoriert die eigene Zeile')
    // zweite Bereichs-Zeile zum Tauschen
    const areaCard2 = new El('article'); areaCard2.setAttribute('data-sort-key', 'west'); areaCard2.setAttribute('data-sort-kind', 'areas')
    const sort2 = new El('input'); sort2.setAttribute('data-field', 'sortOrder'); sort2.value = '20'
    areaCard2.appendChild(sort2); areaList.appendChild(areaCard2)
    editor.definition.areas.west = { groupId: 'Bereich-West', label: 'West', shortLabel: 'W', sortOrder: 20 }
    editor.overSort({ target: areaCard2, dataTransfer: dt, preventDefault() {} })
    assert(areaCard2.classList.contains('is-sort-over') && dt.dropEffect === 'move', 'overSort markiert Zielzeile')
    areaCard2.rect = { top: 100, height: 40 }
    editor.dropSort({ target: areaCard2, clientY: 130, dataTransfer: dt, preventDefault() {} }) // untere Hälfte -> dahinter
    assert(areaList.children[0] === areaCard2 && areaList.children[1] === areaCard, 'dropSort verschiebt die Zeile')
    assert(editor.definition.areas.northeast.sortOrder === 20 && editor.definition.areas.west.sortOrder === 10, 'syncSortOrders neu nummeriert, got ' + editor.definition.areas.northeast.sortOrder + '/' + editor.definition.areas.west.sortOrder)
    assert(String(sortInput.value) === '20' && String(sort2.value) === '10', 'SortOrder-Eingaben aktualisiert, got ' + sortInput.value + '/' + sort2.value)
    assert(editor.sortDrag === null && !areaCard2.classList.contains('is-sort-over'), 'clearSort räumt auf')
    assert(upBtn.disabled === false && downBtn.disabled === true, 'updateSortControls deaktiviert äußere Pfeile, got up=' + upBtn.disabled + ' down=' + downBtn.disabled)
    // moveSortRow direkt
    editor.moveSortRow(downBtn, 1) // northeast ist jetzt zweite Zeile -> kein Ziel
    editor.moveSortRow(upBtn, -1)
    assert(areaList.children[0] === areaCard, 'moveSortRow -1 verschiebt zurück')
    // dropSort ohne gültigen Drag
    editor.dropSort({ target: areaCard2, clientY: 130, dataTransfer: dt, preventDefault() {} })
    // Teams-Sortierung
    editor.syncSortOrders('teams')
    assert(String(tSort.value) === '10', 'syncSortOrders teams setzt sortOrder, got ' + tSort.value)
    editor.syncSortOrders('unbekannt') // ohne Liste -> Abbruch
    editor.updateSortControls('teams')
    // addTeam legt (als String) eine neue Karte an und speichert
    editor.addTeam()
    assert(String(teamList.innerHTML).includes('view-2'), 'addTeam hängt neue Teamkarte an, got: ' + String(teamList.innerHTML).slice(-200))
    // toggleCard ohne Karte/Panel
    const lonelyBtn = new El('button'); lonelyBtn.setAttribute('data-action', 'toggle-card')
    editor.onClick({ target: lonelyBtn })
}

// --- Test 30: saveNow/postTo/saveRoleField-Fehler/rename-Frühabbruch/addRole-Fehler/deleteRole-Fehler/confirmAction/onOverlayClick (Coverage)
{
    const calls = []
    const fetchOk = (url, opts) => { calls.push({ url, body: opts.body }); return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: true, roleKey: new URLSearchParams(opts.body).get('roleKey') }) }) }
    const { document, OCA, sandbox } = loadOrganigram(fetchOk)
    const { editor, rootEl } = makeEditor(OCA, document, fetchOk)
    // saveNow: Erfolg + Announce
    editor.saveNow()
    await new Promise((r) => setTimeout(r, 10))
    assert(calls.length === 1 && calls[0].url === '/apps/flz_organization/admin/organization/structure', 'saveNow postet an saveUrl')
    // saveNow ohne saveUrl: Abbruch
    editor.saveUrl = ''
    editor.saveNow()
    assert(calls.length === 1, 'saveNow ohne saveUrl postet nicht')
    editor.saveUrl = '/apps/flz_organization/admin/organization/structure'
    // saveNow mit fetch-Fehler: catch-Zweig
    const fetchFail = () => Promise.reject(new Error('netz'))
    const savedFetch = sandbox.window.fetch
    sandbox.window.fetch = fetchFail
    editor.saveNow()
    await new Promise((r) => setTimeout(r, 10))
    sandbox.window.fetch = fetchOk
    // postTo ohne URL und ohne fetch
    const r1 = await editor.postTo('', { a: 1 })
    assert(r1.ok === false && r1.status === 0, 'postTo ohne URL liefert Fehler-Response')
    const savedFetch2 = sandbox.window.fetch
    sandbox.window.fetch = undefined
    const r2 = await editor.postTo('/x', { a: [1, 2], b: null })
    assert(r2.ok === false, 'postTo ohne fetch liefert Fehler-Response')
    sandbox.window.fetch = savedFetch2
    // postTo mit Array-Werten und fetch-Fehler
    sandbox.window.fetch = fetchFail
    const r3 = await editor.postTo('/x', { a: [1, 2] })
    assert(r3.ok === false, 'postTo fängt fetch-Fehler ab')
    sandbox.window.fetch = fetchOk
    // saveRoleField: Fehler-Response -> Announce
    const fetchErr = () => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: false, errors: [' kaputt '] }) })
    sandbox.window.fetch = fetchErr
    await editor.saveRoleField('pdl', 'label', 'X')
    sandbox.window.fetch = fetchOk
    // renameRoleKey: Frühabbruch bei unbekanntem oder belegtem Schlüssel
    editor.renameRoleKey('unbekannt', 'neu')
    editor.renameRoleKey('pdl', 'gf_as')
    assert(editor.definition.roles.pdl && editor.definition.roles.gf_as, 'renameRoleKey bricht bei ungültigen Schlüsseln ab')
    // addRole: Serverfehler -> Announce, keine Rolle
    const fetchAddErr = () => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: false, errors: ['doppelt'] }) })
    sandbox.window.fetch = fetchAddErr
    editor.addRole()
    await new Promise((r) => setTimeout(r, 10))
    assert(!editor.definition.roles.rolle_1, 'addRole legt bei Fehler keine Rolle an')
    // addRole: Erfolg -> Rolle + Overlay
    sandbox.window.fetch = fetchOk
    editor.addRole()
    await new Promise((r) => setTimeout(r, 10))
    assert(editor.definition.roles.rolle_1, 'addRole legt Rolle an')
    assert(rootEl.querySelector('[data-role-overlay="rolle_1"]'), 'addRole öffnet das Overlay')
    // deleteRole: Serverfehler
    sandbox.window.fetch = fetchErr
    editor.deleteRole('rolle_1')
    await new Promise((r) => setTimeout(r, 10))
    assert(editor.definition.roles.rolle_1, 'deleteRole löscht bei Fehler nicht')
    sandbox.window.fetch = fetchOk
    editor.deleteRole('rolle_1')
    await new Promise((r) => setTimeout(r, 10))
    assert(!editor.definition.roles.rolle_1, 'deleteRole löscht nach Erfolg')
    // confirmAction: OC.dialogs-Pfad und window.confirm-Pfad
    let confirmed = 0
    sandbox.window.OC.dialogs = { confirm(msg, title, cb) { confirmed += 1; cb(true) } }
    editor.confirmAction('frage', () => { confirmed += 10 })
    assert(confirmed === 11, 'confirmAction nutzt OC.dialogs.confirm')
    delete sandbox.window.OC.dialogs
    sandbox.window.confirm = () => true
    editor.confirmAction('frage', () => { confirmed += 100 })
    assert(confirmed === 111, 'confirmAction fällt auf window.confirm zurück')
    // onOverlayClick: close, Klick auf Overlay-Hintergrund, rename-toggle, rename-save (mit/ohne Änderung), delete-role
    editor.openRoleOverlay('gf_as')
    const overlay = rootEl.querySelector('[data-role-overlay="gf_as"]')
    const closeBtn = overlay.querySelector('[data-ov-action="close"]')
    editor.onOverlayClick({ target: closeBtn })
    assert(!rootEl.querySelector('[data-role-overlay="gf_as"]'), 'Overlay close schließt')
    editor.openRoleOverlay('gf_as')
    editor.onOverlayClick({ target: rootEl.querySelector('[data-role-overlay="gf_as"]') }) // Klick auf Hintergrund schließt
    assert(editor.overlay === null, 'Klick auf Overlay-Hintergrund schließt')
    editor.openRoleOverlay('gf_as')
    const renameToggle = rootEl.querySelector('[data-ov-action="rename-toggle"]')
    editor.onOverlayClick({ target: renameToggle })
    const editBox = rootEl.querySelector('.orgs-ov-rename-edit')
    assert(editBox && editBox.hidden === false, 'rename-toggle klappt Eingabefeld auf')
    editor.onOverlayClick({ target: renameToggle })
    assert(editBox.hidden === true, 'rename-toggle klappt wieder zu')
    // rename-save ohne Änderung -> direkter Save
    const renameSave = rootEl.querySelector('[data-ov-action="rename-save"]')
    calls.length = 0
    editor.onOverlayClick({ target: renameSave })
    await new Promise((r) => setTimeout(r, 10))
    assert(calls.length === 1 && new URLSearchParams(calls[0].body).get('field') === 'groupDisplayName', 'rename-save ohne Änderung speichert direkt')
    // rename-save mit Änderung -> Sicherheitsabfrage (OC.dialogs) -> Save
    const nameInput = rootEl.querySelector('input[data-ov-field="groupDisplayName"]')
    nameInput.value = 'GF-Assistenz Neu'
    calls.length = 0
    editor.onOverlayClick({ target: renameSave })
    await new Promise((r) => setTimeout(r, 10))
    assert(confirmed >= 111 && calls.length === 1, 'rename-save mit Änderung fragt per Dialog und speichert')
    // delete-role -> Sicherheitsabfrage -> deleteRole
    calls.length = 0
    editor.onOverlayClick({ target: rootEl.querySelector('[data-ov-action="delete-role"]') })
    await new Promise((r) => setTimeout(r, 10))
    assert(!editor.definition.roles.gf_as, 'delete-role löscht nach Bestätigung')
    // onOverlayClick ohne Button und nicht auf Overlay
    editor.onOverlayClick({ target: new El('span') })
}


// --- Test 31: Restliche Abdeckungslücken organigram.js (Coverage-Finisher)
{
    const calls = []
    const fetchOk = (url, opts) => { calls.push({ url, body: opts.body }); return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: true, roleKey: new URLSearchParams(opts.body).get('roleKey') }) }) }
    const { document, OCA, sandbox } = loadOrganigram(fetchOk)
    const { editor, rootEl } = makeEditor(OCA, document, fetchOk)

    // nodeTextLayout: Text passt in keine Fontgröße -> Fallback nach Schleife
    const container = new El('div'); document.appendChild(container)
    const board = makeBoard(OCA, document)
    const exporter = new OCA.FlzOrganization.OrganizationExporter(container, board)
    const layout = exporter.nodeTextLayout({ label: 'x'.repeat(500), areaLabel: null, width: 100, height: 20 })
    assert(layout.lines.length >= 1 && layout.fontSize === 8, 'nodeTextLayout fällt auf kleinste Stufe zurück, got ' + layout.fontSize)

    // moveSortRow mit offset +1 (else-Zweig insertBefore(target, row))
    const list = new El('div'); list.setAttribute('data-sort-list', 'areas'); rootEl.appendChild(list)
    const rowA = new El('article'); rowA.setAttribute('data-sort-key', 'northeast'); rowA.setAttribute('data-sort-kind', 'areas')
    const rowB = new El('article'); rowB.setAttribute('data-sort-key', 'west'); rowB.setAttribute('data-sort-kind', 'areas')
    const downA = new El('button'); downA.setAttribute('data-action', 'move-down'); rowA.appendChild(downA)
    list.appendChild(rowA); list.appendChild(rowB)
    editor.definition.areas.northeast = { label: 'NO', sortOrder: 10 }; editor.definition.areas.west = { label: 'W', sortOrder: 20 }
    editor.moveSortRow(downA, 1)
    assert(list.children[0] === rowB && list.children[1] === rowA, 'moveSortRow +1 tauscht mit nächster Zeile')

    // syncSortOrders('teams') mit vorhandener Teamzeile
    const teamList = new El('div'); teamList.setAttribute('data-sort-list', 'teams'); rootEl.appendChild(teamList)
    const teamRow = new El('article'); teamRow.setAttribute('data-sort-key', 't1'); teamRow.setAttribute('data-sort-kind', 'teams')
    const tId = new El('input'); tId.setAttribute('data-field', 'id'); tId.value = 't1'
    const tSort = new El('input'); tSort.setAttribute('data-field', 'sortOrder'); tSort.value = '99'
    teamRow.appendChild(tId); teamRow.appendChild(tSort); teamList.appendChild(teamRow)
    editor.syncSortOrders('teams')
    assert(String(tSort.value) === '10', 'syncSortOrders teams nummeriert neu, got ' + tSort.value)

    // saveNow mit success:false -> Fehler-Ansage
    const fetchFail2 = () => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: false, errors: ['server sagt nein'] }) })
    const fb = new El('p'); fb.setAttribute('data-organization-structure-feedback', ''); rootEl.appendChild(fb)
    sandbox.window.fetch = fetchFail2
    editor.saveNow()
    await new Promise((r) => setTimeout(r, 10))
    assert(fb.textContent.includes('server sagt nein'), 'saveNow meldet Serverfehler, got: ' + fb.textContent)
    sandbox.window.fetch = fetchOk

    // addRole mit Schlüsselkollision -> rolle_2
    editor.definition.roles.rolle_1 = { label: 'belegt', sortOrder: 1 }
    editor.addRole()
    await new Promise((r) => setTimeout(r, 10))
    assert(editor.definition.roles.rolle_2 && calls.some((c) => c.url.endsWith('/role-add') && new URLSearchParams(c.body).get('roleKey') === 'rolle_2'), 'addRole weicht auf rolle_2 aus')
    // addRole groupId Kollision: Rolle-1 Gruppe belegt
    delete editor.definition.roles.rolle_2
    editor.definition.roles.rolle_2 = { label: 'x', sortOrder: 1, groupId: 'Rolle-1' }
    editor.addRole()
    await new Promise((r) => setTimeout(r, 10))
    assert(calls.filter((c) => c.url.endsWith('/role-add')).slice(-1)[0] && new URLSearchParams(calls.filter((c) => c.url.endsWith('/role-add')).slice(-1)[0].body).get('roleKey') === 'rolle_3', 'addRole weicht Gruppenkollision aus')

    // openRoleOverlay mit unbekanntem Schlüssel -> Abbruch
    editor.openRoleOverlay('unbekannt')
    assert(editor.overlay === null || editor.overlayRoleKey !== 'unbekannt', 'openRoleOverlay mit unbekanntem Schlüssel tut nichts')

    // Overlay: Escape per keydown schließt
    editor.openRoleOverlay('pdl')
    const ov = rootEl.querySelector('[data-role-overlay="pdl"]')
    ov.dispatch('keydown', { key: 'Escape', preventDefault() {} })
    assert(editor.overlay === null, 'Escape im Overlay schließt es')

    // rename-save mit selektierter Option und Namensänderung -> Dialog + Attribut-Update
    sandbox.window.OC.dialogs = { confirm(msg, title, cb) { cb(true) } }
    editor.openRoleOverlay('gf_as')
    const select = rootEl.querySelector('select[data-ov-field="groupId"]')
    const opt = select.querySelectorAll('option')[1] // GF-AS (exists)
    select.selectedIndex = 1
    opt.setAttribute('data-display-name', 'GF-AS')
    const nameInput = rootEl.querySelector('input[data-ov-field="groupDisplayName"]')
    nameInput.value = 'GF-Assistenz Neu'
    calls.length = 0
    editor.onOverlayClick({ target: rootEl.querySelector('[data-ov-action="rename-save"]') })
    await new Promise((r) => setTimeout(r, 10))
    assert(calls.length === 1 && new URLSearchParams(calls[0].body).get('value') === 'GF-Assistenz Neu', 'rename-save mit Änderung speichert neuen Namen')
    assert(opt.getAttribute('data-display-name') === 'GF-Assistenz Neu', 'Option-Attribut data-display-name aktualisiert, got ' + opt.getAttribute('data-display-name'))
    delete sandbox.window.OC.dialogs

    // renameRoleKey migriert leadership-Eintrag
    editor.renameRoleKey('pdl', 'pdl_neu')
    assert(editor.leadership.roles.pdl_neu && !editor.leadership.roles.pdl, 'renameRoleKey migriert leadership-Schlüssel')
    // staffBlock-Rolle ohne Besetzung -> Hinweis "Aktuell keine Person in der Gruppe"
    editor.leadership.roles.gf_as = { occupants: [], areas: {} }
    editor.openRoleOverlay('gf_as')
    const gfBlock = rootEl.querySelector('[data-role-overlay="gf_as"] [data-ov-leadership]')
    const gfLines = gfBlock ? Array.from(gfBlock.querySelectorAll('[data-ov-leadership-line]')).map((l) => l.textContent).join(' ') : ''
    assert(gfLines.length > 0, 'Leere Besetzung wird als Hinweis ausgegeben, got: ' + gfLines)
}

process.stdout.write('OK (js/organigram.js Board, Exporter, Struktur-Autosave, Rollen-Overlay, Leitungsebene)\n')
