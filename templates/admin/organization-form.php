<?php
/** @var array $_ */
/** @var OCP\IL10N $l */

$_['jsFiles'] = ['admin', 'organigram'];
$_['cssFiles'] = ['admin'];
require __DIR__ . '/../partials/assets.php';
?>

<div class="app-flz_organization admin-settings">
    <h2><?php p($l->t('Organisationsdefinition')); ?></h2>
    
    <?php if (!empty($_['errors'])): ?>
        <div class="error-box">
            <h3><?php p($l->t('Validierungsfehler')); ?></h3>
            <ul>
                <?php foreach ($_['errors'] as $error): ?>
                    <li><?php p($l->t($error)); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
    
    <?php if (!empty($_['saved'])): ?>
        <div class="success-box">
            <p><?php p($l->t('Organisationsdefinition wurde erfolgreich gespeichert.')); ?></p>
        </div>
    <?php endif; ?>
    
    <form method="post" action="<?php print_unescaped($_['urls']['saveOrganization']); ?>">
        <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>" />
        
        <div class="form-section">
            <h3><?php p($l->t('Grundeinstellungen')); ?></h3>
            
            <div class="settings-grid">
            <div class="form-group">
                <label for="staffBlockLabel"><?php p($l->t('Bezeichnung Leitungsblock')); ?></label>
                <input type="text" id="staffBlockLabel" name="data[staffBlockLabel]" 
                       value="<?php p($_['definition']['staffBlockLabel'] ?? ''); ?>" 
                       maxlength="120" required />
                <p class="hint"><?php p($l->t('Bezeichnung für den Leitungs- und Mitarbeiterblock')); ?></p>
            </div>
            
            <div class="form-group">
                <label for="teamGroupPrefix"><?php p($l->t('Teamgruppen-Präfix')); ?></label>
                <input type="text" id="teamGroupPrefix" name="data[teamGroupPrefix]" 
                       value="<?php p($_['definition']['teamGroupPrefix'] ?? ''); ?>" 
                       maxlength="64" required />
                <p class="hint"><?php p($l->t('Präfix für Teamgruppen')); ?></p>
            </div>
            
            <div class="form-group">
                <label for="teamLabelPrefix"><?php p($l->t('Teambezeichnungs-Präfix')); ?></label>
                <input type="text" id="teamLabelPrefix" name="data[teamLabelPrefix]" 
                       value="<?php p($_['definition']['teamLabelPrefix'] ?? ''); ?>" 
                       maxlength="64" required />
                <p class="hint"><?php p($l->t('Bezeichnungsschema für Teamgruppen')); ?></p>
            </div>
            
            <div class="form-group">
                <label for="teamCodeMaxLength"><?php p($l->t('Maximale Teamcode-Länge')); ?></label>
                <input type="number" id="teamCodeMaxLength" name="data[teamCodeMaxLength]" 
                       value="<?php p($_['definition']['teamCodeMaxLength'] ?? 16); ?>" 
                       min="1" max="64" required />
                <p class="hint"><?php p($l->t('Maximale Länge für Teamcodes')); ?></p>
            </div>
            </div>
        </div>
        
        
        <div class="form-section" id="organization-structure-section">
            <h3><?php p($l->t('Organigramm und Struktur')); ?></h3>
            <div id="organigram-app" data-save-url="<?php p($_['urls']['saveStructure']); ?>"></div>
            <script type="application/json" id="organigram-data"><?php print_unescaped(json_encode($_['organigram'] ?? null)); ?></script>
        </div>

        <div class="form-actions">
            <button type="submit" class="button button--primary">
                <?php p($l->t('Organisationsdefinition speichern')); ?>
            </button>
            <a href="<?php print_unescaped($_['urls']['index']); ?>" 
               class="button button--secondary">
                <?php p($l->t('Zurück zur Übersicht')); ?>
            </a>
        </div>
    </form>
</div>
