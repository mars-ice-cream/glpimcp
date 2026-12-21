<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpimcp\Tools;

use GlpiPlugin\Glpimcp\Integrations\VulnWatch;
use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Mcp\PendingActions;
use GlpiPlugin\Glpimcp\Mcp\Tool;
use GlpiPlugin\Glpimcp\Mcp\ToolException;

class VulnWatchProposeMapping extends Tool
{
    public const MAX = 50;

    public function name(): string
    {
        return 'glpi_vulnwatch_propose_mapping';
    }

    public function title(): string
    {
        return __('Give an opinion on software associations (VulnWatch)', 'glpimcp');
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function isAvailable(Context $ctx): bool
    {
        return VulnWatch::canOpineMappings() && !$ctx->isHelpdeskInterface();
    }

    public function description(): string
    {
        return "Donne un avis argumenté sur des associations logiciel → produit CPE de VulnWatch : accept (proposer l'association, "
            . "ou approuver une association en attente) ou reject (rejet argumenté d'une association en attente, ex. « composant SSRS, "
            . "pas SharePoint Server »). Un avis n'est JAMAIS une décision : une association nouvelle entre au statut « proposée » "
            . "(résultats « À vérifier » seulement) et seule une personne valide ou rejette dans VulnWatch > Associations. Une décision "
            . "humaine existante n'est jamais modifiée. Vérifier d'abord le produit avec glpi_vulnwatch_cpe_lookup. Aperçu puis confirmation, "
            . "journal, annulable tant que personne n'a décidé.";
    }

    public function inputSchema(): array
    {
        return self::obj([
            'opinions' => ['type' => 'array', 'minItems' => 1, 'maxItems' => self::MAX, 'description' => 'Avis (50 au plus)', 'items' => self::obj([
                'software_name' => self::str('Nom du logiciel tel qu\'inventorié'),
                'manufacturer'  => self::str('Éditeur tel qu\'inventorié'),
                'vendor'        => self::str('Vendor CPE'),
                'product'       => self::str('Product CPE'),
                'verdict'       => self::str('Avis', ['accept', 'reject']),
                'reason'        => self::str('Motif lisible par la personne qui décidera (10 caractères au moins)'),
            ], ['software_name', 'vendor', 'product', 'verdict', 'reason'])],
        ], ['opinions']);
    }

    public function call(array $args, Context $ctx): mixed
    {
        $list = self::requireArg($args, 'opinions');
        if (!is_array($list) || $list === [] || count($list) > self::MAX) {
            throw new ToolException('opinions : 1 à ' . self::MAX . ' avis.');
        }
        $ops = [];
        foreach (array_values($list) as $o) {
            if (!is_array($o)) {
                throw new ToolException('Chaque avis est un objet.');
            }
            $ops[] = ['op' => 'vulnwatch_mapping_opinion'] + array_intersect_key($o, array_flip(['software_name', 'manufacturer', 'vendor', 'product', 'verdict', 'reason']));
        }
        return PendingActions::propose($ctx, $this->name(),
            sprintf(__('%d opinion(s) on VulnWatch associations', 'glpimcp'), count($ops)), $ops);
    }
}
