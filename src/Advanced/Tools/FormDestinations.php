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

class FormDestinations extends AdvancedTool
{
    public function name(): string
    {
        return 'glpi_form_destinations';
    }

    public function title(): string
    {
        return 'Destinations d\'un formulaire (dont conditionnelles)';
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function isAvailable(Context $ctx): bool
    {
        return Form::canView();
    }

    public function description(): string
    {
        return "Gère ce que crée un formulaire existant à la soumission : lister, ajouter, modifier, supprimer. Une destination = ticket, changement ou problème, "
            . "créé toujours, SI ou SAUF SI des réponses correspondent. Mêmes champs que glpi_form_create. lister = lecture seule ; les autres renvoient un aperçu.";
    }

    public function inputSchema(): array
    {
        return self::obj([
            'action' => self::str('lister, ajouter, modifier, supprimer', ['lister', 'ajouter', 'modifier', 'supprimer']),
            'form_id' => self::int('Formulaire'),
            'destination_id' => self::int('Destination (modifier / supprimer)'),
            'destination' => self::obj([
                'type' => self::str('ticket, changement ou probleme', ['ticket', 'changement', 'probleme']),
                'name' => self::str('Nom'),
                'when' => ['description' => '"toujours" ou {"mode":"si"|"sauf_si","conditions":[{"question","operator","value","logic":"et|ou"}]}'],
                'type_ticket' => self::str('incident ou demande (tickets)'),
            ] + Forms::destinationFields()),
        ], ['action', 'form_id']);
    }

    protected function run(Socle $socle, array $args, Context $ctx): mixed
    {
        return Forms::destinations($socle, $args);
    }
}
