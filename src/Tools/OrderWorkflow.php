<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpimcp\Tools;

use GlpiPlugin\Glpimcp\Integrations\OrderPlugin;
use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Mcp\PendingActions;
use GlpiPlugin\Glpimcp\Mcp\Tool;

class OrderWorkflow extends Tool
{
    public function name(): string
    {
        return 'glpi_order_workflow';
    }

    public function title(): string
    {
        return __('Change the state of an order', 'glpimcp');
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
        return "Fait avancer une commande dans son cycle de vie, avec les règles et les droits du plugin Gestion des commandes : "
            . "demander la validation, retirer la demande, valider, annuler, rouvrir une commande validée. Les transitions possibles "
            . "pour l'utilisateur sont données par glpi_order_get (actions_possibles). Valider est réservé aux profils qui ont le "
            . "droit « Validation de commande » quand le circuit de validation est activé. Les notifications du plugin partent comme "
            . "depuis l'interface. Aperçu puis confirmation.";
    }

    public function inputSchema(): array
    {
        return self::obj([
            'order'      => self::str('Commande : identifiant ou numéro'),
            'transition' => self::str('Transition', array_keys(OrderPlugin::TRANSITIONS)),
            'comment'    => self::str('Commentaire (historique de la commande et notification)'),
        ], ['order', 'transition']);
    }

    public function call(array $args, Context $ctx): mixed
    {
        $order = OrderPlugin::findOrder($args['order'] ?? '', UPDATE);
        $t = (string) ($args['transition'] ?? '');
        $op = ['op' => OrderPlugin::OP, 'action' => 'transition', 'itemtype' => 'PluginOrderOrder', 'id' => $order->getID(),
            'transition' => $t, 'comment' => (string) ($args['comment'] ?? '')];
        $label = OrderPlugin::TRANSITIONS[$t] ?? $t;
        return PendingActions::propose($ctx, $this->name(), sprintf(__('%1$s: order « %2$s »', 'glpimcp'), $label, $order->getName()), [$op],
            in_array($t, ['valider', 'annuler'], true) ? ['force_preview' => true] : []);
    }
}
