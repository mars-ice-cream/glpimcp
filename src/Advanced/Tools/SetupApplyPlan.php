<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced\Tools;

use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Advanced\AdvancedTool;
use GlpiPlugin\Glpimcp\Advanced\Setup;
use GlpiPlugin\Glpimcp\Advanced\Socle;

class SetupApplyPlan extends AdvancedTool
{
    public function name(): string
    {
        return 'glpi_setup_apply_plan';
    }

    public function title(): string
    {
        return 'Appliquer un plan de paramétrage complet';
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function isAvailable(Context $ctx): bool
    {
        return !$ctx->isHelpdeskInterface();
    }

    public function description(): string
    {
        return "Prépare en UNE action (tout ou rien) un paramétrage complet issu du questionnaire : organisation, entités, lieux, groupes, utilisateurs, catégories, "
            . "statuts, calendrier + jours fériés, SLA, formulaires, réglages e-mail/sécurité, inventaire, désactivation des comptes démo. Chaque élément peut porter "
            . "un `ref` ; les champs parent/entity/group/calendar acceptent un ref ou un id. Aperçu détaillé puis glpi_confirm_action.";
    }

    public function inputSchema(): array
    {
        $r = self::idOrName("ref d'un élément du plan ou id existant");
        $org = [];
        foreach (['name' => 'Nom (renomme l\'entité racine)', 'address' => 'Adresse', 'postcode' => 'Code postal', 'town' => 'Ville',
            'country' => 'Pays', 'email' => 'E-mail', 'phonenumber' => 'Téléphone'] as $k => $d) {
            $org[$k] = self::str($d);
        }
        return self::obj([
            'summary' => self::str('Résumé du plan'),
            'organisation' => self::obj($org),
            'entities' => self::arr(self::obj(['ref' => self::str('ref'), 'name' => self::str('Nom'), 'parent' => $r, 'comment' => self::str('Commentaire')], ['name'])),
            'locations' => self::arr(self::obj(['ref' => self::str('ref'), 'name' => self::str('Nom'), 'parent' => $r, 'entity' => $r, 'address' => self::str('Adresse'),
                'postcode' => self::str('CP'), 'town' => self::str('Ville'), 'building' => self::str('Bâtiment'), 'room' => self::str('Pièce')], ['name'])),
            'groups' => self::arr(self::obj(['ref' => self::str('ref'), 'name' => self::str('Nom'), 'parent' => $r, 'entity' => $r,
                'technique' => self::bool('Groupe pouvant être attribué aux tickets'), 'demandeur' => self::bool('Groupe de demandeurs'), 'comment' => self::str('Commentaire')], ['name'])),
            'users' => self::arr(self::obj(['ref' => self::str('ref'), 'login' => self::str('Identifiant'), 'firstname' => self::str('Prénom'), 'realname' => self::str('Nom'),
                'email' => self::str('E-mail'), 'phone' => self::str('Téléphone'), 'profile' => self::idOrName('Profil (Technician, Self-Service, Admin…)'),
                'entity' => $r, 'location' => $r, 'groups' => self::arr($r)], ['login'])),
            'itil_categories' => self::arr(self::obj(['ref' => self::str('ref'), 'name' => self::str('Nom'), 'parent' => $r, 'entity' => $r, 'group' => $r, 'technician' => $r,
                'incident' => self::bool('Visible pour les incidents (défaut oui)'), 'demande' => self::bool('Visible pour les demandes (défaut oui)'), 'comment' => self::str('Commentaire')], ['name'])),
            'states' => self::arr(self::obj(['name' => self::str('Nom'), 'comment' => self::str('Commentaire')], ['name'])),
            'calendars' => self::arr(self::obj(['ref' => self::str('ref'), 'name' => self::str('Nom'), 'entity' => $r,
                'default_for_root_entity' => self::bool("Calendrier par défaut de l'entité racine"),
                'segments' => self::arr(self::obj(['days' => self::ints('1=lundi … 5=vendredi, 6=samedi, 0=dimanche'), 'begin' => self::str('HH:MM'), 'end' => self::str('HH:MM')], ['days', 'begin', 'end'])),
                'holidays' => self::arr(self::obj(['name' => self::str('Nom'), 'begin_date' => self::str('AAAA-MM-JJ'), 'end_date' => self::str('AAAA-MM-JJ'),
                    'is_perpetual' => self::bool('Tous les ans')], ['name', 'begin_date']))], ['name'])),
            'service_levels' => self::arr(self::obj(['ref' => self::str('ref'), 'name' => self::str('Nom'), 'entity' => $r, 'calendar' => $r,
                'targets' => self::arr(self::obj(['name' => self::str('Nom'), 'type' => self::str('prise_en_charge ou resolution', ['prise_en_charge', 'resolution']),
                    'value' => self::int('Valeur'), 'unit' => self::str('minute, hour, day ou month', ['minute', 'hour', 'day', 'month']),
                    'end_of_working_day' => self::bool('Fin de journée ouvrée')], ['name', 'type', 'value', 'unit']))], ['name', 'targets'])),
            'forms' => self::arr(self::anyObj('Même format que glpi_form_create')),
            'config' => self::anyObj('Réglages généraux (url_base, admin_email, from_email, use_notifications, notifications_mailing, smtp_mode, smtp_host, smtp_port, use_password_security, password_min_length…)'),
            'inventory_enabled' => self::bool("Activer l'inventaire natif"),
            'disable_demo_accounts' => self::bool('Désactiver les comptes tech, normal, post-only'),
        ]);
    }

    protected function run(Socle $socle, array $args, Context $ctx): mixed
    {
        return Setup::applyPlan($socle, $args);
    }
}
