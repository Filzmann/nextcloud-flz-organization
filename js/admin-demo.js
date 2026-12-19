/**
 * Organization Services Admin JavaScript — Demo-Content (DC-01)
 *
 * Bedient den zentralen Demo-Content-Schalter (role="switch") und den eigenen
 * Demo-Pack im Adminbereich. Schreibzugriffe laufen ausschließlich als POST mit
 * requesttoken-Header (CSRF) an die serverseitig geprüften Routen; sichtbare Texte
 * über window.t('flz_organization', …).
 */

(function (window, document, undefined) {
    'use strict';

    function t(text) {
        return typeof window.t === 'function' ? window.t('flz_organization', text) : text;
    }

    function postJson(url, payload) {
        return window.fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'requesttoken': (window.OC && window.OC.requestToken) ? window.OC.requestToken : ''
            },
            body: JSON.stringify(payload)
        }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (data) {
                return { status: response.status, ok: response.ok, data: data };
            });
        });
    }

    function setSwitchState(sw, active) {
        sw.checked = active;
        sw.setAttribute('aria-checked', active ? 'true' : 'false');
    }

    function initDemoContentSwitch() {
        var sw = document.getElementById('flz-org-demo-content-switch');
        if (!sw) { return; }
        var status = document.getElementById('flz-org-demo-content-status');
        var notice = document.getElementById('flz-org-demo-content-notice');
        sw.addEventListener('change', function () {
            var requested = sw.checked;
            if (notice) { notice.hidden = true; notice.textContent = ''; }
            postJson(sw.getAttribute('data-url'), { active: requested }).then(function (result) {
                if (result.ok && result.data && typeof result.data.active === 'boolean') {
                    setSwitchState(sw, result.data.active);
                    if (status) {
                        status.textContent = result.data.active
                            ? t('Demo-Content ist systemweit aktiv.')
                            : t('Demo-Content ist systemweit deaktiviert.');
                    }
                    return;
                }
                setSwitchState(sw, !requested);
                if (notice) {
                    notice.hidden = false;
                    notice.textContent = (result.data && result.data.error)
                        ? result.data.error
                        : t('Der Demo-Content konnte nicht umgeschaltet werden.');
                }
            }).catch(function () {
                setSwitchState(sw, !requested);
                if (notice) {
                    notice.hidden = false;
                    notice.textContent = t('Der Demo-Content konnte nicht umgeschaltet werden.');
                }
            });
        });
    }

    function wirePackAction(buttonId, confirmId, successStatus) {
        var button = document.getElementById(buttonId);
        var confirm = document.getElementById(confirmId);
        if (!button || !confirm) { return; }
        var status = document.getElementById('flz-org-demo-pack-status');
        var notice = document.getElementById('flz-org-demo-pack-notice');
        confirm.addEventListener('change', function () {
            button.disabled = !confirm.checked;
        });
        button.addEventListener('click', function () {
            if (button.disabled || !confirm.checked) { return; }
            button.disabled = true;
            postJson(button.getAttribute('data-url'), { confirmed: true }).then(function (result) {
                confirm.checked = false;
                if (result.ok) {
                    if (status) { status.textContent = successStatus; }
                    if (notice) { notice.hidden = true; notice.textContent = ''; }
                } else {
                    if (notice) {
                        notice.hidden = false;
                        notice.textContent = (result.data && result.data.error)
                            ? result.data.error
                            : t('Das Demo-Pack konnte nicht verarbeitet werden.');
                    }
                    button.disabled = false;
                }
            }).catch(function () {
                confirm.checked = false;
                if (notice) {
                    notice.hidden = false;
                    notice.textContent = t('Das Demo-Pack konnte nicht verarbeitet werden.');
                }
                button.disabled = false;
            });
        });
    }

    function initDemoPack() {
        wirePackAction('flz-org-demo-install', 'flz-org-demo-install-confirm', t('Demo-Pack ist aktiv.'));
        wirePackAction('flz-org-demo-cleanup', 'flz-org-demo-cleanup-confirm', t('Demo-Pack ist nicht aktiv.'));
    }

    document.addEventListener('DOMContentLoaded', function () {
        initDemoContentSwitch();
        initDemoPack();
    });

    // Expose API for other scripts
    window.FlzOrganizationDemoAdmin = {
        initDemoContentSwitch: initDemoContentSwitch,
        initDemoPack: initDemoPack
    };

})(window, document);
