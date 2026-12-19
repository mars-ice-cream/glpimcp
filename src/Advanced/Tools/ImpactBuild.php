<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced\Tools;

use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Advanced\Impact;
use GlpiPlugin\Glpimcp\Advanced\AdvancedTool;
use GlpiPlugin\Glpimcp\Advanced\Socle;

class ImpactBuild extends AdvancedTool
{
    public function name(): string
    {
        return 'glpi_impact_build';
    }

    public function title(): string
    {
        return 'Construire le graphe de dépendances (analyse d\'impact)';
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function isAvailable(Context $ctx): bool
    {
        return \Computer::canView() || \NetworkEquipment::canView() || \Appliance::canView();
    }

    public function description(): string
    {
        return "Remplit l'« Analyse d'impact » native de GLPI à partir des liens connus : ports réseau et câbles (switch → poste), périphériques (poste → écran), "
            . "hôte → VM (UUID), PDU → baie → équipements, serveur → instance de base → bases, équipements → application. Renvoie un schéma Mermaid, "
            . "les liens à créer (aperçu puis glpi_confirm_action, annulable) et les POINTS MANQUANTS sous forme de questions. Avant de les poser, cherche les "
            . "réponses dans tes autres sources (documentation, hyperviseur, supervision…) ; renvoie tout dans add_links avec la provenance, et UUID / n° de série "
            . "des éléments à créer pour éviter les doublons. Relançable après chaque inventaire, sans doublon.";
    }

    public function inputSchema(): array
    {
        $ref = self::obj([
            'itemtype' => self::str('Type (Computer, NetworkEquipment, Printer, Appliance, DatabaseInstance, Rack, PDU… ou switch, serveur, application)'),
            'id' => self::int('Id'), 'name' => self::str('Ou nom exact'), 'create' => self::bool("Créer l'élément s'il n'existe pas"),
            'uuid' => self::str("UUID : évite un doublon avec l'inventaire"), 'serial' => self::str("N° de série : évite un doublon avec l'inventaire"),
        ], ['itemtype']);
        return self::obj([
            'summary' => self::str('Résumé'),
            'deduce' => self::bool('Inclure les liens déduits (défaut oui)'),
            'add_links' => self::arr(self::obj([
                'source' => $ref, 'impacted' => self::arr($ref),
                'provenance' => self::str("D'où vient l'information (« Notion : Architecture ERP », « Proxmox »…)"),
            ], ['source', 'impacted']), null, ['maxItems' => 300]),
            'questions_only' => self::bool('Analyse seule : schéma + questions, sans rien préparer'),
        ]);
    }

    protected function run(Socle $socle, array $args, Context $ctx): mixed
    {
        return Impact::build($socle, $args);
    }
}
