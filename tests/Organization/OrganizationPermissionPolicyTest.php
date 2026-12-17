<?php

declare(strict_types=1);

use OCA\FlzOrganization\Organization\OrganizationDefinition;
use OCA\FlzOrganization\Organization\OrganizationHierarchy;
use OCA\FlzOrganization\Organization\OrganizationPermissionPolicy;

// Fachliche Invariante (Sicherheitsgrenze): canManage() erlaubt Admin/Self nur
// unter expliziten Bedingungen, begrenzt bereichsgebundene Leitungsrechte auf
// gemeinsame Bereiche, verweigert superioren Zielen und fremde Peer-Rechte ohne
// beidseitige Gruppenmitgliedschaft. Deny-Faelle duerfen nie true liefern.

$policy = new OrganizationPermissionPolicy(new OrganizationHierarchy(definition: OrganizationDefinition::defaults()));

// Allow: Admin und Self
assertTrue($policy->canManage('admin', true, [], 'andere', [], [], true), 'Admin darf alles.');
assertTrue($policy->canManage('u1', false, [], 'u1', [], [], true), 'Self erlaubt bei allowSelf=true.');

// Deny: Self bei allowSelf=false; Nicht-Admin ohne Beziehung
assertTrue(!$policy->canManage('u1', false, [], 'u1', [], [], false), 'Self verboten bei allowSelf=false.');
assertTrue(!$policy->canManage('u1', false, ['Buero'], 'u2', ['IT'], [], true), 'Fremde Rollen ohne Hierarchie/Peer -> Deny.');

// Allow: bereichsgebundene Leitung (BL) mit gemeinsamem Bereich (BL + Bereich-West -> Buero + Bereich-West)
assertTrue($policy->canManage('bl-user', false, ['BL', 'Bereich-West'], 'bo-user', ['Buero', 'Bereich-West'], [], true), 'BL darf Buero im selben Bereich fuehren.');

// Deny: gleiche Leitungsbeziehung, aber unterschiedlicher Bereich (managementAreaScoped)
assertTrue(!$policy->canManage('bl-user', false, ['BL', 'Bereich-West'], 'bo-user', ['Buero', 'Bereich-Sued'], [], true), 'BL darf Buero in anderem Bereich nicht fuehren.');

// Deny: superiores Ziel (Buero vs BL): Ziel wuerde Actor fuehren -> verweigert
assertTrue(!$policy->canManage('bo-user', false, ['Buero', 'Bereich-West'], 'bl-user', ['BL', 'Bereich-West'], [], true), 'Superiorem Ziel darf normaler Actor nicht fuehren.');

// Allow: Peer-Rolle (nicht bereichsgebunden) bei beidseitiger Mitgliedschaft
assertTrue($policy->canManage('hr1', false, ['Stab-HR'], 'hr2', ['Stab-HR'], ['Stab-HR'], true), 'Peer-Gruppe bei beidseitiger Mitgliedschaft erlaubt.');

// Deny: Peer-Gruppe nur beim Actor, nicht beim Ziel
assertTrue(!$policy->canManage('hr1', false, ['Stab-HR'], 'u9', ['Buero'], ['Stab-HR'], true), 'Peer-Gruppe ohne Zielmitgliedschaft -> Deny.');

// Deny: Peer-Gruppe, die keiner Rolle zugeordnet ist (Identity-Gruppe ohne roleKey)
assertTrue(!$policy->canManage('wc1', false, ['BR-Mitglieder'], 'wc2', ['BR-Mitglieder'], ['BR-Mitglieder'], true), 'Reine Identitaetsgruppe (BR-Mitglieder) ohne Rolle ist kein Peer-Recht.');

// Allow: bereichsgebundene Peer-Rolle (Buero, areaScoped) nur bei gemeinsamem Bereich
assertTrue($policy->canManage('bo1', false, ['Buero', 'Bereich-Nordost'], 'bo2', ['Buero', 'Bereich-Nordost'], ['Buero'], true), 'Area-scoped Peer bei gleichem Bereich erlaubt.');
assertTrue(!$policy->canManage('bo1', false, ['Buero', 'Bereich-Nordost'], 'bo2', ['Buero', 'Bereich-West'], ['Buero'], true), 'Area-scoped Peer ohne gemeinsamen Bereich -> Deny.');

fwrite(STDOUT, "OrganizationPermissionPolicyTest: OK\n");
