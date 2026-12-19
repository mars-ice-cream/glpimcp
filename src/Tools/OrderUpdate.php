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

class OrderUpdate extends Tool
{
    public function name(): string
    {
        return 'glpi_order_update';
    }

    public function title(): string
    {
        return __('Update an order', 'glpimcp');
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
        return "Modifie une commande en brouillon ou en attente de validation (règle du plugin) : champs de l'en-tête, ajout de "
            . "lignes, retrait d'unités non reçues (par référence et quantité). Une commande validée doit d'abord être rouverte "
            . "(glpi_order_workflow, « modifier_validée »), si le profil le permet. Ne change jamais l'état : utiliser glpi_order_workflow. "
            . "Aperçu puis confirmation.";
    }

    public function inputSchema(): array
    {
        $header = OrderCreate::headerSchema();
        unset($header['num_order']);
        $header['num_order'] = self::str('Nouveau numéro de commande');
        return self::obj(['order' => self::str('Commande : identifiant ou numéro')] + $header + [
            'add_lines'    => ['type' => 'array', 'description' => 'Lignes à ajouter', 'items' => OrderCreate::lineSchema()],
            'remove_lines' => ['type' => 'array', 'description' => 'Unités à retirer (non reçues)', 'items' => self::obj([
                'reference' => self::str('Référence : identifiant ou nom exact'),
                'quantity'  => self::int('Nombre d\'unités à retirer (défaut : toutes celles non reçues)'),
                'price'     => ['type' => 'number', 'description' => 'Prix unitaire HT, si la référence apparaît à plusieurs prix'],
            ], ['reference'])],
        ], ['order']);
    }

    public function call(array $args, Context $ctx): mixed
    {
        $order = OrderPlugin::findOrder($args['order'] ?? '', UPDATE);
        $id = $order->getID();
        $warnings = [];
        $input = OrderPlugin::headerInput(array_diff_key($args, array_flip(['order', 'add_lines', 'remove_lines'])), $warnings);
        $ops = [];
        if ($input !== []) {
            $ops[] = ['op' => OrderPlugin::OP, 'action' => 'update', 'itemtype' => 'PluginOrderOrder', 'id' => $id, 'input' => $input];
        }
        if (!empty($args['remove_lines'])) {
            $ops[] = ['op' => OrderPlugin::OP, 'action' => 'lines_remove', 'itemtype' => 'PluginOrderOrder', 'id' => $id,
                'details' => OrderPlugin::selectDetails($id, (array) $args['remove_lines'], \PluginOrderOrder::ORDER_DEVICE_NOT_DELIVRED, 'retirer')];
        }
        if (!empty($args['add_lines'])) {
            $supplier = (int) ($input['suppliers_id'] ?? $order->fields['suppliers_id']);
            $tax = (int) ($input['plugin_order_ordertaxes_id'] ?? $order->fields['plugin_order_ordertaxes_id']);
            $ops[] = ['op' => OrderPlugin::OP, 'action' => 'lines_add', 'itemtype' => 'PluginOrderOrder', 'id' => $id,
                'lines' => OrderPlugin::linesInput((array) $args['add_lines'], $supplier, $tax, $warnings)];
        }
        if ($ops === []) {
            throw new ToolException('Rien à modifier : indique des champs d\'en-tête, add_lines ou remove_lines.');
        }
        $out = PendingActions::propose($ctx, $this->name(), sprintf(__('Update of order « %s »', 'glpimcp'), $order->getName()), $ops);
        array_push($out['avertissements'], ...$warnings);
        return $out;
    }
}
