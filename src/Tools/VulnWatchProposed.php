<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpimcp\Tools;

use GlpiPlugin\Glpimcp\Integrations\VulnWatch;
use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Mcp\Tool;
use GlpiPlugin\Vulnwatch\AiReview;

class VulnWatchProposed extends Tool
{
    public function name(): string
    {
        return 'glpi_vulnwatch_proposed';
    }

    public function title(): string
    {
        return __('Pending software associations (VulnWatch)', 'glpimcp');
    }

    public function isAvailable(Context $ctx): bool
    {
        return VulnWatch::canReadMappings() && !$ctx->isHelpdeskInterface();
    }

    public function description(): string
    {
        return "Associations logiciel → produit CPE devinées par VulnWatch et en attente d'une décision humaine (statut « proposée », "
            . "et « automatique » avec with_auto), avec la raison de l'analyse et l'avis déjà donné par l'assistant. À relire : "
            . "vérifier le produit avec glpi_vulnwatch_cpe_lookup, puis donner un avis argumenté avec glpi_vulnwatch_propose_mapping.";
    }

    public function inputSchema(): array
    {
        return self::obj([
            'with_auto' => self::bool('Inclure les associations automatiques (dictionnaire, confiance élevée)'),
            'limit'     => self::int('Nombre de lignes (défaut 50, max 300)'),
            'offset'    => self::int('Décalage pour la page suivante'),
        ]);
    }

    public function call(array $args, Context $ctx): mixed
    {
        $auto = !empty($args['with_auto']);
        $limit = min(300, max(1, (int) ($args['limit'] ?? 50)));
        $offset = max(0, (int) ($args['offset'] ?? 0));
        $rows = AiReview::pending($auto, $limit, $offset);
        $total = AiReview::countPending($auto);
        return [
            'note' => VulnWatch::INVENTORY_NOTE . " Un avis de l'assistant n'est jamais une décision : seule une personne valide ou rejette, dans VulnWatch > Associations.",
            'associations' => $rows,
            'total' => $total,
            'suivant' => $offset + count($rows) < $total ? $offset + count($rows) : null,
        ];
    }
}
