/**
 * Minimale echte DOM-Harness für die Verhaltenstests der js/-Dateien.
 * Kein jQuery — die Produktivdateien laufen in Nextcloud ohne window.jQuery.
 * El/Document bilden die tatsächlich genutzten DOM-APIs nach (querySelectorAll,
 * classList, dataset, addEventListener/dispatch mit target + preventDefault,
 * insertBefore, closest, ...), damit unveränderter Produktivcode per node:vm
 * mit seinem echten Dateinamen geladen und über reale Events getrieben wird.
 */
import fs from 'node:fs'
import vm from 'node:vm'

export class El
{
    constructor(tag, attrs = {})
    {
        this.tagName = tag.toUpperCase()
        this.attributes = { ...attrs }
        this.children = []
        this.parent = null
        this.listeners = new Map()
        this.classes = new Set(String(attrs.class ?? '').split(/\s+/).filter(Boolean))
        this.dataset = {}
        this.value = attrs.value ?? ''
        this.textContent = ''
        this.hidden = attrs.hidden !== undefined // Attribut-Präsenz wie im echten DOM
        this.selectedIndex = -1
        this.focusCount = 0
        this.clickCount = 0
        this.removed = false
        this.rect = { top: 0, height: 40 }
        this.style = {}
        // Wie im echten DOM reflektieren type/name-Properties auf die Attribute.
        Object.defineProperty(this, 'type', {
            get() { return this.attributes.type ?? '' },
            set(v) { this.attributes.type = String(v) },
        })
        Object.defineProperty(this, 'name', {
            get() { return this.attributes.name ?? '' },
            set(v) { this.attributes.name = String(v) },
        })
        if (attrs.type) this.attributes.type = attrs.type
        if (attrs.name) this.attributes.name = attrs.name
        for (const key of Object.keys(this.attributes))
        {
            this.syncDataset(key)
        }
    }

    // Wie im echten DOM reflektieren data-*-Attribute in das dataset (camelCase).
    syncDataset(name)
    {
        if (!name.startsWith('data-')) return
        const camel = name.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase())
        this.dataset[camel] = this.attributes[name]
    }

    get options()
    {
        return this.children.filter((c) => c.tagName === 'OPTION')
    }

    get classList()
    {
        const classes = this.classes
        return {
            add: (name) => classes.add(name),
            remove: (...names) => names.forEach((n) => classes.delete(n)),
            contains: (name) => classes.has(name),
        }
    }

    get lastChild()
    {
        return this.children.length ? this.children[this.children.length - 1] : null
    }

    get nextSibling()
    {
        if (!this.parent)
        {
            return null
        }
        const siblings = this.parent.children
        const idx = siblings.indexOf(this)
        return idx >= 0 && idx + 1 < siblings.length ? siblings[idx + 1] : null
    }

    appendChild(child)
    {
        child.parent = this
        this.children.push(child)
        return child
    }

    insertBefore(node, ref)
    {
        if (node.parent)
        {
            node.parent.children = node.parent.children.filter((c) => c !== node)
        }
        node.parent = this
        if (ref === null || ref === undefined)
        {
            this.children.push(node)
        }
        else
        {
            const idx = this.children.indexOf(ref)
            if (idx === -1)
            {
                this.children.push(node)
            }
            else
            {
                this.children.splice(idx, 0, node)
            }
        }
        return node
    }

    remove()
    {
        this.removed = true
        if (this.parent)
        {
            this.parent.children = this.parent.children.filter((c) => c !== this)
        }
    }

    append(...nodes)
    {
        nodes.forEach((n) => this.appendChild(n))
    }

    replaceChildren(...nodes)
    {
        this.children.forEach((c) => { c.parent = null })
        this.children = []
        nodes.forEach((n) => this.appendChild(n))
    }

    insertAdjacentHTML(position, html)
    {
        // Wie innerHTML: roher String, die Harness parst kein HTML.
        this.innerHTML = (this.innerHTML || '') + html
    }

    setAttribute(name, value)
    {
        this.attributes[name] = String(value)
        if (name === 'class')
        {
            this.classes = new Set(String(value).split(/\s+/).filter(Boolean))
        }
        if (name === 'hidden') this.hidden = true // Attribut-Präsenz wie im echten DOM
        this.syncDataset(name)
    }

    getAttribute(name)
    {
        return this.attributes[name] ?? null
    }

    removeAttribute(name)
    {
        delete this.attributes[name]
        if (name === 'hidden') this.hidden = false
    }

    addEventListener(type, fn)
    {
        if (!this.listeners.has(type))
        {
            this.listeners.set(type, [])
        }
        this.listeners.get(type).push(fn)
    }

    dispatch(type, event = {})
    {
        const full = { target: this, type, defaultPrevented: false, preventDefault() { this.defaultPrevented = true }, ...event }
        for (const fn of this.listeners.get(type) ?? [])
        {
            fn.call(this, full)
        }
        return full.defaultPrevented ? false : true
    }

    matchesSimple(simple)
    {
        simple = simple.trim()
        const attrPrefixMatch = simple.match(/^([a-zA-Z]*)\[([\w-]+)\^="([^"]*)"\]$/)
        if (attrPrefixMatch)
        {
            const [, tag, name, value] = attrPrefixMatch
            const attr = this.attributes[name]
            return (!tag || this.tagName === tag.toUpperCase()) && typeof attr === 'string' && attr.startsWith(value)
        }
        const attrSuffixMatch = simple.match(/^([a-zA-Z]*)\[([\w-]+)\$="([^"]*)"\]$/)
        if (attrSuffixMatch)
        {
            const [, tag, name, value] = attrSuffixMatch
            const attr = this.attributes[name]
            return (!tag || this.tagName === tag.toUpperCase()) && typeof attr === 'string' && attr.endsWith(value)
        }
        const attrMatch = simple.match(/^([a-zA-Z]*)\[([\w-]+)="([^"]*)"\]$/)
        if (attrMatch)
        {
            const [, tag, name, value] = attrMatch
            return (!tag || this.tagName === tag.toUpperCase()) && this.attributes[name] === value
        }
        const bareAttrMatch = simple.match(/^([a-zA-Z]*)\[([\w-]+)\]$/)
        if (bareAttrMatch)
        {
            const [, tag, name] = bareAttrMatch
            return (!tag || this.tagName === tag.toUpperCase()) && name in this.attributes
        }
        const idMatch = simple.match(/^([a-zA-Z]*)#([\w-]+)$/)
        if (idMatch)
        {
            const [, tag, id] = idMatch
            return (!tag || this.tagName === tag.toUpperCase()) && this.attributes.id === id
        }
        const tagClass = simple.match(/^([a-zA-Z]+)\.([\w-]+)$/)
        if (tagClass)
        {
            return this.tagName === tagClass[1].toUpperCase() && this.classes.has(tagClass[2])
        }
        if (simple.startsWith('.'))
        {
            return this.classes.has(simple.slice(1))
        }
        return this.tagName === simple.toUpperCase()
    }

    matches(selector)
    {
        return selector.split(',').some((part) => this.matchesSelectorChain(part.trim()))
    }

    // Unterstützt einfache Nachfahren-Selektoren ("a b c"): rechtester Teil matcht das Element selbst.
    matchesSelectorChain(chain)
    {
        const parts = chain.split(/\s+/).filter(Boolean)
        if (parts.length <= 1) return this.matchesSimple(chain)
        if (!this.matchesSimple(parts[parts.length - 1])) return false
        let ancestor = this.parent
        for (let i = parts.length - 2; i >= 0; i -= 1)
        {
            while (ancestor && !ancestor.matchesSimple(parts[i])) ancestor = ancestor.parent
            if (!ancestor) return false
            ancestor = ancestor.parent
        }
        return true
    }

    descendants()
    {
        const out = []
        const walk = (el) =>
        {
            for (const child of el.children)
            {
                out.push(child)
                walk(child)
            }
        }
        walk(this)
        return out
    }

    querySelectorAll(selector)
    {
        return this.descendants().filter((el) => el.matches(selector))
    }

    querySelector(selector)
    {
        return this.querySelectorAll(selector)[0] ?? null
    }

    closest(selector)
    {
        let el = this
        while (el)
        {
            if (el.matches && el.matches(selector))
            {
                return el
            }
            el = el.parent
        }
        return null
    }

    getBoundingClientRect()
    {
        return this.rect
    }

    focus()
    {
        this.focusCount += 1
    }

    click()
    {
        this.clickCount += 1
        this.dispatch('click')
    }
}

export class Document extends El
{
    constructor()
    {
        super('#document')
    }

    getElementById(id)
    {
        return this.descendants().find((el) => el.attributes.id === id) ?? null
    }

    createElement(tag)
    {
        return new El(tag)
    }

    createElementNS(ns, tag)
    {
        return new El(tag)
    }

    get body()
    {
        if (!this.__body) this.__body = this.appendChild(new El('body'))
        return this.__body
    }

    elementFromPoint(x, y)
    {
        return this.__elementFromPoint ? this.__elementFromPoint(x, y) : null
    }
}

/** Lädt eine Produktiv-JS-Datei unverändert per node:vm in die Sandbox. */
export function loadScript(filename, sandbox)
{
    const code = fs.readFileSync(filename, 'utf8')
    vm.runInNewContext(code, sandbox, { filename: fs.realpathSync(filename) })
    return sandbox
}

/** Standard-Sandbox mit window/document/OC wie in Nextcloud (ohne jQuery; window.OC === OC wie im Browser). */
export function makeSandbox(document, { requestToken = 'tok' } = {})
{
    const OC = { requestToken }
    // URLSearchParams/setTimeout sind keine JS-Intrinsics, im node:vm-Kontext des Produktivcodes aber nötig.
    return { window: { OC }, document, OC, URLSearchParams, setTimeout, clearTimeout }
}
