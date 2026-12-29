/**
 * Verhaltenstests für js/admin.js (vanilla, ohne jQuery — Nextcloud stellt
 * window.jQuery nicht mehr bereit).
 *
 * Diese Tests laden den unveränderten Produktivcode js/admin.js per node:vm
 * mit seinem echten Dateinamen und einer minimalen, aber echten DOM-Grenze
 * (tests/js/dom-harness.mjs). Registrierte Handler werden über tatsächlich
 * ausgelöste Events (submit, keydown) getriggert; behauptet werden beobachtbare
 * positive und negative Ergebnisse.
 */
import path from 'node:path'
import process from 'node:process'
import { Document, El, loadScript, makeSandbox } from './js/dom-harness.mjs'

const root = path.resolve(import.meta.dirname, '..')
const adminJs = path.join(root, 'js', 'admin.js')

function loadAdmin(buildDom, requestToken = 'tok-abc-123')
{
    const document = new Document()
    buildDom(document)
    const sandbox = makeSandbox(document, { requestToken })
    loadScript(adminJs, sandbox)
    return { window: sandbox.window, document }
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

// 1. CSRF-Token wird in ein Formular ohne requesttoken eingefügt (positiv).
{
    const { document } = loadAdmin((doc) =>
    {
        const form = doc.appendChild(new El('form'))
        form.appendChild(new El('div', { class: 'form-group' }))
            .appendChild(new El('input', { type: 'text', name: 'title' }))
    })
    const tokens = document.querySelectorAll('input[name="requesttoken"]')
    check('Formular ohne requesttoken erhält genau ein verstecktes Token-Feld', tokens.length === 1)
    check('Token-Feld trägt den Wert von OC.requestToken', tokens[0].value === 'tok-abc-123')
    check('Token-Feld ist hidden', tokens[0].type === 'hidden')
}

// 2. Vorhandenes requesttoken-Feld wird nicht dupliziert (negativ).
{
    const { document } = loadAdmin((doc) =>
    {
        const form = doc.appendChild(new El('form'))
        form.appendChild(new El('input', { type: 'hidden', name: 'requesttoken', value: 'existing' }))
    })
    const tokens = document.querySelectorAll('input[name="requesttoken"]')
    check('Formular mit vorhandenem requesttoken bleibt unverändert', tokens.length === 1 && tokens[0].value === 'existing')
}

// 3. Ohne OC.requestToken wird nichts eingefügt (negativ).
{
    const { document } = loadAdmin((doc) =>
    {
        doc.appendChild(new El('form')).appendChild(new El('input', { type: 'text', name: 'title' }))
    }, '')
    check('Leerer OC.requestToken fügt kein Token-Feld hinzu', document.querySelectorAll('input[name="requesttoken"]').length === 0)
}

// 4. Submit entfernt has-error und .error-message (positiv), unberührtes Formular bleibt heil (negativ).
{
    const { document } = loadAdmin((doc) =>
    {
        const form = doc.appendChild(new El('form'))
        form.appendChild(new El('div', { class: 'form-group has-error' }))
        form.appendChild(new El('span', { class: 'error-message' }))
        const clean = doc.appendChild(new El('form'))
        clean.appendChild(new El('div', { class: 'form-group' }))
    })
    const forms = document.querySelectorAll('form')
    forms[0].dispatch('submit')
    check('Submit entfernt has-error von .form-group', !document.querySelectorAll('.form-group')[0].classes.has('has-error'))
    check('Submit entfernt .error-message-Elemente', document.querySelectorAll('.error-message').length === 0)
    forms[1].dispatch('submit')
    check('Submit auf fehlerfreiem Formular ändert nichts', document.querySelectorAll('.form-group').length === 2
        && document.querySelectorAll('.form-group')[1].classes.size === 1)
}

// 5. Enter in einem Input fokussiert das nächste Eingabefeld (positiv).
{
    const { document } = loadAdmin((doc) =>
    {
        const form = doc.appendChild(new El('form'))
        form.appendChild(new El('input', { type: 'text', name: 'a' }))
        form.appendChild(new El('input', { type: 'text', name: 'b' }))
    })
    const inputs = document.querySelectorAll('input')
    inputs[0].dispatch('keydown', { key: 'Enter' })
    check('Enter fokussiert das nächste Eingabefeld', inputs[1].focusCount === 1 && inputs[0].focusCount === 0)
}

// 6. Enter vor einem Button fokussiert und klickt ihn (positiv).
{
    const { document } = loadAdmin((doc) =>
    {
        const form = doc.appendChild(new El('form'))
        form.appendChild(new El('input', { type: 'text', name: 'a' }))
        form.appendChild(new El('button', { type: 'submit' }))
    })
    const input = document.querySelectorAll('input')[0]
    const button = document.querySelectorAll('button')[0]
    input.dispatch('keydown', { key: 'Enter' })
    check('Enter vor Button klickt den Button', button.focusCount === 1 && button.clickCount === 1)
}

// 7. Enter bei Textarea und andere Tasten lösen keine Navigation aus (negativ).
{
    const { document } = loadAdmin((doc) =>
    {
        const form = doc.appendChild(new El('form'))
        form.appendChild(new El('textarea', { name: 'a' }))
        form.appendChild(new El('input', { type: 'text', name: 'b' }))
    })
    const fields = document.querySelectorAll('textarea, input')
    fields[0].dispatch('keydown', { key: 'Enter' })
    fields[0].dispatch('keydown', { key: 'Tab' })
    check('Enter in der Textarea und Nicht-Enter-Tasten fokussieren nichts', fields[1].focusCount === 0)
}

// 8. Enter ohne nachfolgendes Element bleibt ohne Wirkung und ohne Fehler (negativ).
{
    const { document } = loadAdmin((doc) =>
    {
        doc.appendChild(new El('form')).appendChild(new El('input', { type: 'text', name: 'a' }))
    })
    const input = document.querySelectorAll('input')[0]
    let threw = false
    try
    {
        input.dispatch('keydown', { key: 'Enter' })
    }
    catch
    {
        threw = true
    }
    check('Enter ohne Folgeelement wirft nicht und fokussiert nichts', !threw && input.focusCount === 0)
}

// 9. Öffentliche API ist exponiert und init ist idempotent (positiv + negativ).
{
    const { window, document } = loadAdmin((doc) =>
    {
        doc.appendChild(new El('form')).appendChild(new El('input', { type: 'text', name: 'title' }))
    }, 'tok-xyz')
    check('window.FlzOrganizationAdmin.init ist exponiert', typeof window.FlzOrganizationAdmin?.init === 'function')
    window.FlzOrganizationAdmin.init()
    check('Erneutes init dupliziert das Token-Feld nicht', document.querySelectorAll('input[name="requesttoken"]').length === 1)
}

if (failures > 0)
{
    throw new Error(`${failures} Verhaltenstest(s) für js/admin.js fehlgeschlagen`)
}
process.stdout.write('OK (js/admin.js Verhaltenstests)\n')
