<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpimcp\Tools;

use GlpiPlugin\Glpimcp\Integrations\OrderPlugin;
use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Mcp\PendingActions;
use GlpiPlugin\Glpimcp\Mcp\Tool;
use GlpiPlugin\Glpimcp\Mcp\ToolException;
use Session;

class OrderSetWarranty extends Tool
{
    public function name(): string
    {
        return 'glpi_order_set_warranty';
    }

    public function title(): string
    {
        return __('Set the warranty of ordered items', 'glpimcp');
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function isAvailable(Context $ctx): bool
    {
        return OrderPlugin::canView() && Session::haveRight('infocom', UPDATE) && !$ctx->isHelpdeskInterface();
    }

    /** Arguments de garantie, partagés avec glpi_order_receive et glpi_order_link_items */
    public static function warrantySchema(): array
    {
        return [
            'warranty_months' => self::int('Durée de garantie en mois (-1 : à vie)'),
            'warranty_start'  => self::str('Début de garantie : « livraison », « facture », « commande » ou une date AAAA-MM-JJ'),
            'warranty_info'   => self::str('Informations de garantie (contrat, prestataire, type d\'intervention…)'),
        ];
    }

    public function description(): string
    {
        return "Renseigne en lot la garantie (onglet Gestion) du matériel lié à une commande du plugin Gestion des commandes : durée en mois, "
            . "début à la livraison, à la facture, à la commande ou à une date, et informations. Par défaut tout le matériel lié à la commande, "
            . "ou seulement une référence, ou des matériels précis (numéro de série, nom). GLPI en déduit la fin de garantie et ses alertes. "
            . "Aperçu (garantie actuelle → nouvelle) puis confirmation.";
    }

    public function inputSchema(): array
    {
        return self::obj(['order' => self::str('Commande : identifiant ou numéro')] + self::warrantySchema() + [
            'reference' => self::str('Seulement le matériel de cette référence (identifiant ou nom)'),
            'items'     => ['type' => 'array', 'description' => 'Seulement ces matériels', 'items' => self::obj([
                'serial' => self::str('Numéro de série'), 'otherserial' => self::str('Numéro d\'inventaire'),
                'name' => self::str('Nom exact'), 'id' => self::int('Identifiant'), 'itemtype' => self::str('Type'),
            ])],
        ], ['order']);
    }

    public function call(array $args, Context $ctx): mixed
    {
        global $DB;
        $order = OrderPlugin::findOrder($args['order'] ?? '');
        $spec = OrderPlugin::warrantySpec($args) ?? throw new ToolException('Indique au moins la durée (warranty_months), le début (warranty_start) ou les informations (warranty_info).');
        OrderPlugin::assertWarrantyRight();
        $where = ['plugin_order_orders_id' => $order->getID(), 'items_id' => ['>', 0], 'NOT' => ['itemtype' => OrderPlugin::LINK_UNSUPPORTED]];
        if (!empty($args['reference'])) {
            $where['plugin_order_references_id'] = OrderPlugin::pick('PluginOrderReference', $args['reference'], 'Référence');
        }
        $lines = iterator_to_array($DB->request(['FROM' => 'glpi_plugin_order_orders_items', 'WHERE' => $where, 'ORDER' => 'id']), false);
        if (!empty($args['items'])) {
            $wanted = [];
            foreach ((array) $args['items'] as $spec_item) {
                $item = OrderPlugin::findAsset((array) $spec_item, array_values(array_unique(array_column($lines, 'itemtype'))) ?: ['Computer']);
                $wanted[$item->getType() . ':' . $item->getID()] = true;
            }
            $lines = array_values(array_filter($lines, fn($l) => isset($wanted[$l['itemtype'] . ':' . $l['items_id']])));
            if (count($lines) < count($wanted)) {
                throw new ToolException('Un des matériels indiqués n\'est pas lié à la commande « ' . $order->getName() . ' » (glpi_order_link_items pour le rattacher).');
            }
        }
        if ($lines === []) {
            throw new ToolException('Aucun matériel lié à la commande « ' . $order->getName() . ' »' . (!empty($args['reference']) ? ' pour cette référence' : '') . '.');
        }
        $items = [];
        $warnings = [];
        foreach ($lines as $l) {
            $date = OrderPlugin::warrantyDate($spec, $order, $l);
            if ($spec['start'] !== null && $date === null) {
                $warnings[] = OrderPlugin::assetName((string) $l['itemtype'], (int) $l['items_id']) . ' : pas de date « ' . $spec['start'] . ' » (unité non facturée ou non reçue), date de début inchangée.';
            }
            $items[] = ['itemtype' => $l['itemtype'], 'items_id' => (int) $l['items_id'], 'date' => $date] + $spec;
        }
        $op = ['op' => OrderPlugin::OP, 'action' => 'warranty', 'itemtype' => 'PluginOrderOrder', 'id' => $order->getID(), 'items' => $items];
        $out = PendingActions::propose($ctx, $this->name(), sprintf(__('Warranty of %1$d item(s) from order « %2$s »', 'glpimcp'), count($items), $order->getName()), [$op]);
        array_push($out['avertissements'], ...$warnings);
        return $out;
    }
}
