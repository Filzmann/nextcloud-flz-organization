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
    return { window: sandbox.window, document, OCA: sandbox.window.OCA }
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

process.stdout.write('OK (js/organigram.js Board, Exporter, Struktur-Autosave, Rollen-Overlay, Leitungsebene)\n')
