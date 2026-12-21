<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpimcp\Tools;

use GlpiPlugin\Glpimcp\Integrations\VulnWatch;
use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Mcp\Tool;
use GlpiPlugin\Vulnwatch\AiReview;

class VulnWatchUnmapped extends Tool
{
    public function name(): string
    {
        return 'glpi_vulnwatch_unmapped';
    }

    public function title(): string
    {
        return __('Unrecognised software (VulnWatch)', 'glpimcp');
    }

    public function isAvailable(Context $ctx): bool
    {
        return VulnWatch::canReadMappings() && !$ctx->isHelpdeskInterface();
    }

    public function description(): string
    {
        return "Logiciels installés que VulnWatch ne rattache à aucun produit CPE (donc non analysés) : nom, éditeur, versions vues "
            . "et nombre d'actifs, du plus répandu au moins répandu, dans les entités visibles. Aucun nom de machine ni d'entité. "
            . "Pour chacun, vérifier le produit avec glpi_vulnwatch_cpe_lookup puis proposer l'association avec glpi_vulnwatch_propose_mapping.";
    }

    public function inputSchema(): array
    {
        return self::obj([
            'limit' => self::int('Nombre de logiciels (défaut 50, max 300)'),
        ]);
    }

    public function call(array $args, Context $ctx): mixed
    {
        $rows = AiReview::unmapped(min(300, max(1, (int) ($args['limit'] ?? 50))));
        return [
            'note' => VulnWatch::INVENTORY_NOTE,
            'logiciels' => array_map(static fn(array $u) => [
                'logiciel' => $u['name'], 'éditeur' => $u['manufacturer'], 'nom_normalisé' => $u['name_norm'],
                'versions_vues' => $u['versions'] ?? [], 'actifs' => (int) $u['assets'],
            ], $rows),
            'nombre' => count($rows),
        ];
    }
}
