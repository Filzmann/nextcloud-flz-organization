<?php
/** @var array $_ */

use OCP\Util;

// NC 35 liefert App-Assets als blanke URL mit cache-control: max-age=15778463 (~6 Monate)
// und hängt kein ?v= an. Damit ein Versions-Bump den Browser-Cache zuverlässig bustet,
// hängt die App ihre Version aus info.xml (kanonisch über IAppManager, siehe AdminController)
// als ?v= an die Asset-URLs. Die Übersetzungen holt Util::addTranslations (sonst nur über
// den script()-Helper automatisch).
Util::addTranslations('flz_organization');
$assetUrl = $_['assetUrl'] ?? null;
if (!is_callable($assetUrl)) {
    $assetUrl = static function (string $file): string {
        return \OC::$server->get(\OCP\IURLGenerator::class)->linkTo('flz_organization', $file);
    };
}
// NC 35 nutzt CSP script-src-elem 'strict-dynamic' mit Nonce — ohne nonce-Attribut
// werden plain <script src> geblockt (gleiches Verfahren wie emit_script_tag() im Core).
$assetNonce = \OC::$server->get(\OC\Security\CSP\ContentSecurityPolicyNonceManager::class)->getNonce();
foreach (($_['jsFiles'] ?? []) as $jsFile) {
    ?><script nonce="<?php p($assetNonce); ?>" defer src="<?php p($assetUrl('js/' . $jsFile . '.js')); ?>"></script><?php
}
foreach (($_['cssFiles'] ?? []) as $cssFile) {
    ?><link rel="stylesheet" href="<?php p($assetUrl('css/' . $cssFile . '.css')); ?>"><?php
}
