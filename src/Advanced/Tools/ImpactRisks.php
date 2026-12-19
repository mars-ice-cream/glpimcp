<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced\Tools;

use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Advanced\Impact;
use GlpiPlugin\Glpimcp\Advanced\AdvancedTool;
use GlpiPlugin\Glpimcp\Advanced\Socle;

class ImpactRisks extends AdvancedTool
{
    public function name(): string
    {
        return 'glpi_impact_risks';
    }

    public function title(): string
    {
        return 'Faiblesses de l\'infrastructure (points uniques de défaillance)';
    }

    public function isAvailable(Context $ctx): bool
    {
        return \Computer::canView() || \NetworkEquipment::canView() || \Appliance::canView();
    }

    public function description(): string
    {
        return "Lecture seule. Analyse le graphe de dépendances : éléments les plus critiques (pondérés), points uniques de défaillance probables, maillons faibles "
            . "(garantie expirée, pas de contrat, OS en fin de support, base non sauvegardée, statut dégradé, incidents répétés, problèmes ouverts), applications "
            . "aux dépendances inconnues, plan d'actions, questions de redondance, schéma (critiques en rouge). Idéal pour un rapport d'audit client.";
    }

    public function inputSchema(): array
    {
        return self::obj([
            'top' => self::int('Éléments critiques détaillés (défaut 15)'),
            'include_deduced' => self::bool('Inclure les liens déduits (défaut oui)'),
        ]);
    }

    protected function run(Socle $socle, array $args, Context $ctx): mixed
    {
        return Impact::risks($socle, $args);
    }
}
