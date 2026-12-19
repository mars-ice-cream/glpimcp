<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced;

use GlpiPlugin\Glpimcp\Mcp\ToolException;

/** Premier paramétrage guidé : état des lieux, questionnaire, plan complet appliqué en une transaction */
final class Setup
{
    public const SLM_TTR = 0;
    public const SLM_TTO = 1;
    public const CORE_KEYS = ['url_base', 'admin_email', 'from_email', 'use_notifications', 'notifications_mailing', 'smtp_mode', 'smtp_host',
        'use_password_security', 'password_min_length'];

    private static function count(Socle $socle, string $itemtype, ?array $filters = null): int
    {
        try {
            return count($socle->exportAll($itemtype, ['id'], $filters));
        } catch (ToolException) {
            return 0;
        }
    }

    private static function v(mixed $x): string
    {
        return $x === null ? 'None' : (is_bool($x) ? ($x ? 'True' : 'False') : (string) $x);
    }

    public static function audit(Socle $socle): array
    {
        $facts = $socle->facts(['Entity', 'Location', 'Group', 'ITILCategory', 'Calendar', 'CalendarSegment', 'SLA', 'KnowbaseItem', 'Computer', 'State']);
        $n = (array) ($facts['nombres'] ?? []);
        $nn = fn(string $k) => $n[$k] ?? null;
        try {
            $cfg = (array) ($socle->call('glpi_config_get', ['context' => 'core', 'keys' => self::CORE_KEYS])['valeurs'] ?? []);
        } catch (ToolException) {
            $cfg = null;
        }
        $checks = [];
        $add = function (string $domain, string $label, string $status, string $prio, string $detail, ?string $how = null) use (&$checks) {
            $row = ['domaine' => $domain, 'point' => $label, 'statut' => $status, 'priorité' => $prio, 'constat' => $detail];
            if ($how !== null && $status !== 'ok') {
                $row['comment_faire'] = $how;
            }
            $checks[] = $row;
        };

        $root = $socle->exportAll('Entity', ['name'], ['id' => 0]);
        $root_name = $root ? (string) $root[0]['name'] : '?';
        $add('Organisation', "Nom de l'entité racine", in_array($root_name, ['Root entity', 'Entité racine'], true) ? 'à faire' : 'ok', 'recommandé',
            "Nom actuel : « {$root_name} »", "Renommer l'entité racine au nom de l'organisation.");
        $add('Organisation', 'Entités (sites / filiales / clients)', ((int) $nn('Entity')) > 1 ? 'ok' : 'à vérifier', 'selon besoin', self::v($nn('Entity')) . ' entité(s).',
            "Créer des sous-entités seulement si les données doivent être cloisonnées (filiales, clients d'un prestataire).");
        $add('Organisation', 'Lieux (bâtiments, étages, bureaux)', Common::t($nn('Location')) ? 'ok' : 'à faire', 'recommandé', self::v($nn('Location')) . ' lieu(x).', "Créer l'arborescence des lieux.");
        $users = self::count($socle, 'User', ['is_active' => 1]);
        $add('Utilisateurs', 'Comptes utilisateurs', $users > 5 ? 'ok' : 'à faire', 'indispensable', "{$users} compte(s) actif(s) (dont les comptes par défaut).",
            "Importer depuis l'annuaire (LDAP/AD) ou créer les comptes.");
        if (array_key_exists('comptes_mot_de_passe_d_origine', $facts)) {
            $d = (array) $facts['comptes_mot_de_passe_d_origine'];
            $add('Sécurité', 'Mots de passe par défaut', $d ? 'à faire' : 'ok', 'indispensable',
                $d ? "Comptes avec mot de passe d'origine : " . implode(', ', $d) : 'Aucun compte avec mot de passe par défaut.',
                "Changer ces mots de passe dans GLPI ou désactiver les comptes inutiles. L'IA ne manipule pas les mots de passe.");
            $add('Utilisateurs', 'Annuaire LDAP / Active Directory', Common::t($facts['annuaires_ldap_actifs'] ?? null) ? 'ok' : 'à vérifier', 'selon besoin',
                self::v($facts['annuaires_ldap_actifs'] ?? null) . ' annuaire(s) actif(s).', 'Configuration > Authentification > Annuaires LDAP (à faire dans GLPI).');
        }
        if ($cfg !== null) {
            $sec = !in_array((string) ($cfg['use_password_security'] ?? '0'), ['0', ''], true);
            $add('Sécurité', 'Politique de mots de passe', $sec ? 'ok' : 'à faire', 'recommandé',
                $sec ? 'Activée (longueur min ' . self::v($cfg['password_min_length'] ?? null) . ').' : 'Désactivée.', 'glpi_config_set use_password_security=1, password_min_length=12…');
            $url = (string) ($cfg['url_base'] ?? '');
            $add('E-mails', "URL de l'application", $url !== '' && !preg_match('/localhost|127\.0\.0\.1/', $url) ? 'ok' : 'à faire', 'indispensable', 'URL : ' . ($url !== '' ? $url : '(vide)'),
                'url_base = URL publique de GLPI (sinon les liens des e-mails sont faux).');
            $mail = (string) ($cfg['admin_email'] ?? '');
            $from = Common::t($cfg['from_email'] ?? null) ? (string) $cfg['from_email'] : '(vide)';
            $add('E-mails', 'E-mail administrateur / expéditeur', $mail !== '' && !str_ends_with($mail, '@localhost') ? 'ok' : 'à faire', 'indispensable',
                'admin_email : ' . ($mail !== '' ? $mail : '(vide)') . " ; from_email : {$from}", 'admin_email, admin_email_name, from_email, noreply_email.');
            $notif = (string) ($cfg['use_notifications'] ?? '') === '1' && (string) ($cfg['notifications_mailing'] ?? '') === '1';
            $add('E-mails', 'Notifications par e-mail', $notif ? 'ok' : 'à faire', 'indispensable', $notif ? 'Activées.' : 'Désactivées : les utilisateurs ne reçoivent aucun e-mail.',
                'use_notifications=1, notifications_mailing=1 puis configurer le SMTP.');
            $modes = ['0' => 'fonction mail() de PHP', '1' => 'SMTP', '2' => 'SMTP+SSL', '3' => 'SMTP+TLS', '4' => 'SMTP+OAuth'];
            $sm = (string) ($cfg['smtp_mode'] ?? '');
            $add('E-mails', "Serveur d'envoi", ($sm !== '' ? $sm : '0') !== '0' ? 'ok' : 'à vérifier', 'recommandé',
                'Mode : ' . ($modes[$sm] ?? self::v($cfg['smtp_mode'] ?? null)) . (Common::t($cfg['smtp_host'] ?? null) ? " — {$cfg['smtp_host']}" : ''),
                'smtp_mode=3, smtp_host, smtp_port=587, smtp_username ; le mot de passe SMTP se saisit dans GLPI.');
        }
        if (array_key_exists('collecteurs_actifs', $facts)) {
            $add('E-mails', 'Collecteur (création de tickets par e-mail)', Common::t($facts['collecteurs_actifs']) ? 'ok' : 'à vérifier', 'recommandé',
                self::v($facts['collecteurs_actifs']) . ' collecteur(s) actif(s).', 'Configuration > Collecteurs (à faire dans GLPI : mot de passe de boîte mail).');
        }
        $add('Utilisateurs', 'Groupes (équipes techniques, services)', Common::t($nn('Group')) ? 'ok' : 'à faire', 'indispensable', self::v($nn('Group')) . ' groupe(s).',
            'Créer au moins un groupe technique « Support » et éventuellement des groupes par service.');
        $add('Assistance', 'Catégories de tickets', ((int) $nn('ITILCategory')) >= 3 ? 'ok' : 'à faire', 'indispensable', self::v($nn('ITILCategory')) . ' catégorie(s).',
            'Créer une arborescence simple (Matériel, Logiciel, Réseau, Comptes & accès, Téléphonie…) avec le groupe technique associé.');
        $add('Assistance', 'Calendrier / heures ouvrées', Common::t($nn('CalendarSegment')) ? 'ok' : 'à faire', 'recommandé',
            self::v($nn('Calendar')) . ' calendrier(s), ' . self::v($nn('CalendarSegment')) . ' plage(s) horaire(s).', "Définir les heures d'ouverture du support (nécessaire aux SLA).");
        $add('Assistance', 'Niveaux de service (SLA)', Common::t($nn('SLA')) ? 'ok' : 'à vérifier', 'selon besoin', self::v($nn('SLA')) . ' SLA.', 'Créer un niveau de service (prise en charge, résolution).');
        $rules = self::count($socle, 'RuleTicket', ['sub_type' => 'RuleTicket', 'is_active' => 1]);
        $add('Assistance', 'Règles métier des tickets', $rules ? 'ok' : 'à vérifier', 'confort', "{$rules} règle(s) active(s).", 'Ex : attribuer au groupe technique selon la catégorie.');
        $forms = self::count($socle, 'Glpi\\Form\\Form', ['is_active' => 1]);
        $add('Assistance', 'Formulaires du catalogue de services', $forms > 2 ? 'ok' : 'à faire', 'recommandé', "{$forms} formulaire(s) actif(s) (GLPI en fournit 2 d'exemple).",
            'Créer les formulaires des demandes fréquentes (arrivée/départ salarié, demande de matériel, accès…) avec glpi_form_create.');
        $add('Assistance', 'Base de connaissances / FAQ', Common::t($nn('KnowbaseItem')) ? 'ok' : 'à vérifier', 'confort', self::v($nn('KnowbaseItem')) . ' article(s).',
            'Rédiger les premières FAQ (mot de passe oublié, VPN, imprimante…).');
        $inv = Common::t($facts['inventaire_activé'] ?? null);
        $add('Parc', 'Inventaire automatique (agent GLPI)', $inv ? 'ok' : 'à faire', 'recommandé', $inv ? 'Inventaire natif activé.' : 'Inventaire natif désactivé.',
            "Activer l'inventaire puis déployer l'agent GLPI sur les postes.");
        $add('Parc', 'Ordinateurs', Common::t($nn('Computer')) ? 'ok' : 'à faire', 'recommandé', self::v($nn('Computer')) . ' ordinateur(s).', "Agent d'inventaire ou import.");
        $add('Parc', 'Statuts de matériel', Common::t($nn('State')) ? 'ok' : 'à faire', 'confort', self::v($nn('State')) . ' statut(s).', 'Créer : En service, En stock, En réparation, Rebut.');
        if (array_key_exists('taches_cron_mode_cli', $facts)) {
            $add('Technique', 'Tâches automatiques (cron)', 'à vérifier', 'indispensable',
                self::v($facts['taches_cron_mode_cli']) . ' tâche(s) en mode CLI : il faut une entrée cron système « php bin/console glpi:cron » chaque minute, sinon e-mails et SLA ne tournent pas.',
                'Sur le serveur : * * * * * www-data php /var/www/glpi/bin/console glpi:cron');
        }
        $summary = ['ok' => 0, 'à faire' => 0, 'à vérifier' => 0];
        foreach ($checks as $c) {
            $summary[$c['statut']] = ($summary[$c['statut']] ?? 0) + 1;
        }
        return ['synthèse' => $summary, 'checklist' => $checks, 'suite' => 'Appelle glpi_setup_questionnaire et pose les questions, en sautant ce qui est déjà « ok ».'];
    }

    public static function questionnaire(): array
    {
        $q = fn(string $q, array $extra) => ['q' => $q] + $extra;
        return [
            'mode_d_emploi' => [
                'Pose les questions étape par étape, 1 à 3 à la fois, avec des mots simples.',
                'Saute les étapes déjà « ok » dans glpi_setup_audit, mais signale-le.',
                "Propose toujours la réponse recommandée ; l'utilisateur peut répondre « je ne sais pas ».",
                'À la fin, récapitule le plan complet en langage clair, fais-le valider, puis appelle glpi_setup_apply_plan.',
            ],
            'étapes' => [
                ['étape' => '1. Organisation', 'questions' => [
                    $q('Quel est le nom de votre organisation ?', ['pourquoi' => "Renommer l'entité racine.", 'plan' => 'organisation.name']),
                    $q('Avez-vous plusieurs sociétés, filiales ou clients dont les données doivent être séparées ?', ['recommandé' => 'Non pour une PME seule → une seule entité.', 'plan' => 'entities[]']),
                    $q('Sur combien de sites / bâtiments êtes-vous ? (nom, ville, éventuellement étages ou bureaux)', ['pourquoi' => 'Localiser le matériel et les demandeurs.', 'plan' => 'locations[]'])]],
                ['étape' => '2. Équipe support', 'questions' => [
                    $q('Qui traite les demandes informatiques ? (interne, prestataire, les deux)', ['plan' => 'groups[] (technique)']),
                    $q('Faut-il plusieurs niveaux ou équipes (ex : N1 accueil, N2 systèmes & réseau) ?', ['recommandé' => 'Un seul groupe « Support informatique » au départ.', 'plan' => 'groups[]']),
                    $q('Quels services/départements existent côté utilisateurs ? (Compta, Production…)', ['pourquoi' => 'Groupes demandeurs pour statistiques et validations.', 'plan' => 'groups[] (demandeur)']),
                    $q('Quels techniciens faut-il créer (nom, prénom, e-mail, identifiant) ?', ['recommandé' => "Si annuaire AD/LDAP : ne pas créer à la main, l'import se fera depuis l'annuaire.", 'plan' => 'users[] (profile Technician)'])]],
                ['étape' => '3. Types de demandes', 'questions' => [
                    $q('Quels sont les grands thèmes des demandes ?', ['recommandé' => 'Matériel (PC, imprimantes), Logiciels, Réseau & Internet, Comptes & accès, Messagerie, Téléphonie, Demandes de matériel.', 'plan' => 'itil_categories[]']),
                    $q('Quelle équipe traite chaque thème ?', ['plan' => 'itil_categories[].group (ref)'])]],
                ['étape' => '4. Horaires et délais', 'questions' => [
                    $q('Quels sont les horaires du support ? (jours, heures, pause midi)', ['recommandé' => 'Lundi-vendredi 8h30-12h / 13h30-17h30.', 'plan' => 'calendars[]']),
                    $q('Fermetures annuelles ou jours fériés à exclure ?', ['plan' => 'calendars[].holidays']),
                    $q('Quels délais vous engagez-vous à tenir ? Prise en charge et résolution.', ['recommandé' => 'Prise en charge 4 h ouvrées, résolution 2 jours ouvrés (urgent : 1 h / 4 h).', 'plan' => 'service_levels[]'])]],
                ['étape' => '5. Communication par e-mail', 'questions' => [
                    $q('À quelle adresse web GLPI est-il accessible pour les utilisateurs ?', ['pourquoi' => 'Liens dans les e-mails.', 'plan' => 'config.url_base']),
                    $q('Quelle adresse e-mail doit envoyer les notifications ? (ex : support@votre-domaine.fr)', ['plan' => 'config.admin_email / from_email']),
                    $q('Activer les notifications par e-mail maintenant ?', ['recommandé' => 'Oui, une fois le SMTP renseigné.', 'plan' => 'config.use_notifications / notifications_mailing']),
                    $q("Quel serveur d'envoi (Microsoft 365, Google, serveur de l'hébergeur) ?", ['pourquoi' => "Hôte/port SMTP ; le mot de passe sera saisi dans GLPI par l'admin.", 'plan' => 'config.smtp_*'])]],
                ['étape' => '6. Parc informatique', 'questions' => [
                    $q("Voulez-vous inventorier automatiquement les PC avec l'agent GLPI ?", ['recommandé' => 'Oui.', 'plan' => 'inventory_enabled']),
                    $q('Quels statuts de matériel voulez-vous suivre ?', ['recommandé' => 'En service, En stock, En réparation, Prêt, Rebut.', 'plan' => 'states[]'])]],
                ['étape' => '7. Catalogue de services', 'questions' => [
                    $q('Quelles demandes reviennent souvent et mériteraient un formulaire ?', ['recommandé' => "Arrivée d'un salarié, Départ d'un salarié, Demande de matériel, Demande d'accès/logiciel.", 'plan' => 'forms[]']),
                    $q('Pour chacune : quelles informations sont indispensables ?', ['plan' => 'forms[].sections[].questions[]'])]],
                ['étape' => '8. Sécurité', 'questions' => [
                    $q('Imposer une politique de mot de passe (12 caractères, chiffres, majuscules) ?', ['recommandé' => 'Oui.', 'plan' => 'config.use_password_security…']),
                    $q('Désactiver les comptes de démonstration (tech, normal, post-only) ?', ['recommandé' => "Oui, s'ils ne servent pas.", 'plan' => 'disable_demo_accounts'])]],
            ],
            'à_faire_hors_IA' => [
                'Changer le mot de passe du compte glpi (et de tout compte par défaut).',
                "Saisir le mot de passe SMTP et tester l'envoi (Configuration > Notifications).",
                "Configurer l'annuaire LDAP/AD et le collecteur mail (contiennent des mots de passe).",
                'Planifier le cron système : * * * * * php bin/console glpi:cron',
                "Déployer l'agent GLPI sur les postes.",
            ],
            'à_savoir' => 'Le plan peut demander d\'activer temporairement, dans la configuration du plugin GLPI MCP, les types d\'actions « Utilisateurs et groupes » et « Configuration générale ».',
        ];
    }

    private static function time(mixed $t): string
    {
        if (!preg_match('/^(\d{1,2})[:h](\d{2})?$/', trim((string) $t), $m)) {
            throw new ToolException("Heure invalide « {$t} » (format HH:MM).");
        }
        return sprintf('%02d:%02d:00', (int) $m[1], (int) ($m[2] ?? 0));
    }

    public static function applyPlan(Socle $socle, array $args): array
    {
        $p = new SetupPlan($socle);
        $who = $socle->whoami();
        $ent_default = (int) ($who['entité_active']['id'] ?? 0);
        $has = fn(array $a, string $k) => array_key_exists($k, $a);
        $get = fn(array $a, string $k, mixed $def) => array_key_exists($k, $a) ? $a[$k] : $def;

        $o = (array) ($args['organisation'] ?? []);
        $inp = [];
        foreach (['name', 'address', 'postcode', 'town', 'country', 'email', 'phonenumber'] as $k) {
            if (isset($o[$k]) && $o[$k] !== '') {
                $inp[$k] = $o[$k];
            }
        }
        if ($inp) {
            $p->ops[] = ['op' => 'update', 'itemtype' => 'Entity', 'id' => 0, 'input' => $inp];
        }
        foreach ((array) ($args['entities'] ?? []) as $e) {
            $p->add('Entity', $e, ['name' => $e['name'], 'entities_id' => $p->ref($get($e, 'parent', 0)), 'comment' => $get($e, 'comment', '')]);
        }
        foreach ((array) ($args['locations'] ?? []) as $l) {
            $inp = ['name' => $l['name'], 'locations_id' => $p->ref($get($l, 'parent', 0)), 'entities_id' => $p->ref($get($l, 'entity', $ent_default)),
                'is_recursive' => 1, 'address' => $l['address'] ?? null, 'postcode' => $l['postcode'] ?? null, 'town' => $l['town'] ?? null,
                'building' => $l['building'] ?? null, 'room' => $l['room'] ?? null];
            $p->add('Location', $l, array_filter($inp, fn($v) => $v !== null));
        }
        foreach ((array) ($args['groups'] ?? []) as $g) {
            $tech = Common::t($g['technique'] ?? null);
            $p->add('Group', $g, ['name' => $g['name'], 'groups_id' => $p->ref($get($g, 'parent', 0)), 'entities_id' => $p->ref($get($g, 'entity', $ent_default)), 'is_recursive' => 1,
                'is_assign' => (int) $tech, 'is_task' => (int) $tech, 'is_notify' => 1, 'is_requester' => (int) (Common::t($g['demandeur'] ?? null) || !$tech), 'is_watcher' => 1,
                'is_usergroup' => 1, 'is_manager' => 1, 'is_itemgroup' => 1, 'comment' => $get($g, 'comment', '')]);
        }
        foreach ((array) ($args['users'] ?? []) as $u) {
            $login = trim((string) ($u['login'] ?? ''));
            if ($login === '') {
                throw new ToolException('Chaque utilisateur doit avoir un identifiant (login).');
            }
            if (Common::findOrNone($socle, 'User', $login)) {
                throw new ToolException("L'utilisateur « {$login} » existe déjà : retire-le du plan ou utilise glpi_update_items.");
            }
            $inp = array_filter(['name' => $login, 'firstname' => $u['firstname'] ?? null, 'realname' => $u['realname'] ?? null, 'phone' => $u['phone'] ?? null, 'is_active' => 1,
                'locations_id' => isset($u['location']) ? $p->ref($u['location']) : null], fn($v) => $v !== null);
            if (Common::t($u['email'] ?? null)) {
                $inp['_useremails'] = ['-1' => (string) $u['email']];
            }
            if (Common::t($u['profile'] ?? null)) {
                $inp['_profiles_id'] = $p->profileId($u['profile']);
                $inp['_entities_id'] = $p->ref($get($u, 'entity', $ent_default));
                $inp['_is_recursive'] = 1;
            }
            $uref = Common::t($u['ref'] ?? null) ? (string) $u['ref'] : "user_{$login}";
            $p->add('User', array_merge($u, ['ref' => $uref]), $inp);
            foreach ((array) ($u['groups'] ?? []) as $gref) {
                $p->ops[] = ['op' => 'add', 'itemtype' => 'Group_User', 'input' => ['users_id' => '@ref:' . $uref, 'groups_id' => $p->ref($gref)]];
            }
        }
        foreach ((array) ($args['itil_categories'] ?? []) as $c) {
            $p->add('ITILCategory', $c, ['name' => $c['name'], 'itilcategories_id' => $p->ref($get($c, 'parent', 0)), 'entities_id' => $p->ref($get($c, 'entity', $ent_default)),
                'is_recursive' => 1, 'groups_id' => $p->ref($get($c, 'group', 0)), 'users_id' => $p->ref($get($c, 'technician', 0)),
                'is_incident' => (int) (bool) $get($c, 'incident', true), 'is_request' => (int) (bool) $get($c, 'demande', true), 'is_problem' => 1, 'is_change' => 1,
                'is_helpdeskvisible' => 1, 'comment' => $get($c, 'comment', '')]);
        }
        foreach ((array) ($args['states'] ?? []) as $st) {
            $p->add('State', $st, ['name' => $st['name'], 'comment' => $get($st, 'comment', ''), 'entities_id' => 0, 'is_recursive' => 1]);
        }
        foreach (array_values((array) ($args['calendars'] ?? [])) as $k => $cal) {
            $cref = Common::t($cal['ref'] ?? null) ? (string) $cal['ref'] : "calendar_{$k}";
            $p->add('Calendar', array_merge($cal, ['ref' => $cref]), ['name' => $cal['name'], 'entities_id' => $p->ref($get($cal, 'entity', 0)), 'is_recursive' => 1]);
            foreach ((array) ($cal['segments'] ?? []) as $seg) {
                foreach ((array) $seg['days'] as $day) {
                    if ((int) $day < 0 || (int) $day > 6) {
                        throw new ToolException('Jour invalide dans le calendrier (0=dimanche … 6=samedi).');
                    }
                    $p->ops[] = ['op' => 'add', 'itemtype' => 'CalendarSegment', 'input' => ['calendars_id' => '@ref:' . $cref, 'day' => (int) $day, 'begin' => self::time($seg['begin']),
                        'end' => self::time($seg['end']), 'entities_id' => $p->ref($get($cal, 'entity', 0)), 'is_recursive' => 1]];
                }
            }
            foreach (array_values((array) ($cal['holidays'] ?? [])) as $h => $hol) {
                $href = "{$cref}_holiday_{$h}";
                $p->ops[] = ['op' => 'add', 'itemtype' => 'Holiday', 'ref' => $href, 'input' => ['name' => $hol['name'], 'begin_date' => $hol['begin_date'],
                    'end_date' => Common::t($hol['end_date'] ?? null) ? $hol['end_date'] : $hol['begin_date'],
                    'is_perpetual' => (int) Common::t($hol['is_perpetual'] ?? null), 'entities_id' => 0, 'is_recursive' => 1]];
                $p->ops[] = ['op' => 'add', 'itemtype' => 'Calendar_Holiday', 'input' => ['calendars_id' => '@ref:' . $cref, 'holidays_id' => '@ref:' . $href]];
            }
            if (Common::t($cal['default_for_root_entity'] ?? null)) {
                $p->ops[] = ['op' => 'update', 'itemtype' => 'Entity', 'id' => 0, 'input' => ['calendars_id' => '@ref:' . $cref]];
            }
        }
        foreach (array_values((array) ($args['service_levels'] ?? [])) as $k => $sl) {
            $sref = Common::t($sl['ref'] ?? null) ? (string) $sl['ref'] : "slm_{$k}";
            $p->add('SLM', array_merge($sl, ['ref' => $sref]), ['name' => $sl['name'], 'entities_id' => $p->ref($get($sl, 'entity', 0)), 'is_recursive' => 1,
                'calendars_id' => $p->ref($get($sl, 'calendar', 0)), 'use_ticket_calendar' => 0]);
            foreach ((array) ($sl['targets'] ?? []) as $t) {
                $p->ops[] = ['op' => 'add', 'itemtype' => 'SLA', 'input' => [
                    'name' => $t['name'], 'slms_id' => '@ref:' . $sref, 'type' => ($t['type'] ?? null) === 'prise_en_charge' ? self::SLM_TTO : self::SLM_TTR,
                    'number_time' => max(1, (int) $t['value']), 'definition_time' => in_array($t['unit'] ?? null, ['minute', 'hour', 'day', 'month'], true) ? $t['unit'] : 'hour',
                    'end_of_working_day' => (int) Common::t($t['end_of_working_day'] ?? null), 'entities_id' => $p->ref($get($sl, 'entity', 0)), 'is_recursive' => 1,
                    'calendars_id' => $p->ref($get($sl, 'calendar', 0)), 'use_ticket_calendar' => 0]];
            }
        }
        foreach ((array) ($args['forms'] ?? []) as $f) {
            $p->ops[] = ['op' => 'form_build', 'spec' => (array) $f];
        }
        if (Common::t($args['config'] ?? null)) {
            $cfg = (array) $args['config'];
            $known = (array) ($socle->call('glpi_config_get', ['context' => 'core', 'keys' => array_keys($cfg)])['valeurs'] ?? []);
            $unknown = array_values(array_filter(array_keys($cfg), fn($k) => !array_key_exists($k, $known)));
            if ($unknown) {
                throw new ToolException('Réglage(s) inconnu(s) : ' . implode(', ', $unknown) . '.');
            }
            $p->ops[] = ['op' => 'config', 'context' => 'core', 'values' => array_map(fn($v) => is_bool($v) ? (int) $v : $v, $cfg)];
        }
        if ($has($args, 'inventory_enabled')) {
            $p->ops[] = ['op' => 'config', 'context' => 'inventory', 'values' => ['enabled_inventory' => (int) Common::t($args['inventory_enabled'])]];
        }
        if (Common::t($args['disable_demo_accounts'] ?? null)) {
            foreach (['tech', 'normal', 'post-only'] as $demo) {
                $rows = $socle->call('glpi_export', ['itemtype' => 'User', 'filters' => ['name' => $demo, 'is_active' => 1], 'fields' => ['name'], 'limit' => 1])['lignes'] ?? [];
                if ($rows) {
                    $p->ops[] = ['op' => 'update', 'itemtype' => 'User', 'id' => (int) $rows[0]['id'], 'input' => ['is_active' => 0]];
                }
            }
        }
        if (!$p->ops) {
            throw new ToolException('Le plan est vide.');
        }
        $summary = Common::t($args['summary'] ?? null) ? (string) $args['summary'] : 'Plan de premier paramétrage GLPI';
        $res = $socle->apply($summary, $p->ops, 'Assistant IA — paramétrage');
        $res['nb_opérations'] = count($p->ops);
        return $res;
    }
}
