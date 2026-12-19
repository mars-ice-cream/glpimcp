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

class FormAudit extends AdvancedTool
{
    public function name(): string
    {
        return 'glpi_form_audit';
    }

    public function title(): string
    {
        return 'Repérer les formulaires dupliqués (par site, langue…)';
    }

    public function isAvailable(Context $ctx): bool
    {
        return Form::canView();
    }

    public function description(): string
    {
        return "Analyse les formulaires et repère les « jumeaux » : même formulaire dupliqué par entité (site), avec des valideurs ou des langues différents. "
            . "Pour chaque famille : entités, entité commune où placer un formulaire unique, questions communes / spécifiques, alignement (traductions), "
            . "valideurs par entité, langues. Prépare glpi_form_consolidate. Regroupement heuristique : à vérifier (family_threshold ajustable).";
    }

    public function inputSchema(): array
    {
        return self::obj([
            'include_inactive' => self::bool('Inclure les formulaires inactifs'),
            'family_threshold' => ['type' => 'number', 'description' => 'Seuil 0-1 (défaut 0.55)'],
            'forms_id' => self::ints('Analyser seulement ces formulaires'),
        ]);
    }

    protected function run(Socle $socle, array $args, Context $ctx): mixed
    {
        return Forms::audit($socle, $args);
    }
}
