<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced\Tools;

use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Advanced\Common;
use GlpiPlugin\Glpimcp\Advanced\Forms;
use GlpiPlugin\Glpimcp\Advanced\AdvancedTool;
use GlpiPlugin\Glpimcp\Advanced\Rules;
use GlpiPlugin\Glpimcp\Advanced\Socle;
use Glpi\Form\Form;

class FormConsolidate extends AdvancedTool
{
    public function name(): string
    {
        return 'glpi_form_consolidate';
    }

    public function title(): string
    {
        return 'Fusionner des formulaires dupliqués en un seul';
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function isAvailable(Context $ctx): bool
    {
        return Form::canCreate();
    }

    public function description(): string
    {
        return "Remplace une famille de formulaires dupliqués (par site/entité/langue) par UN formulaire, en une action annulable : 1) groupes de valideurs par entité "
            . "(avec membres), 2) formulaire unique (format glpi_form_create : destination entity=\"demandeur\", catégorie dédiée, traductions…), 3) règles "
            . "« entité + catégorie → validation » (format glpi_rule_create ; valeurs : nom, id ou \"@ref:<ref du groupe>\"), 4) désactivation des anciens formulaires. "
            . "Par défaut (switch_now=false) le nouveau formulaire et les règles sont créés INACTIFS pour test. Préparer avec glpi_form_audit.";
    }

    public function inputSchema(): array
    {
        return self::obj([
            'summary' => self::str('Résumé'),
            'source_forms' => self::ints('Formulaires remplacés'),
            'groups' => self::arr(self::obj([
                'ref' => self::str('Référence ("@ref:<ref>" dans les règles)'),
                'name' => self::str('Nom du groupe'),
                'entity' => self::idOrName('Entité (id ou nom)'),
                'members' => self::arr(['type' => ['string', 'integer']], 'Utilisateurs (id ou login)'),
                'comment' => self::str('Commentaire'),
            ], ['ref', 'name'])),
            'form' => self::anyObj('Formulaire unique (format glpi_form_create)'),
            'rules' => self::arr(Rules::schema()),
            'switch_now' => self::bool('Activer tout de suite et désactiver les anciens (défaut : non, test d\'abord)'),
        ], ['source_forms', 'form']);
    }

    protected function run(Socle $socle, array $args, Context $ctx): mixed
    {
        return Forms::consolidate($socle, $args);
    }
}
