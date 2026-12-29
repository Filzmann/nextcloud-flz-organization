// Opt-in DDEV-Browser-Smoke-Flow: Verbindung (Pfeil) per Drag'n'Drop aus der
// Connect-Zone einer Organigramm-Karte erzeugen, persistieren, per Klick
// markieren und per Entf löschen — inkl. negativem Zyklus-Fall.
// Ausführung nur über scripts/browser-ddev-smoke.sh (Parent) mit
// FLZ_BROWSER_APP=flz_organization und FLZ_BROWSER_FLOW auf dieses Modul.
const baseUrl = (process.env.FLZ_BROWSER_BASE_URL || '').replace(/\/$/, '');

export async function run(api) {
    const go = async () => {
        await api.navigate(baseUrl + '/apps/flz_organization/admin/organization');
        await api.waitFor(`document.readyState === 'complete' && Boolean(document.querySelector('#organigram-app [data-diagram-node]'))`, 'Board geladen');
        await new Promise((r) => setTimeout(r, 700));
    };
    await go();

    // 0) Selbst aufräumen: ggf. aus früheren Läufen vorhandene Testkante entfernen
    await api.evaluate(`(() => {
        const g = document.querySelector('g[data-edge-manager="gf_as"][data-edge-target="pdl"]');
        if (g) g.querySelector('.orgs-diagram-link-hit').dispatchEvent(new KeyboardEvent('keydown', { bubbles: true, cancelable: true, key: 'Delete' }));
    })()`);
    await new Promise((r) => setTimeout(r, 1500));
    await go();

    // 1) Jede Karte trägt unten eine Connect-Zone als Drag-Quelle
    const zones = await api.evaluate(`document.querySelectorAll('#organigram-app [data-connect-role]').length`);
    const cards = await api.evaluate(`document.querySelectorAll('#organigram-app [data-diagram-node]').length`);
    console.log('ZONES ' + JSON.stringify({ zones, cards }));
    if (!zones || zones < cards) throw new Error('Nicht jede Karte hat eine Connect-Zone.');

    // 2) Verbindung gf_as -> pdl per Drag'n'Drop anlegen (Quelle leitet Ziel)
    const created = await api.evaluate(`(() => {
        const zone = document.querySelector('[data-connect-role="gf_as"]');
        const card = document.querySelector('[data-manager-key="pdl"]');
        const dt = new DataTransfer();
        zone.dispatchEvent(new DragEvent('dragstart', { bubbles: true, cancelable: true, dataTransfer: dt }));
        card.dispatchEvent(new DragEvent('dragover', { bubbles: true, cancelable: true, dataTransfer: dt }));
        card.dispatchEvent(new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer: dt }));
        zone.dispatchEvent(new DragEvent('dragend', { bubbles: true, dataTransfer: dt }));
        const feedback = (document.querySelector('[data-hierarchy-feedback]') || {}).textContent || '';
        return { feedback };
    })()`);
    console.log('CREATE-FEEDBACK ' + JSON.stringify(created));
    if (!/unterstellt/.test(created.feedback)) throw new Error('Kein Erfolgs-Feedback nach dem Drop: ' + created.feedback);
    await new Promise((r) => setTimeout(r, 500));
    const drawn = await api.evaluate(`Boolean(document.querySelector('g[data-edge-manager="gf_as"][data-edge-target="pdl"] .orgs-diagram-link-hit'))`);
    console.log('SVG-EDGE ' + JSON.stringify({ drawn }));
    if (!drawn) throw new Error('Kein Pfeil im SVG nach dem Drop.');

    // 3) Nach Reload persistiert
    await new Promise((r) => setTimeout(r, 1300));
    await go();
    const persisted = await api.evaluate(`(() => {
        const data = JSON.parse(document.querySelector('#organigram-data').textContent);
        return (data.hierarchy['gf_as'] || []).includes('pdl');
    })()`);
    console.log('PERSISTED ' + JSON.stringify({ persisted }));
    if (!persisted) throw new Error('Kante gf_as -> pdl wurde nicht persistiert.');

    // 4) Negativ: Zyklus wird abgelehnt (pdl -> gf_as wäre ein Kreis, da gf_as -> pdl existiert)
    const cycle = await api.evaluate(`(() => {
        const zone = document.querySelector('[data-connect-role="pdl"]');
        const card = document.querySelector('[data-manager-key="gf_as"]');
        const dt = new DataTransfer();
        zone.dispatchEvent(new DragEvent('dragstart', { bubbles: true, cancelable: true, dataTransfer: dt }));
        card.dispatchEvent(new DragEvent('dragover', { bubbles: true, cancelable: true, dataTransfer: dt }));
        card.dispatchEvent(new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer: dt }));
        zone.dispatchEvent(new DragEvent('dragend', { bubbles: true, dataTransfer: dt }));
        return {
            feedback: (document.querySelector('[data-hierarchy-feedback]') || {}).textContent || '',
            edge: Boolean(document.querySelector('g[data-edge-manager="pdl"][data-edge-target="gf_as"]')),
        };
    })()`);
    console.log('CYCLE ' + JSON.stringify(cycle));
    if (cycle.edge) throw new Error('Zyklus-Kante wurde fälschlich angelegt.');
    if (!/[Zz]yklus/.test(cycle.feedback)) throw new Error('Kein Zyklus-Feedback: ' + cycle.feedback);

    // 5) Pfeil per Klick markieren, per Entf löschen
    const sel = await api.evaluate(`(async () => {
        const hit = document.querySelector('g[data-edge-manager="gf_as"][data-edge-target="pdl"] .orgs-diagram-link-hit');
        hit.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        await new Promise((r) => setTimeout(r, 400));
        return Boolean(document.querySelector('g[data-edge-manager="gf_as"][data-edge-target="pdl"].is-selected'));
    })()`);
    console.log('SELECTED ' + JSON.stringify({ sel }));
    if (!sel) throw new Error('Klick auf den Pfeil markiert nicht.');
    const del = await api.evaluate(`(async () => {
        const g = document.querySelector('g[data-edge-manager="gf_as"][data-edge-target="pdl"]');
        g.querySelector('.orgs-diagram-link-hit').dispatchEvent(new KeyboardEvent('keydown', { bubbles: true, cancelable: true, key: 'Delete' }));
        await new Promise((r) => setTimeout(r, 400));
        return !document.querySelector('g[data-edge-manager="gf_as"][data-edge-target="pdl"]');
    })()`);
    console.log('DELETED ' + JSON.stringify({ del }));
    if (!del) throw new Error('Entf löscht den markierten Pfeil nicht.');

    // 6) Löschung persistiert (Test räumt sich selbst auf)
    await new Promise((r) => setTimeout(r, 1300));
    await go();
    const gone = await api.evaluate(`(() => {
        const data = JSON.parse(document.querySelector('#organigram-data').textContent);
        return !(data.hierarchy['gf_as'] || []).includes('pdl');
    })()`);
    console.log('GONE-PERSISTED ' + JSON.stringify({ gone }));
    if (!gone) throw new Error('Gelöschte Kante ist nach Reload wieder da.');

    console.log('SMOKE OK: Verbindung per Drag aus Connect-Zone anlegen + persistieren, Zyklus abgelehnt, Pfeil markieren + per Entf löschen.');
}
