<?php

/**
 * GLPI MCP (socle) — tests unitaires des fonctions pures (sans GLPI ni base de données).
 *
 *     php tests/unit/run.php
 *
 * Code de sortie : 0 si tout passe, 1 sinon.
 */

spl_autoload_register(function (string $class): void {
    $prefix = 'GlpiPlugin\\Glpimcp\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/../../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
// Traduction GLPI : texte source (anglais) renvoyé tel quel
if (!function_exists('__')) {
    function __(string $str, string $domain = 'glpi'): string
    {
        return $str;
    }
}
// Constantes GLPI utilisées par les classes testées
if (!class_exists('Rule')) {
    eval('class Rule { const PATTERN_IS = 0; const PATTERN_IS_NOT = 1; const PATTERN_CONTAIN = 2; const PATTERN_NOT_CONTAIN = 3; const PATTERN_BEGIN = 4; const PATTERN_END = 5; const REGEX_MATCH = 6; const AND_MATCHING = "AND"; const OR_MATCHING = "OR"; }');
}

use GlpiPlugin\Glpimcp\Mcp\Permissions;
use GlpiPlugin\Glpimcp\Tickets\LanguageCheck as TC;

$pass = 0;
$fail = 0;
function check(string $label, mixed $got, mixed $expected): void
{
    global $pass, $fail;
    if ($got === $expected) {
        $pass++;
        return;
    }
    $fail++;
    echo "  ÉCHEC $label\n    attendu : " . var_export($expected, true) . "\n    obtenu  : " . var_export($got, true) . "\n";
}

echo "Langue des textes\n";
if (function_exists('transliterator_transliterate')) {
    check('français', TC::guessLanguage("Bonjour, nous avons bien ajouté vos droits sur le dossier, merci de vérifier et de nous dire si tout est bon."), 'fr_FR');
    check('anglais', TC::guessLanguage("Hello, we have added your access to the folder, please check and let us know if it is working for you."), 'en_GB');
    check('italien', TC::guessLanguage("Buongiorno, abbiamo aggiunto il vostro accesso alla cartella, grazie per la pazienza e cordiali saluti."), 'it_IT');
    check('trop court', TC::guessLanguage('OK merci'), null);
} else {
    echo "  (extension intl absente : tests de langue ignorés)\n";
}

echo "Interrupteurs par type d'action\n";
check('création User', Permissions::categoriesOf(['op' => 'add', 'itemtype' => 'User']), ['users_groups']);
check('création Computer', Permissions::categoriesOf(['op' => 'add', 'itemtype' => 'Computer']), ['items']);
check('suivi', Permissions::categoriesOf(['op' => 'add', 'itemtype' => 'ITILFollowup']), ['tickets']);
check('purge', Permissions::categoriesOf(['op' => 'delete', 'itemtype' => 'Computer', 'purge' => true]), ['purge', 'items']);
check('corbeille groupe', Permissions::categoriesOf(['op' => 'delete', 'itemtype' => 'Group']), ['delete', 'users_groups']);
check('règle', Permissions::categoriesOf(['op' => 'add', 'itemtype' => 'RuleCriteria']), ['rules']);
check('formulaire', Permissions::categoriesOf(['op' => 'form_build']), ['forms_design']);
check('config', Permissions::categoriesOf(['op' => 'config']), ['config']);
check('fusion logiciels', Permissions::categoriesOf(['op' => 'software_merge']), ['software']);
check('défauts risqués désactivés', array_keys(array_filter(Permissions::defaults(), fn($v) => $v === 0)), ['perm_security', 'perm_vulnwatch_mappings', 'perm_purge', 'perm_users_groups', 'perm_rights', 'perm_config']);
check('avis VulnWatch', Permissions::categoriesOf(['op' => 'vulnwatch_mapping_opinion']), ['vulnwatch_mappings']);

echo "Approbation humaine (politique)\n";
use GlpiPlugin\Glpimcp\Mcp\Approval;
use GlpiPlugin\Glpimcp\Mcp\Operations;
check('création ordinaire', Approval::reasons([['op' => 'add', 'itemtype' => 'Computer']], [], false, 'critical'), []);
check('purge', count(Approval::reasons([['op' => 'delete', 'itemtype' => 'Computer', 'purge' => true]], [], true, 'critical')), 1);
check('droits de profil', Approval::reasons([['op' => 'profile_rights']], [], true, 'critical'), ['Profile rights']);
check('habilitation', count(Approval::reasons([['op' => 'add', 'itemtype' => 'Profile_User']], [], true, 'critical')), 1);
check('configuration', count(Approval::reasons([['op' => 'config']], [], true, 'critical')), 1);
check('annulation simple d\'une création', Approval::reasons([['op' => 'delete', 'itemtype' => 'Computer', 'purge' => true]], ['rollback_of' => 3], true, 'critical'), []);
check('annulation forcée', count(Approval::reasons([['op' => 'delete', 'itemtype' => 'Computer', 'purge' => true]], ['rollback_of' => 3, 'force' => true], true, 'critical')), 2);
check('corbeille : portée critique', Approval::reasons([['op' => 'delete', 'itemtype' => 'Computer']], [], true, 'critical'), []);
check('corbeille : portée sensible', count(Approval::reasons([['op' => 'delete', 'itemtype' => 'Computer']], [], true, 'sensitive')), 1);
$row = ['uuid' => 'conf_x', 'users_id' => 2, 'tokens_id' => 5, 'profiles_id' => 4, 'context_hash' => 'c', 'payload_hash' => 'p', 'preview_hash' => 'v'];
check('empreinte stable', Approval::hash($row), Approval::hash($row));
check('empreinte liée au contexte', Approval::hash($row) === Approval::hash(['context_hash' => 'autre'] + $row), false);
check('empreinte liée à l\'aperçu', Approval::hash($row) === Approval::hash(['preview_hash' => 'autre'] + $row), false);

echo "Annulabilité\n";
check('totale', Operations::undoability(['undo' => [['op' => 'delete']], 'irréversible' => []])['niveau'], 'totale');
check('partielle', Operations::undoability(['undo' => [['op' => 'delete']], 'irréversible' => ['Notifications e-mail éventuellement générées pour X']])['niveau'], 'partielle');
check('aucune', Operations::undoability(['undo' => [], 'irréversible' => ['Suppression définitive de X']])['niveau'], 'aucune');
check('effets externes', count(Operations::undoability(['undo' => [1], 'irréversible' => ['Notifications e-mail éventuellement générées pour X', 'Champ spécial']])['effets_externes']), 1);
check('purge annoncée irréversible', str_starts_with(Operations::undoabilityOf(['op' => 'delete', 'itemtype' => 'Computer', 'purge' => true]), 'NO'), true);

echo "Adresses IP des clients IA\n";
use GlpiPlugin\Glpimcp\OAuth\ClientPolicy as CP;
check('IPv4 dans le /24', CP::inCidr('203.0.113.42', '203.0.113.0/24'), true);
check('IPv4 hors du /24', CP::inCidr('203.0.114.1', '203.0.113.0/24'), false);
check('masque /20', CP::inCidr('10.0.15.255', '10.0.0.0/20') && !CP::inCidr('10.0.16.0', '10.0.0.0/20'), true);
check('IP seule', CP::inCidr('192.0.2.7', '192.0.2.7'), true);
check('IPv6', CP::inCidr('2001:db8::1', '2001:db8::/32'), true);
check('IPv4 contre IPv6', CP::inCidr('192.0.2.7', '2001:db8::/32'), false);
check('liste nettoyée', CP::cidrs("10.0.0.0/8, n'importe quoi; 192.0.2.1/33 ::1"), ['10.0.0.0/8', '::1']);
check('client sans liste : tout passe', CP::ipAllowed(['allowed_ips' => ''], '198.51.100.1'), true);
check('client avec liste : refus', CP::ipAllowed(['allowed_ips' => '203.0.113.0/24'], '198.51.100.1'), false);

echo "Comptage des tickets (quotas)\n";
use GlpiPlugin\Glpimcp\Mcp\RateLimiter;
check('ticket + suivi', RateLimiter::ticketsIn([['op' => 'add', 'itemtype' => 'Ticket'], ['op' => 'add', 'itemtype' => 'ITILFollowup']]), 1);
check('formulaire', RateLimiter::ticketsIn([['op' => 'form_submit']]), 1);
check('modification', RateLimiter::ticketsIn([['op' => 'update', 'itemtype' => 'Ticket']]), 0);

echo "Outils : interdits, par profil\n";
$on = fn($c) => true;
$no_tickets = fn($c) => $c !== 'tickets';
check('sans restriction', Permissions::decideTool('glpi_ticket_create', [], null, $on), true);
check('interdit partout', Permissions::decideTool('glpi_ticket_create', ['glpi_ticket_create'], null, $on), false);
check('toujours disponible malgré interdiction', Permissions::decideTool('glpi_whoami', ['glpi_whoami'], null, $on), true);
check('type d\'action retiré', Permissions::decideTool('glpi_ticket_create', [], null, $no_tickets), false);
$list = Permissions::normalizePolicy(['tools_mode' => 'list', 'tools' => '["glpi_search_items","glpi_ticket_create"]', 'denied_categories' => '["tickets","inconnu"]']);
check('politique nettoyée', $list['denied_categories'], ['tickets']);
check('liste : outil coché', Permissions::decideTool('glpi_search_items', [], $list, $on), true);
check('liste : outil non coché', Permissions::decideTool('glpi_get_item', [], $list, $on), false);
check('liste : toujours disponible', Permissions::decideTool('glpi_cancel_action', [], $list, $on), true);
check('liste n\'outrepasse pas l\'interdiction', Permissions::decideTool('glpi_search_items', ['glpi_search_items'], $list, $on), false);
check('noms d\'outils filtrés', Permissions::cleanTools(['glpi_ok', 'rm -rf', 3, 'glpi_ok']), ['glpi_ok']);

echo "Formulaire de politique de profil : états grisés conservés\n";
$all = ['glpi_whoami', 'glpi_search', 'glpi_get_item', 'glpi_ticket_create'];
$gl = fn($c) => $c !== 'purge';
// Outil retiré au profil puis interdit partout : réenregistrer ne doit pas le rendre au profil
$old = ['tools_mode' => 'list', 'tools' => ['glpi_search', 'glpi_ticket_create'], 'denied_categories' => []];
$new = Permissions::mergePolicy($old, ['glpi_search', 'glpi_ticket_create'], array_keys(Permissions::CATEGORIES), ['glpi_get_item'], $all, $gl);
check('outil interdit partout : exclusion du profil conservée', $new['tools_mode'] ?? 'all', 'list');
check('outil interdit partout : pas dans la liste', in_array('glpi_get_item', $new['tools'] ?? [], true), false);
// Outil autorisé au profil puis interdit partout : reste autorisé pour le profil (levée de l'interdiction = retour à l'état d'avant)
$new = Permissions::mergePolicy(null, ['glpi_search', 'glpi_ticket_create'], array_keys(Permissions::CATEGORIES), ['glpi_get_item'], $all, $gl);
check('aucune restriction propre conservée', $new, null);
// Type retiré au profil puis désactivé partout : retrait conservé
$old = ['tools_mode' => 'all', 'tools' => [], 'denied_categories' => ['purge', 'tickets']];
$kept = array_diff(array_keys(Permissions::CATEGORIES), ['tickets', 'purge']);
$new = Permissions::mergePolicy($old, $all, $kept, [], $all, $gl);
check('type désactivé partout : retrait du profil conservé', $new['denied_categories'] ?? [], ['tickets', 'purge']);
$new = Permissions::mergePolicy(['denied_categories' => []] + $old, $all, $kept, [], $all, $gl);
check('type désactivé partout : pas de retrait inventé', $new['denied_categories'] ?? [], ['tickets']);

// Outils non affichés (droits GLPI du profil insuffisants) : état conservé, et pas de restriction inventée
$new = Permissions::mergePolicy(null, ['glpi_search'], array_keys(Permissions::CATEGORIES), [], $all, $gl, ['glpi_whoami', 'glpi_search']);
check('outils masqués : aucune restriction inventée', $new, null);
$old = ['tools_mode' => 'list', 'tools' => ['glpi_search'], 'denied_categories' => []];
$new = Permissions::mergePolicy($old, ['glpi_search'], array_keys(Permissions::CATEGORIES), [], $all, $gl, ['glpi_whoami', 'glpi_search']);
check('outils masqués : exclusion conservée', $new['tools'] ?? null, ['glpi_search']);

echo "Accès à l'assistant IA\n";
use GlpiPlugin\Glpimcp\Mcp\Access;
$base = ['mode' => 'all', 'users' => [], 'groups' => [], 'profiles' => [], 'blocked' => []];
check('mode tous : permis', Access::decide($base, 7, [], []), null);
check('bloqué même en mode tous', Access::decide(['blocked' => [7]] + $base, 7, [], [4]) !== null, true);
$list = ['mode' => 'allowlist', 'users' => [9], 'groups' => [3], 'profiles' => [6]] + $base;
check('liste : compte nommé', Access::decide($list, 9, [], []), null);
check('liste : membre d\'un groupe autorisé', Access::decide($list, 7, [3], []), null);
check('liste : profil autorisé', Access::decide($list, 7, [], [6]), null);
check('liste : ni compte, ni groupe, ni profil', Access::decide($list, 7, [1], [4]) !== null, true);
check('liste : bloqué l\'emporte sur autorisé', Access::decide(['blocked' => [9]] + $list, 9, [], [6]) !== null, true);
check('identifiants nettoyés', Access::ids('["3","x",0,3,-1]'), [3]);

echo "VulnWatch\n";
check('campagne : veille + tickets', Permissions::categoriesOf(['op' => 'vulnwatch_campaign', 'items' => [1]]), ['vulnwatch', 'tickets']);
check('contexte d\'actif', Permissions::categoriesOf(['op' => 'vulnwatch_context']), ['vulnwatch']);
check('espace de noms VulnWatch, casse différente', \GlpiPlugin\Glpimcp\Integrations\VulnWatch::isVwType('glpiplugin\\vulnwatch\\Feed'), true);
check('espace de noms SecIncident, casse différente', \GlpiPlugin\Glpimcp\Integrations\SecIncident::isSecType('\\GLPIPLUGIN\\SECINCIDENT\\Incident'), true);
check('outil campagne rattaché à son type d\'action', Permissions::TOOL_CATEGORIES['glpi_vulnwatch_campaign'] ?? null, 'vulnwatch');

echo "Outils métier ↔ opérations des outils génériques\n";
check('création de ticket', Permissions::equivalentTools(['op' => 'add', 'itemtype' => 'Ticket']), ['glpi_ticket_create']);
check('suivi', Permissions::equivalentTools(['op' => 'add', 'itemtype' => 'ITILFollowup']), ['glpi_ticket_add_followup']);
check('modification de ticket : pas d\'outil dédié', Permissions::equivalentTools(['op' => 'update', 'itemtype' => 'Ticket']), []);
check('lieu : pas d\'outil dédié', Permissions::equivalentTools(['op' => 'add', 'itemtype' => 'Location']), []);
check('suppression', Permissions::equivalentTools(['op' => 'delete', 'itemtype' => 'Computer']), ['glpi_delete_items']);

echo "Accès OAuth et politique actuelle du client\n";
$managed = ['is_active' => 1, 'managed' => 1, 'skip_consent' => 1, 'forced_profiles_id' => 1, 'token_days' => 30];
$implicit = ['grant_mode' => 'implicit', 'profiles_id' => 1, 'date_creation' => date('Y-m-d H:i:s')];
check('accès implicite conforme', CP::grantViolation($managed, $implicit), null);
check('statut géré retiré', CP::grantViolation(['managed' => 0, 'skip_consent' => 0] + $managed, $implicit) !== null, true);
check('consentement implicite retiré', CP::grantViolation(['skip_consent' => 0] + $managed, $implicit) !== null, true);
check('accès consenti survit au retrait', CP::grantViolation(['managed' => 0, 'skip_consent' => 0] + $managed, ['grant_mode' => 'consent'] + $implicit), null);
check('profil imposé changé', CP::grantViolation(['forced_profiles_id' => 2] + $managed, $implicit) !== null, true);
check('durée raccourcie', CP::grantViolation(['token_days' => 7] + $managed, ['date_creation' => date('Y-m-d H:i:s', time() - 10 * 86400)] + $implicit) !== null, true);
check('client désactivé', CP::grantViolation(['is_active' => 0] + $managed, $implicit) !== null, true);

echo "Sauvegarde CSV des suppressions\n";
$csv = \GlpiPlugin\Glpimcp\Backup::csv([
    ['type' => 'Lieu', 'itemtype' => 'Location', 'id' => 7, 'nom' => 'Siège ; Lyon', 'action' => 'corbeille', 'champs' => ['id' => 7, 'comment' => '=SOMME(A1)', 'code' => '-5', 'note' => '@cmd']],
    ['type' => 'Lieu', 'itemtype' => 'Location', 'id' => 8, 'nom' => 'Atelier', 'action' => 'corbeille', 'champs' => ['id' => 8, 'building' => 'B']],
]);
$lines = explode("\n", trim(substr($csv, 3)));
check('BOM UTF-8', substr($csv, 0, 3), "\xEF\xBB\xBF");
check('en-tête : colonnes fixes puis union des champs, sans id', $lines[0], 'Type;Itemtype;ID;Nom;Action;comment;code;note;building');
check('formule neutralisée, nombre négatif gardé', str_contains($lines[1], "'=SOMME(A1)") && str_contains($lines[1], ';-5;') && str_contains($lines[1], "'@cmd"), true);
check('point-virgule entre guillemets', str_contains($lines[1], '"Siège ; Lyon"'), true);
check('champ absent : cellule vide', $lines[2], 'Lieu;Location;8;Atelier;corbeille;;;;B');
$fixed = explode("\n", trim(substr(\GlpiPlugin\Glpimcp\Backup::csv([['type' => 'Lieu', 'itemtype' => 'Location', 'id' => 9, 'nom' => '=1+1', 'action' => 'corbeille', 'champs' => ['id' => 9]]]), 3)));
check('colonnes fixes neutralisées aussi (nom)', $fixed[1], "Lieu;Location;9;'=1+1;corbeille");

echo "Gestion des commandes\n";
check('type du plugin reconnu, casse différente', \GlpiPlugin\Glpimcp\Integrations\OrderPlugin::isOrderType('pluginorderorder_item'), true);
check('type GLPI non concerné', \GlpiPlugin\Glpimcp\Integrations\OrderPlugin::isOrderType('Computer'), false);
check('valider une commande : approbation humaine', \GlpiPlugin\Glpimcp\Integrations\OrderPlugin::needsApproval(['op' => 'order', 'action' => 'transition', 'transition' => 'valider']), true);
check('demander la validation : pas d\'approbation', \GlpiPlugin\Glpimcp\Integrations\OrderPlugin::needsApproval(['op' => 'order', 'action' => 'transition', 'transition' => 'demander_validation']), false);
check('opération de commande rattachée à son type d\'action', Permissions::categoriesOf(['op' => 'order', 'action' => 'create']), ['orders']);
check('outils de commande rattachés', Permissions::TOOL_CATEGORIES['glpi_order_receive'] ?? null, 'orders');

echo "Types interdits : casse et « \\ » initial\n";
// Classes GLPI minimales : PHP retrouve une classe déjà chargée quelle que soit la casse demandée
if (!class_exists('CommonDBTM')) {
    class CommonDBTM {}
    class Config extends CommonDBTM {}
    class Computer extends CommonDBTM {}
}
class_exists(\GlpiPlugin\Glpimcp\Token::class); // chargée, comme pendant toute requête MCP
$resolve = function (string $type): string {
    try {
        return \GlpiPlugin\Glpimcp\Mcp\Items::resolveType($type);
    } catch (\GlpiPlugin\Glpimcp\Mcp\ToolException) {
        return 'REFUSÉ';
    }
};
check('alias', $resolve('ordinateur'), 'Computer');
check('casse ramenée au nom déclaré', $resolve('COMPUTER'), 'Computer');
check('Config interdit', $resolve('Config'), 'REFUSÉ');
check('config (minuscules) interdit', $resolve('config'), 'REFUSÉ');
check('\\Config interdit', $resolve('\\Config'), 'REFUSÉ');
check('jeton du plugin interdit', $resolve('GlpiPlugin\\Glpimcp\\Token'), 'REFUSÉ');
check('jeton du plugin en minuscules interdit', $resolve('glpiplugin\\glpimcp\\token'), 'REFUSÉ');
check('jeton : création générique refusée', \GlpiPlugin\Glpimcp\Token::canCreate(), false);
check('jeton : lecture générique refusée', \GlpiPlugin\Glpimcp\Token::canView(), false);
check('jeton : add() hors du plugin refusé', (new \GlpiPlugin\Glpimcp\Token())->prepareInputForAdd(['users_id' => 2]), false);
check('jeton : add() du plugin accepté', \GlpiPlugin\Glpimcp\Token::internal(fn() => (new \GlpiPlugin\Glpimcp\Token())->prepareInputForAdd(['users_id' => 2])), ['users_id' => 2]);

echo "Clés des compteurs (requête SQL atomique)\n";
$key = function (string $k): string {
    try {
        \GlpiPlugin\Glpimcp\Mcp\RateLimiter::assertKey($k);
        return 'OK';
    } catch (\InvalidArgumentException) {
        return 'REFUSÉ';
    }
};
foreach (['req:t12', 'w:u3', 'w:cclaude.ai', 'dcr:ip:203.0.113.9', 'dcr:ip:2001:db8::1', 'dcr:all', 'cimd:all', 'alert:client42'] as $k) {
    check("clé $k", $key($k), 'OK');
}
foreach (["req:t1' OR 1=1 -- ", 'REQ:t1', "w:u1\\", 'w:u1`', str_repeat('a', 120)] as $k) {
    check('clé refusée ' . substr($k, 0, 20), $key($k), 'REFUSÉ');
}

echo "\n$pass réussi(s), $fail échec(s)\n";
exit($fail ? 1 : 0);
