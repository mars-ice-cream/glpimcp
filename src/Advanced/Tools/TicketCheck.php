<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced\Tools;

use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Advanced\AdvancedTool;
use GlpiPlugin\Glpimcp\Advanced\Socle;
use GlpiPlugin\Glpimcp\Advanced\TicketQuality;

class TicketCheck extends AdvancedTool
{
    public function name(): string
    {
        return 'glpi_ticket_check';
    }

    public function title(): string
    {
        return 'Contrôle qualité ITIL des tickets';
    }

    public function isAvailable(Context $ctx): bool
    {
        return \Ticket::canView();
    }

    public function description(): string
    {
        return "Contrôle un ou plusieurs tickets (lecture seule) : type incident/demande cohérent avec le texte, catégorie absente ou invalide (pour l'entité "
            . "ou pour le type) avec catégories valides proposées, demandeur absent, non attribué, délais dépassés, et langue (demandeur, derniers suivis, "
            . "texte AVANT envoi via draft). Sans ids : revue des tickets ouverts. Corrections proposées à appliquer avec glpi_update_items après accord.";
    }

    public function inputSchema(): array
    {
        return self::obj([
            'ids'           => self::ints('Tickets (défaut : tickets ouverts)'),
            'draft'         => self::str("Texte qu'on s'apprête à envoyer (un seul ticket)"),
            'limit'         => self::int('Tickets ouverts passés en revue (défaut 30, max 200)'),
            'only_problems' => self::bool('Seulement les tickets avec constats (défaut oui)'),
        ]);
    }

    protected function run(Socle $socle, array $args, Context $ctx): mixed
    {
        return TicketQuality::run($socle, $args);
    }
}
