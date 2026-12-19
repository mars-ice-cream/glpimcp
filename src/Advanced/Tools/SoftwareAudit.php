<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced\Tools;

use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Advanced\Common;
use GlpiPlugin\Glpimcp\Advanced\AdvancedTool;
use GlpiPlugin\Glpimcp\Advanced\Socle;
use GlpiPlugin\Glpimcp\Advanced\Software;

class SoftwareAudit extends AdvancedTool
{
    public function name(): string
    {
        return 'glpi_software_audit';
    }

    public function title(): string
    {
        return 'Audit du catalogue de logiciels';
    }

    public function isAvailable(Context $ctx): bool
    {
        return \Software::canView();
    }

    public function description(): string
    {
        return "Analyse les logiciels remontés par l'inventaire : familles de doublons (même logiciel sous plusieurs noms, architectures ou versions "
            . "dans le nom) avec nom proposé, logiciel à garder et règle de dictionnaire suggérée ; bruit (runtimes, KB, pilotes, composants de mise à jour) ; "
            . "logiciels sans éditeur ni catégorie, avec catégories proposées. Lecture seule. Présente une synthèse, demande quoi garder/fusionner/ignorer, "
            . "puis glpi_software_normalize.";
    }

    public function inputSchema(): array
    {
        return self::obj([
            'max_families' => self::int('Nombre max de familles (défaut 60)'),
            'filter'       => self::str('Ne garder que les logiciels dont le nom contient ce texte'),
        ]);
    }

    protected function run(Socle $socle, array $args, Context $ctx): mixed
    {
        $rows = Software::load($socle, Common::t($args['filter'] ?? null) ? (string) $args['filter'] : null);
        if (!$rows) {
            return ['synthèse' => ['logiciels' => 0], 'conseil' => "Aucun logiciel visible. Déployez l'agent GLPI ou vérifiez l'entité active."];
        }
        $max = (int) ($args['max_families'] ?? 0) ?: 60;
        return Software::audit($rows, max(1, min(300, $max)));
    }
}
