<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpimcp\Tools;

use Dropdown;
use GlpiPlugin\Glpimcp\Integrations\OrderPlugin;
use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Mcp\Items;
use GlpiPlugin\Glpimcp\Mcp\Tool;

class OrderGet extends Tool
{
    public function name(): string
    {
        return 'glpi_order_get';
    }

    public function title(): string
    {
        return __('Order details', 'glpimcp');
    }

    public function isAvailable(Context $ctx): bool
    {
        return OrderPlugin::canView();
    }

    public function description(): string
    {
        return "Détail d'une commande du plugin Gestion des commandes : en-tête (fournisseur, contact, budget, lieu, dates, TVA, "
            . "paiement), lignes regroupées par référence (quantité, reçues, prix HT, remise, TVA, totaux, matériel généré, factures), "
            . "totaux avec port et remise globale, état du budget, factures, derniers changements d'état, et les actions "
            . "que l'utilisateur peut faire maintenant (modifier, valider, réceptionner, facturer…).";
    }

    public function inputSchema(): array
    {
        return self::obj(['order' => self::str('Commande : identifiant ou numéro de commande')], ['order']);
    }

    public function call(array $args, Context $ctx): mixed
    {
        global $DB;
        $order = OrderPlugin::findOrder($args['order'] ?? '');
        $f = $order->fields;
        $id = $order->getID();
        $out = OrderPlugin::summary($f);
        $out['en_tête'] = array_filter([
            'contact'            => (int) $f['contacts_id'] ? Dropdown::getDropdownName('glpi_contacts', (int) $f['contacts_id']) : null,
            'lieu_de_livraison'  => (int) $f['locations_id'] ? Dropdown::getDropdownName('glpi_locations', (int) $f['locations_id']) : null,
            'type'               => (int) $f['plugin_order_ordertypes_id'] ? Dropdown::getDropdownName('glpi_plugin_order_ordertypes', (int) $f['plugin_order_ordertypes_id']) : null,
            'TVA'                => (int) $f['plugin_order_ordertaxes_id'] ? Dropdown::getDropdownName('glpi_plugin_order_ordertaxes', (int) $f['plugin_order_ordertaxes_id']) . ' %' : null,
            'paiement'           => (int) $f['plugin_order_orderpayments_id'] ? Dropdown::getDropdownName('glpi_plugin_order_orderpayments', (int) $f['plugin_order_orderpayments_id']) : null,
            'imputation'         => (int) $f['plugin_order_accountsections_id'] ? Dropdown::getDropdownName('glpi_plugin_order_accountsections', (int) $f['plugin_order_accountsections_id']) : null,
            'responsable_technique' => (int) $f['users_id_tech'] ? getUserName((int) $f['users_id_tech']) : null,
            'groupe_technique'   => (int) $f['groups_id'] ? Dropdown::getDropdownName('glpi_groups', (int) $f['groups_id']) : null,
            'destinataire'       => (int) $f['users_id_delivery'] ? getUserName((int) $f['users_id_delivery']) : null,
            'groupe_destinataire' => (int) $f['groups_id_delivery'] ? Dropdown::getDropdownName('glpi_groups', (int) $f['groups_id_delivery']) : null,
            'créée_par'          => (int) $f['users_id'] ? getUserName((int) $f['users_id']) : null,
            'commentaire'        => OrderPlugin::untrusted($f['comment']),
        ], fn($v) => $v !== null);
        $out['lignes'] = OrderPlugin::lines($id);
        $out['totaux'] = OrderPlugin::totals($order);
        if ((int) $f['budgets_id']) {
            $budget = new \Budget();
            if ($budget->getFromDB((int) $f['budgets_id'])) {
                $status = $order->isOverBudget($id);
                $out['budget_détail'] = [
                    'nom' => $budget->getName(), 'montant' => (float) $budget->fields['value'],
                    'période' => trim(($budget->fields['begin_date'] ?? '') . ' → ' . ($budget->fields['end_date'] ?? ''), ' →'),
                    'situation' => match ((int) $status) {
                        \PluginOrderOrder::ORDER_IS_OVER_BUDGET  => 'dépassé',
                        \PluginOrderOrder::ORDER_IS_EQUAL_BUDGET => 'atteint',
                        default                                  => 'dans le budget',
                    },
                ];
            }
        }
        $bills = [];
        if (\Session::haveRight('plugin_order_bill', READ)) {
            foreach ($DB->request(['FROM' => 'glpi_plugin_order_bills', 'WHERE' => ['plugin_order_orders_id' => $id]]) as $b) {
                $bill = new \PluginOrderBill();
                $bill->getFromResultSet($b);
                $bills[] = ['id' => (int) $b['id'], 'numéro' => $b['number'], 'nom' => $b['name'], 'date' => $b['billdate'], 'montant' => (float) $b['value'],
                    'état' => \PluginOrderBillState::getState((int) $b['plugin_order_billstates_id']), 'url' => Items::url($bill)];
            }
        }
        $out['factures'] = $bills;
        $history = [];
        foreach ($DB->request(['FROM' => 'glpi_logs', 'WHERE' => ['itemtype' => 'PluginOrderOrder', 'items_id' => $id], 'ORDER' => 'id DESC', 'LIMIT' => 15]) as $l) {
            $history[] = ['date' => $l['date_mod'], 'par' => $l['user_name'], 'changement' => OrderPlugin::untrusted(trim($l['old_value'] . ' → ' . $l['new_value'], ' →'), 300)];
        }
        $out['historique_récent'] = $history;
        $out['actions_possibles'] = OrderPlugin::nextActions($order);
        $out['validation_requise'] = (bool) OrderPlugin::config()->useValidation();
        return $out;
    }
}
