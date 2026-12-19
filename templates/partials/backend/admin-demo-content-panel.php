<?php
/** @var array $_ */
/** @var OCP\IL10N $l */

// Zentrales Panel der kollektiven Demo-Content-Steuerung (DC-01): Schalter mit
// role="switch", Tastatur bedienbar (native Checkbox), sichtbarer Fokus (CSS),
// aria-live-Status. Daten kommen ausschließlich über Template-Variablen.
$demoContent = $_['demoContent'] ?? ['active' => false, 'canToggle' => false, 'group' => 'Datenschutzbeauftragte', 'dpoExists' => true];
?>
<section class="flz-org-demo-content flz-box" aria-labelledby="flz-org-demo-content-heading">
    <h3 id="flz-org-demo-content-heading"><?php p($l->t('Demo-Content')); ?></h3>
    <p><?php p($l->t('Schaltet den Demo-Content aller Filzmann-Apps gesammelt um. Die Umschaltung wird als gemeinsames Ereignis an alle Apps mit Demo-Content verteilt; jede App reagiert ausschließlich auf ihren eigenen Demo-Content.')); ?></p>
    <div class="flz-org-demo-switch-row">
        <input type="checkbox"
               id="flz-org-demo-content-switch"
               role="switch"
               aria-checked="<?php p($demoContent['active'] ? 'true' : 'false'); ?>"
               <?php if ($demoContent['active']) { echo 'checked'; } ?>
               <?php if (!$demoContent['canToggle']) { echo 'disabled'; } ?>
               data-url="<?php p(link_to('flz_organization', 'admin/demo-content/state')); ?>">
        <label for="flz-org-demo-content-switch"><?php p($l->t('Demo-Content systemweit aktivieren')); ?></label>
    </div>
    <p class="flz-org-demo-hint"><?php
        // Hinweis je nachdem, ob bereits ein DPO existiert (Autorisierung bleibt serverseitig):
        // mit DPO nur DPO; ohne DPO darf der Admin umschalten, solange kein DPO existiert.
        if ($demoContent['dpoExists']) {
            p($l->t('Nur Mitglieder der Gruppe „Datenschutzbeauftragte“ können den Demo-Content umschalten.'));
        } else {
            p($l->t('Solange die Gruppe „Datenschutzbeauftragte“ kein Mitglied hat, darf nur der Nextcloud-Admin den Demo-Content umschalten.'));
        }
    ?></p>
    <p id="flz-org-demo-content-status" class="flz-org-demo-status" role="status" aria-live="polite"><?php p($demoContent['active'] ? $l->t('Demo-Content ist systemweit aktiv.') : $l->t('Demo-Content ist systemweit deaktiviert.')); ?></p>
    <p id="flz-org-demo-content-notice" class="flz-org-demo-notice" role="alert" aria-live="assertive" hidden></p>
</section>
