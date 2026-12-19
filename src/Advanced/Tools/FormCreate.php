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

class FormCreate extends AdvancedTool
{
    public function name(): string
    {
        return 'glpi_form_create';
    }

    public function title(): string
    {
        return 'Créer un formulaire (langage naturel)';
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
        return "Conçoit et prépare un formulaire GLPI natif (catalogue de services) : sections, questions, types, options, obligatoire, conditions d'affichage "
            . "(show_if/hide_if), destination(s) éventuellement conditionnelles (ticket, changement, problème ; entité du demandeur, titre avec {{réponses}}, "
            . "catégorie, acteurs, validation), traductions, restriction d'accès, brouillon. Aperçu puis glpi_confirm_action ; annulable.";
    }

    public function inputSchema(): array
    {
        return Forms::formSchema();
    }

    protected function run(Socle $socle, array $args, Context $ctx): mixed
    {
        return $socle->apply('Création du formulaire « ' . ($args['name'] ?? '') . ' »', [['op' => 'form_build', 'spec' => $args]], 'Assistant IA — formulaires');
    }
}
