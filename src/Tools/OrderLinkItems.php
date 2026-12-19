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

class OrderLinkItems extends Tool
{
    public function name(): string
    {
        return 'glpi_order_link_items';
    }

    public function title(): string
    {
        return __('Link existing items to an order', 'glpimcp');
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function isAvailable(Context $ctx): bool
    {
        return OrderPlugin::canUpdate() && !$ctx->isHelpdeskInterface();
    }

    public function description(): string
    {
        return "Rattache du matériel qui existe déjà dans GLPI (ex. PC remonté par l'agent d'inventaire avant la réception) aux unités "
            . "d'une commande du plugin Gestion des commandes, au lieu d'en créer un doublon. Le matériel est désigné par numéro de série, "
            . "numéro d'inventaire, nom exact ou identifiant ; l'unité libre du même type (et de la référence si précisée) est choisie. "
            . "Le plugin reporte alors dans ses informations financières le numéro de commande, le fournisseur, le budget, la valeur et "
            . "les dates : l'aperçu montre ce qui change. Avec receive: true, les unités pas encore reçues sont réceptionnées en même temps. Le plugin vide la date de début de garantie : "
            . "la renseigner dans la même action (warranty_start, warranty_months). "
            . "Licences, consommables et contrats se rattachent depuis GLPI. Aperçu puis confirmation.";
    }

    public function inputSchema(): array
    {
        return self::obj([
            'order' => self::str('Commande : identifiant ou numéro'),
            'items' => ['type' => 'array', 'description' => 'Matériels à rattacher, un par unité commandée', 'items' => self::obj([
                'serial'      => self::str('Numéro de série'),
                'otherserial' => self::str('Numéro d\'inventaire'),
                'name'        => self::str('Nom exact'),
                'id'          => self::int('Identifiant GLPI'),
                'itemtype'    => self::str('Type (Computer, Monitor…), si ambigu'),
                'reference'   => self::str('Référence de la commande à utiliser (identifiant ou nom), si plusieurs références du même type'),
            ])],
            'receive'         => self::bool('Réceptionner en même temps les unités pas encore reçues'),
            'delivery_date'   => self::str('Date de livraison si réception (AAAA-MM-JJ, défaut aujourd\'hui)'),
            'delivery_number' => self::str('Numéro du bon de livraison si réception'),
        ] + OrderSetWarranty::warrantySchema(), ['order', 'items']);
    }

    public function call(array $args, Context $ctx): mixed
    {
        global $DB;
        $order = OrderPlugin::findOrder($args['order'] ?? '', UPDATE);
        $id = $order->getID();
        $receive = !empty($args['receive']);
        $free = iterator_to_array($DB->request(['FROM' => 'glpi_plugin_order_orders_items', 'WHERE' => ['plugin_order_orders_id' => $id, 'items_id' => 0],
            'ORDER' => ['states_id DESC', 'id ASC']]), false);
        $types = array_values(array_diff(array_unique(array_column($free, 'itemtype')), OrderPlugin::LINK_UNSUPPORTED));
        if ($types === []) {
            throw new ToolException('La commande « ' . $order->getName() . ' » n\'a plus d\'unité libre à laquelle rattacher du matériel.');
        }
        $pairs = [];
        $used = [];
        foreach ((array) ($args['items'] ?? []) as $i => $spec) {
            $n = $i + 1;
            if (!is_array($spec) || !array_filter(array_intersect_key($spec, array_flip(['serial', 'otherserial', 'name', 'id'])))) {
                throw new ToolException("Matériel {$n} : indique un numéro de série, un numéro d'inventaire, un nom ou un identifiant.");
            }
            $item = OrderPlugin::findAsset($spec, $types);
            $ref = !empty($spec['reference']) ? OrderPlugin::pick('PluginOrderReference', $spec['reference'], 'Référence') : 0;
            $detail = null;
            foreach ($free as $d) {
                if ($d['itemtype'] === $item->getType() && !isset($used[(int) $d['id']]) && (!$ref || (int) $d['plugin_order_references_id'] === $ref)
                    && ((int) $d['states_id'] === \PluginOrderOrder::ORDER_DEVICE_DELIVRED || $receive)) {
                    $detail = (int) $d['id'];
                    break;
                }
            }
            if ($detail === null) {
                $waiting = count(array_filter($free, fn($d) => $d['itemtype'] === $item->getType() && (int) $d['states_id'] !== \PluginOrderOrder::ORDER_DEVICE_DELIVRED));
                throw new ToolException("Matériel {$n} (« " . $item->getName() . ' ») : aucune unité ' . OrderPlugin::itemtypeLabel($item->getType())
                    . ' reçue et libre' . ($ref ? ' pour cette référence' : '') . ' dans la commande.'
                    . ($waiting && !$receive ? " {$waiting} unité(s) pas encore reçue(s) : ajoute receive: true." : ''));
            }
            $used[$detail] = true;
            $pairs[] = ['detail' => $detail, 'itemtype' => $item->getType(), 'items_id' => $item->getID()];
        }
        $date = OrderPlugin::date((string) ($args['delivery_date'] ?? ''), 'delivery_date') ?? date('Y-m-d');
        if ($date > date('Y-m-d')) {
            throw new ToolException('La date de livraison ne peut pas être dans le futur.');
        }
        $op = ['op' => OrderPlugin::OP, 'action' => 'link', 'itemtype' => 'PluginOrderOrder', 'id' => $id, 'pairs' => $pairs, 'receive' => $receive,
            'delivery_date' => $date, 'delivery_number' => trim((string) ($args['delivery_number'] ?? ''))];
        if ($w = OrderPlugin::warrantySpec($args)) {
            OrderPlugin::assertWarrantyRight();
            $op['warranty'] = $w;
        }
        return PendingActions::propose($ctx, $this->name(), sprintf(__('Link %1$d item(s) to order « %2$s »', 'glpimcp'), count($pairs), $order->getName()), [$op]);
    }
}
