<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced\Tools;

use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Advanced\Impact;
use GlpiPlugin\Glpimcp\Advanced\AdvancedTool;
use GlpiPlugin\Glpimcp\Advanced\Socle;

class ImpactQuery extends AdvancedTool
{
    public function name(): string
    {
        return 'glpi_impact_query';
    }

    public function title(): string
    {
        return 'Qui est touché si… / de quoi dépend…';
    }

    public function isAvailable(Context $ctx): bool
    {
        return \Computer::canView() || \NetworkEquipment::canView() || \Appliance::canView();
    }

    public function description(): string
    {
        return "Lecture seule. À partir d'un élément (id ou nom) : direction=impacts → tout ce qui serait touché s'il tombait ; depends → tout ce dont il dépend ; both. "
            . "Liens de l'analyse d'impact GLPI et, par défaut, liens déduits (pointillés). Renvoie la liste par type, les liens avec leur provenance et un schéma Mermaid.";
    }

    public function inputSchema(): array
    {
        return self::obj([
            'itemtype' => self::str('Type ou alias (switch, serveur, application…)'), 'id' => self::int('Id'), 'name' => self::str('Ou nom exact'),
            'direction' => self::str('impacts (défaut), depends, both', ['impacts', 'depends', 'both']), 'depth' => self::int('Profondeur (défaut 4, max 8)'),
            'include_deduced' => self::bool('Inclure les liens déduits non enregistrés (défaut oui)'),
        ], ['itemtype']);
    }

    protected function run(Socle $socle, array $args, Context $ctx): mixed
    {
        return Impact::query($socle, $args);
    }
}
