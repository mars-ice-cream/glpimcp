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

class OrderReceive extends Tool
{
    public function name(): string
    {
        return 'glpi_order_receive';
    }

    public function title(): string
    {
        return __('Record an order delivery', 'glpimcp');
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function isAvailable(Context $ctx): bool
    {
        return OrderPlugin::canDeliver() && !$ctx->isHelpdeskInterface();
    }

    public function description(): string
    {
        return "Enregistre la réception de tout ou partie d'une commande validée (plugin Gestion des commandes) : unités reçues par "
            . "référence, date, numéro de bon de livraison, état de livraison. Selon la configuration du plugin, le matériel est créé "
            . "automatiquement (gabarit de la référence, informations financières de la commande), ou à la demande (generate_assets). "
            . "Garantie du matériel créé dans la même action (warranty_months, warranty_start : livraison, facture, commande ou date). "
            . "L'état de la commande passe à « en cours de livraison » ou « livrée ». Si le matériel existe déjà dans GLPI (remonté par "
            . "l'inventaire), ne pas le générer : utiliser glpi_order_link_items pour le rattacher. Aperçu puis confirmation.";
    }

    public function inputSchema(): array
    {
        return self::obj([
            'order'           => self::str('Commande : identifiant ou numéro'),
            'lines'           => ['type' => 'array', 'description' => 'Unités reçues par référence (absent : tout ce qui reste à recevoir)', 'items' => self::obj([
                'reference' => self::str('Référence : identifiant ou nom exact'),
                'quantity'  => self::int('Nombre d\'unités reçues (défaut : toutes celles attendues)'),
                'price'     => ['type' => 'number', 'description' => 'Prix unitaire HT, si la référence apparaît à plusieurs prix'],
            ], ['reference'])],
            'delivery_date'   => self::str('Date de livraison (AAAA-MM-JJ, défaut aujourd\'hui)'),
            'delivery_number' => self::str('Numéro du bon de livraison'),
            'delivery_state'  => self::str('État de livraison (identifiant ou nom, ex. « Livré », « Incomplet »), si utilisé'),
            'generate_assets' => self::bool('Créer le matériel à la réception, quand la configuration du plugin laisse le choix'),
        ] + OrderSetWarranty::warrantySchema(), ['order']);
    }

    public function call(array $args, Context $ctx): mixed
    {
        global $DB;
        $order = OrderPlugin::findOrder($args['order'] ?? '', UPDATE);
        $id = $order->getID();
        if (!empty($args['lines'])) {
            $details = OrderPlugin::selectDetails($id, (array) $args['lines'], \PluginOrderOrder::ORDER_DEVICE_NOT_DELIVRED, 'réceptionner');
        } else {
            $details = array_map(fn($r) => (int) $r['id'], iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_plugin_order_orders_items',
                'WHERE' => ['plugin_order_orders_id' => $id, 'states_id' => \PluginOrderOrder::ORDER_DEVICE_NOT_DELIVRED], 'ORDER' => 'id']), false));
            if ($details === []) {
                throw new ToolException('Toutes les unités de la commande « ' . $order->getName() . ' » sont déjà reçues.');
            }
        }
        $date = OrderPlugin::date((string) ($args['delivery_date'] ?? ''), 'delivery_date') ?? date('Y-m-d');
        if ($date > date('Y-m-d')) {
            throw new ToolException('La date de livraison ne peut pas être dans le futur.');
        }
        $op = ['op' => OrderPlugin::OP, 'action' => 'receive', 'itemtype' => 'PluginOrderOrder', 'id' => $id, 'details' => $details,
            'delivery_date' => $date, 'delivery_number' => trim((string) ($args['delivery_number'] ?? '')),
            'delivery_state' => !empty($args['delivery_state']) ? OrderPlugin::pick('PluginOrderDeliveryState', $args['delivery_state'], 'État de livraison') : 0,
            'generate_assets' => !empty($args['generate_assets'])];
        if ($w = OrderPlugin::warrantySpec($args)) {
            OrderPlugin::assertWarrantyRight();
            $op['warranty'] = $w;
        }
        return PendingActions::propose($ctx, $this->name(), sprintf(__('Delivery of %1$d unit(s) of order « %2$s »', 'glpimcp'), count($details), $order->getName()), [$op]);
    }
}
