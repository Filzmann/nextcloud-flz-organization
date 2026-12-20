/**
 * Verhaltenstests für js/admin-demo.js (Demo-Content-Steuerung DC-01).
 *
 * Lädt den unveränderten Produktivcode per node:vm mit einem minimalen, aber echten
 * DOM-/fetch-Fenster; Handler werden über tatsächlich ausgelöste Events (change, click,
 * DOMContentLoaded) getriggert. Behauptet werden beobachtbare Ergebnisse: gesendete
 * POST-Payloads inkl. requesttoken-Header, aria-checked-/Status-Updates, Revert bei
 * Fehlern (403/500/Netzwerk) und die Bestätigungslogik der Demo-Pack-Buttons.
 */
import fs from 'node:fs'
import path from 'node:path'
import vm from 'node:vm'
import process from 'node:process'

const root = path.resolve(import.meta.dirname, '..')
// Absoluter Realpath als Dateiname, damit die V8-Coverage (c8) die Datei dem js/-Glob zuordnet.
const filename = fs.realpathSync(path.join(root, 'js', 'admin-demo.js'))
const code = fs.readFileSync(filename, 'utf8')

class FakeEl
{
    constructor(id, attrs = {})
    {
        this.id = id
        this.attributes = { ...attrs }
        this.listeners = new Map()
        this.checked = false
        this.disabled = false
        this.hidden = false
        this.textContent = ''
    }

    addEventListener(type, fn)
    {
        if (!this.listeners.has(type)) this.listeners.set(type, [])
        this.listeners.get(type).push(fn)
    }

    dispatch(type, event = {})
    {
        for (const fn of this.listeners.get(type) ?? []) fn.call(this, { type, ...event })
    }

    setAttribute(name, value) { this.attributes[name] = String(value) }
    getAttribute(name) { return this.attributes[name] ?? null }
}

function makeHarness(elements, fetchImpl)
{
    const documentListeners = new Map()
    const document = {
        getElementById: (id) => elements[id] ?? null,
        addEventListener: (type, fn) => {
            if (!documentListeners.has(type)) documentListeners.set(type, [])
            documentListeners.get(type).push(fn)
        },
    }
    const window = {
        t: (app, text) => text,
        OC: { requestToken: 'tok-123' },
        fetch: fetchImpl,
    }
    const sandbox = { window, document }
    vm.runInNewContext(code, sandbox, { filename })
    return {
        window,
        fireDomContentLoaded: () => { for (const fn of documentListeners.get('DOMContentLoaded') ?? []) fn({ type: 'DOMContentLoaded' }) },
    }
}

function jsonResponse(status, data, { badJson = false } = {})
{
    return Promise.resolve({
        status,
        ok: status >= 200 && status < 300,
        json: () => (badJson ? Promise.reject(new Error('bad json')) : Promise.resolve(data)),
    })
}

async function flush()
{
    for (let i = 0; i < 5; i++) await new Promise((resolve) => setImmediate(resolve))
}

function assert(condition, message)
{
    if (!condition) throw new Error('js-admin-demo-behavior.test.mjs: ' + message)
}

function assertSame(expected, actual, message)
{
    if (expected !== actual) {
        throw new Error(`js-admin-demo-behavior.test.mjs: ${message}\nExpected: ${JSON.stringify(expected)}\nActual: ${JSON.stringify(actual)}`)
    }
}

// --- 1. Positiv: DPO-Schalter wird umgelegt -> POST mit requesttoken, aria-checked/Status aktualisieren ---
{
    const calls = []
    const sw = new FakeEl('flz-org-demo-content-switch', { 'data-url': '/apps/flz_organization/admin/demo-content/state', 'aria-checked': 'false' })
    const status = new FakeEl('flz-org-demo-content-status')
    const notice = new FakeEl('flz-org-demo-content-notice')
    status.textContent = 'Demo-Content ist systemweit deaktiviert.'
    notice.hidden = true
    const harness = makeHarness(
        { 'flz-org-demo-content-switch': sw, 'flz-org-demo-content-status': status, 'flz-org-demo-content-notice': notice },
        (url, options) => { calls.push({ url, options }); return jsonResponse(200, { active: true }) },
    )
    harness.fireDomContentLoaded()
    sw.checked = true
    sw.dispatch('change')
    await flush()
    assertSame(1, calls.length, 'Genau ein POST darf abgesetzt werden.')
    assertSame('/apps/flz_organization/admin/demo-content/state', calls[0].url, 'POST geht an die data-url des Schalters.')
    assertSame('POST', calls[0].options.method, 'Methode muss POST sein (CSRF-relevant).')
    assertSame('tok-123', calls[0].options.headers.requesttoken, 'requesttoken-Header muss gesetzt sein (CSRF).')
    assertSame('{"active":true}', calls[0].options.body, 'Payload muss den Zielzustand als Boolean tragen.')
    assertSame('true', sw.getAttribute('aria-checked'), 'aria-checked muss nach Erfolg true sein.')
    assertSame(true, sw.checked, 'Schalter bleibt an.')
    assertSame('Demo-Content ist systemweit aktiv.', status.textContent, 'aria-live-Status muss aktualisiert werden.')
    assertSame(true, notice.hidden, 'Keine Fehlermeldung bei Erfolg.')
}

// --- 2. Negativ: 403 -> Schalter revertiert, Fehlermeldung im aria-live-Notice ---
{
    const calls = []
    const sw = new FakeEl('flz-org-demo-content-switch', { 'data-url': '/state', 'aria-checked': 'false' })
    const status = new FakeEl('flz-org-demo-content-status')
    const notice = new FakeEl('flz-org-demo-content-notice')
    status.textContent = 'Demo-Content ist systemweit deaktiviert.'
    notice.hidden = true
    const harness = makeHarness(
        { 'flz-org-demo-content-switch': sw, 'flz-org-demo-content-status': status, 'flz-org-demo-content-notice': notice },
        (url, options) => { calls.push({ url, options }); return jsonResponse(403, { error: 'Keine Berechtigung.' }) },
    )
    harness.fireDomContentLoaded()
    sw.checked = true
    sw.dispatch('change')
    await flush()
    assertSame(1, calls.length, 'POST wurde versucht.')
    assertSame('false', sw.getAttribute('aria-checked'), 'aria-checked muss nach 403 revertieren.')
    assertSame(false, sw.checked, 'Schalter muss nach 403 zurückgesetzt werden.')
    assertSame(false, notice.hidden, 'Fehlermeldung muss sichtbar sein.')
    assertSame('Keine Berechtigung.', notice.textContent, 'Server-Fehlermeldung muss angezeigt werden.')
    assertSame('Demo-Content ist systemweit deaktiviert.', status.textContent, 'Status darf sich bei 403 nicht ändern.')
}

// --- 3. Negativ: Netzwerkfehler -> Revert + generische Meldung ---
{
    const sw = new FakeEl('flz-org-demo-content-switch', { 'data-url': '/state', 'aria-checked': 'false' })
    const status = new FakeEl('flz-org-demo-content-status')
    const notice = new FakeEl('flz-org-demo-content-notice')
    notice.hidden = true
    const harness = makeHarness(
        { 'flz-org-demo-content-switch': sw, 'flz-org-demo-content-status': status, 'flz-org-demo-content-notice': notice },
        () => Promise.reject(new Error('network down')),
    )
    harness.fireDomContentLoaded()
    sw.checked = true
    sw.dispatch('change')
    await flush()
    assertSame(false, sw.checked, 'Schalter muss bei Netzwerkfehler revertieren.')
    assertSame('false', sw.getAttribute('aria-checked'), 'aria-checked muss revertieren.')
    assertSame('Der Demo-Content konnte nicht umgeschaltet werden.', notice.textContent, 'Generische Fehlermeldung bei Netzwerkfehler.')
}

// --- 4. Negativ: 500 mit ungültigem JSON-Body -> generische Meldung ---
{
    const sw = new FakeEl('flz-org-demo-content-switch', { 'data-url': '/state', 'aria-checked': 'true' })
    const status = new FakeEl('flz-org-demo-content-status')
    const notice = new FakeEl('flz-org-demo-content-notice')
    notice.hidden = true
    const harness = makeHarness(
        { 'flz-org-demo-content-switch': sw, 'flz-org-demo-content-status': status, 'flz-org-demo-content-notice': notice },
        () => jsonResponse(500, null, { badJson: true }),
    )
    harness.fireDomContentLoaded()
    sw.checked = false
    sw.dispatch('change')
    await flush()
    assertSame(true, sw.checked, 'Schalter muss bei 500 revertieren.')
    assertSame('Der Demo-Content konnte nicht umgeschaltet werden.', notice.textContent, 'Generische Meldung, wenn kein error-Feld vorliegt.')
}

// --- 5. Demo-Pack: Button erst nach Bestätigung aktiv; erfolgreicher Install-POST ---
{
    const calls = []
    const install = new FakeEl('flz-org-demo-install', { 'data-url': '/apps/flz_organization/admin/demo-pack/install' })
    const installConfirm = new FakeEl('flz-org-demo-install-confirm')
    const status = new FakeEl('flz-org-demo-pack-status')
    const notice = new FakeEl('flz-org-demo-pack-notice')
    install.disabled = true
    notice.hidden = true
    const harness = makeHarness(
        {
            'flz-org-demo-install': install,
            'flz-org-demo-install-confirm': installConfirm,
            'flz-org-demo-cleanup': new FakeEl('flz-org-demo-cleanup', { 'data-url': '/cleanup' }),
            'flz-org-demo-cleanup-confirm': new FakeEl('flz-org-demo-cleanup-confirm'),
            'flz-org-demo-pack-status': status,
            'flz-org-demo-pack-notice': notice,
        },
        (url, options) => { calls.push({ url, options }); return jsonResponse(200, { result: { accounts: { createdUsers: 5 } } }) },
    )
    harness.fireDomContentLoaded()
    assertSame(true, install.disabled, 'Install-Button startet deaktiviert.')
    install.dispatch('click')
    await flush()
    assertSame(0, calls.length, 'Klick ohne Bestätigung darf nichts senden.')
    installConfirm.checked = true
    installConfirm.dispatch('change')
    assertSame(false, install.disabled, 'Nach Bestätigung muss der Button aktiv sein.')
    install.dispatch('click')
    await flush()
    assertSame(1, calls.length, 'Bestätigter Klick sendet genau ein POST.')
    assertSame('{"confirmed":true}', calls[0].options.body, 'Payload muss confirmed === true tragen.')
    assertSame('tok-123', calls[0].options.headers.requesttoken, 'requesttoken-Header muss gesetzt sein.')
    assertSame('Demo-Pack ist aktiv.', status.textContent, 'Status muss nach Erfolg aktualisiert werden.')
    assertSame(false, installConfirm.checked, 'Bestätigung wird nach der Aktion zurückgesetzt.')
    assertSame(true, notice.hidden, 'Keine Fehlermeldung bei Erfolg.')
}

// --- 6. Demo-Pack: Fehlerantwort (400) -> Notice, Button wieder aktiv ---
{
    const install = new FakeEl('flz-org-demo-install', { 'data-url': '/install' })
    const installConfirm = new FakeEl('flz-org-demo-install-confirm')
    const status = new FakeEl('flz-org-demo-pack-status')
    const notice = new FakeEl('flz-org-demo-pack-notice')
    install.disabled = true
    notice.hidden = true
    const harness = makeHarness(
        {
            'flz-org-demo-install': install,
            'flz-org-demo-install-confirm': installConfirm,
            'flz-org-demo-cleanup': new FakeEl('flz-org-demo-cleanup', { 'data-url': '/cleanup' }),
            'flz-org-demo-cleanup-confirm': new FakeEl('flz-org-demo-cleanup-confirm'),
            'flz-org-demo-pack-status': status,
            'flz-org-demo-pack-notice': notice,
        },
        () => jsonResponse(400, { error: 'Die Installation muss ausdrücklich bestätigt werden.' }),
    )
    harness.fireDomContentLoaded()
    installConfirm.checked = true
    installConfirm.dispatch('change')
    install.dispatch('click')
    await flush()
    assertSame(false, notice.hidden, 'Fehlermeldung muss sichtbar sein.')
    assertSame('Die Installation muss ausdrücklich bestätigt werden.', notice.textContent, 'Server-Fehlermeldung muss angezeigt werden.')
    assertSame(false, install.disabled, 'Button muss nach Fehler wieder bedienbar sein.')
    assertSame(false, installConfirm.checked, 'Bestätigung muss zurückgesetzt werden.')
}

// --- 7. Demo-Pack: Netzwerkfehler beim Cleanup -> generische Meldung ---
{
    const cleanup = new FakeEl('flz-org-demo-cleanup', { 'data-url': '/cleanup' })
    const cleanupConfirm = new FakeEl('flz-org-demo-cleanup-confirm')
    const status = new FakeEl('flz-org-demo-pack-status')
    const notice = new FakeEl('flz-org-demo-pack-notice')
    cleanup.disabled = true
    notice.hidden = true
    const harness = makeHarness(
        {
            'flz-org-demo-install': new FakeEl('flz-org-demo-install', { 'data-url': '/install' }),
            'flz-org-demo-install-confirm': new FakeEl('flz-org-demo-install-confirm'),
            'flz-org-demo-cleanup': cleanup,
            'flz-org-demo-cleanup-confirm': cleanupConfirm,
            'flz-org-demo-pack-status': status,
            'flz-org-demo-pack-notice': notice,
        },
        () => Promise.reject(new Error('network down')),
    )
    harness.fireDomContentLoaded()
    cleanupConfirm.checked = true
    cleanupConfirm.dispatch('change')
    cleanup.dispatch('click')
    await flush()
    assertSame('Das Demo-Pack konnte nicht verarbeitet werden.', notice.textContent, 'Generische Meldung bei Netzwerkfehler.')
    assertSame(false, cleanup.disabled, 'Cleanup-Button muss nach Fehler wieder bedienbar sein.')
}

// --- 8. Erfolgreiches Cleanup aktualisiert den Status ---
{
    const cleanup = new FakeEl('flz-org-demo-cleanup', { 'data-url': '/cleanup' })
    const cleanupConfirm = new FakeEl('flz-org-demo-cleanup-confirm')
    const status = new FakeEl('flz-org-demo-pack-status')
    const notice = new FakeEl('flz-org-demo-pack-notice')
    cleanup.disabled = true
    notice.hidden = true
    status.textContent = 'Demo-Pack ist aktiv.'
    const harness = makeHarness(
        {
            'flz-org-demo-install': new FakeEl('flz-org-demo-install', { 'data-url': '/install' }),
            'flz-org-demo-install-confirm': new FakeEl('flz-org-demo-install-confirm'),
            'flz-org-demo-cleanup': cleanup,
            'flz-org-demo-cleanup-confirm': cleanupConfirm,
            'flz-org-demo-pack-status': status,
            'flz-org-demo-pack-notice': notice,
        },
        () => jsonResponse(200, { result: { deletedUsers: 5 } }),
    )
    harness.fireDomContentLoaded()
    cleanupConfirm.checked = true
    cleanupConfirm.dispatch('change')
    cleanup.dispatch('click')
    await flush()
    assertSame('Demo-Pack ist nicht aktiv.', status.textContent, 'Status muss nach Cleanup aktualisiert werden.')
}

// --- 9. Fehlende Elemente: init-Funktionen laufen leer durch (kein Fehler) ---
{
    const harness = makeHarness({}, () => Promise.reject(new Error('should not be called')))
    harness.fireDomContentLoaded()
    harness.window.FlzOrganizationDemoAdmin.initDemoContentSwitch()
    harness.window.FlzOrganizationDemoAdmin.initDemoPack()
}

process.stdout.write('js-admin-demo-behavior.test.mjs: OK\n')
