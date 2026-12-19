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

class OrderBill extends Tool
{
    public function name(): string
    {
        return 'glpi_order_bill';
    }

    public function title(): string
    {
        return __('Record an order bill', 'glpimcp');
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function isAvailable(Context $ctx): bool
    {
        return OrderPlugin::canBill() && !$ctx->isHelpdeskInterface();
    }

    public function description(): string
    {
        return "Enregistre une facture fournisseur sur une commande validée ou livrée (plugin Gestion des commandes) : numéro, date, "
            . "montant (défaut : TTC des unités facturées), état (en cours de paiement ou payée), type, et les unités qu'elle couvre "
            . "(défaut : toutes). Quand toutes les unités sont payées, la commande passe à « payée » (règle du plugin). Selon la "
            . "configuration, le numéro de facture est reporté dans les informations financières du matériel. Aperçu puis confirmation.";
    }

    public function inputSchema(): array
    {
        return self::obj([
            'order'    => self::str('Commande : identifiant ou numéro'),
            'number'   => self::str('Numéro de la facture'),
            'name'     => self::str('Nom (défaut : le numéro)'),
            'billdate' => self::str('Date de la facture (AAAA-MM-JJ, défaut aujourd\'hui)'),
            'value'    => ['type' => 'number', 'description' => 'Montant de la facture (défaut : TTC des unités facturées)'],
            'paid'     => self::bool('Facture déjà payée (défaut : en cours de paiement)'),
            'bill_type' => self::str('Type de facture (identifiant ou nom), si utilisé'),
            'comment'  => self::str('Commentaire'),
            'lines'    => ['type' => 'array', 'description' => 'Unités couvertes par la facture (absent : toutes les unités de la commande)', 'items' => self::obj([
                'reference' => self::str('Référence : identifiant ou nom exact'),
                'quantity'  => self::int('Nombre d\'unités (défaut : toutes)'),
            ], ['reference'])],
        ], ['order', 'number']);
    }

    public function call(array $args, Context $ctx): mixed
    {
        global $DB;
        $order = OrderPlugin::findOrder($args['order'] ?? '', UPDATE);
        $id = $order->getID();
        $number = trim((string) ($args['number'] ?? ''));
        if ($number === '') {
            throw new ToolException('Numéro de facture obligatoire.');
        }
        if (!empty($args['lines'])) {
            $details = [];
            foreach ([\PluginOrderOrder::ORDER_DEVICE_DELIVRED, \PluginOrderOrder::ORDER_DEVICE_NOT_DELIVRED] as $state) {
                // Unités reçues d'abord, puis attendues
                try {
                    $details = OrderPlugin::selectDetails($id, (array) $args['lines'], $state, 'facturer');
                    break;
                } catch (ToolException $e) {
                    if ($state === \PluginOrderOrder::ORDER_DEVICE_NOT_DELIVRED) {
                        throw $e;
                    }
                }
            }
        } else {
            $details = array_map(fn($r) => (int) $r['id'], iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_plugin_order_orders_items',
                'WHERE' => ['plugin_order_orders_id' => $id], 'ORDER' => 'id']), false));
        }
        if ($details === []) {
            throw new ToolException('La commande n\'a aucune ligne à facturer.');
        }
        $value = isset($args['value']) ? round((float) $args['value'], 2)
            : round((float) $DB->request(['SELECT' => ['SUM' => 'price_ati AS s'], 'FROM' => 'glpi_plugin_order_orders_items', 'WHERE' => ['id' => $details]])->current()['s'], 2);
        $input = [
            'number' => $number, 'name' => trim((string) ($args['name'] ?? '')) ?: $number,
            'billdate' => (OrderPlugin::date((string) ($args['billdate'] ?? ''), 'billdate') ?? date('Y-m-d')) . ' 00:00:00',
            'value' => $value, 'plugin_order_billstates_id' => !empty($args['paid']) ? \PluginOrderBillState::PAID : \PluginOrderBillState::NOTPAID,
            'plugin_order_billtypes_id' => !empty($args['bill_type']) ? OrderPlugin::pick('PluginOrderBillType', $args['bill_type'], 'Type de facture') : 0,
            'comment' => (string) ($args['comment'] ?? ''),
        ];
        $op = ['op' => OrderPlugin::OP, 'action' => 'bill', 'itemtype' => 'PluginOrderOrder', 'id' => $id, 'details' => $details, 'input' => $input];
        return PendingActions::propose($ctx, $this->name(), sprintf(__('Bill %1$s for order « %2$s »', 'glpimcp'), $number, $order->getName()), [$op]);
    }
}
