<?php
/** @var array $_ */
/** @var OCP\IL10N $l */

// Panel des eigenen Demo-Packs von flz_organization (DC-01, Teil B): Installation und
// Aufräumen ausschließlich nach ausdrücklicher Bestätigung (confirmed === true serverseitig).
$demoPack = $_['demoPack'] ?? ['active' => false];
?>
<section class="flz-org-demo-pack flz-box" aria-labelledby="flz-org-demo-pack-heading">
    <h3 id="flz-org-demo-pack-heading"><?php p($l->t('Demo-Pack')); ?></h3>
    <p><?php p($l->t('Das Pack legt eine synthetische Demo-Organisation (Rollen, Bereiche, Identitätsgruppen und Teams) mit den Demokonten flz-demo-organization-* an. Es wird ausschließlich nach dieser Bestätigung installiert.')); ?></p>
    <p><?php p($l->t('Eine bereits gespeicherte Organisationsdefinition wird vor der Installation gesichert und beim Aufräumen wiederhergestellt. Fremde Konten und schreibgeschützte Gruppen werden vor der ersten Änderung abgewiesen.')); ?></p>
    <p id="flz-org-demo-pack-status" class="flz-org-demo-status" role="status" aria-live="polite"><?php p($demoPack['active'] ? $l->t('Demo-Pack ist aktiv.') : $l->t('Demo-Pack ist nicht aktiv.')); ?></p>
    <p id="flz-org-demo-pack-notice" class="flz-org-demo-notice" role="alert" aria-live="assertive" hidden></p>
    <p>
        <label class="flz-org-demo-confirm"><input id="flz-org-demo-install-confirm" type="checkbox"> <?php p($l->t('Ich bestätige die Installation synthetischer Demodaten.')); ?></label>
        <button id="flz-org-demo-install" type="button" class="primary" disabled data-url="<?php p(link_to('flz_organization', 'admin/demo-pack/install')); ?>"><?php p($l->t('Organisationsdemo installieren')); ?></button>
    </p>
    <p>
        <label class="flz-org-demo-confirm"><input id="flz-org-demo-cleanup-confirm" type="checkbox"> <?php p($l->t('Ich bestätige die Entfernung der synthetischen Demodaten.')); ?></label>
        <button id="flz-org-demo-cleanup" type="button" disabled data-url="<?php p(link_to('flz_organization', 'admin/demo-pack/cleanup')); ?>"><?php p($l->t('Organisationsdemo entfernen')); ?></button>
    </p>
</section>
