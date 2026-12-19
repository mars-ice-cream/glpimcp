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

class OrderCreate extends Tool
{
    public function name(): string
    {
        return 'glpi_order_create';
    }

    public function title(): string
    {
        return __('Prepare an order', 'glpimcp');
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function isAvailable(Context $ctx): bool
    {
        return OrderPlugin::canCreate() && !$ctx->isHelpdeskInterface();
    }

    /** Schéma d'une ligne, partagé avec glpi_order_update */
    public static function lineSchema(): array
    {
        return self::obj([
            'reference'       => self::str('Référence du catalogue : identifiant ou nom exact (glpi_order_references)'),
            'quantity'        => self::int('Quantité (défaut 1)'),
            'price'           => self::anyNumber('Prix unitaire HT (défaut : prix de la référence chez le fournisseur de la commande)'),
            'discount'        => self::anyNumber('Remise en % (0 à 100)'),
            'tax'             => self::str('TVA : identifiant ou taux tel qu\'il est nommé dans le plugin (« 20 », « 5.5 »…), défaut : TVA de la commande'),
            'analytic_nature' => self::str('Nature analytique (identifiant ou nom), si le plugin l\'utilise'),
        ], ['reference']);
    }

    public static function headerSchema(): array
    {
        return [
            'num_order'       => self::str('Numéro de commande (obligatoire dans le plugin)'),
            'name'            => self::str('Nom (défaut : le numéro)'),
            'supplier'        => self::str('Fournisseur : identifiant ou nom exact'),
            'contact'         => self::str('Contact chez le fournisseur : identifiant ou nom'),
            'budget'          => self::str('Budget GLPI : identifiant ou nom exact'),
            'location'        => self::str('Lieu de livraison : identifiant ou nom'),
            'order_date'      => self::str('Date de commande (AAAA-MM-JJ, défaut aujourd\'hui)'),
            'duedate'         => self::str('Date de livraison prévue (AAAA-MM-JJ)'),
            'tax'             => self::str('TVA par défaut des lignes et du port : identifiant ou taux nommé (« 20 »…)'),
            'payment'         => self::str('Conditions de paiement (identifiant ou nom)'),
            'order_type'      => self::str('Type de commande (identifiant ou nom)'),
            'account_section' => self::str('Imputation budgétaire (identifiant ou nom), si le plugin l\'exige'),
            'port_price'      => self::anyNumber('Frais de port HT'),
            'global_discount' => self::anyNumber('Remise globale en %'),
            'comment'         => self::str('Commentaire'),
            'users_id_tech'   => self::int('Responsable technique (utilisateur)'),
            'groups_id_tech'  => self::int('Groupe technique'),
            'users_id_delivery'  => self::int('Destinataire de la livraison (utilisateur)'),
            'groups_id_delivery' => self::int('Groupe destinataire'),
        ];
    }

    protected static function anyNumber(string $description): array
    {
        return ['type' => 'number', 'description' => $description];
    }

    public function description(): string
    {
        return "Prépare une nouvelle commande du plugin Gestion des commandes, en brouillon : en-tête (numéro, fournisseur, budget, "
            . "lieu, dates, TVA, paiement…) et lignes (référence du catalogue, quantité, prix HT, remise). Le prix par défaut "
            . "est celui de la référence chez le fournisseur. Avant d'appeler, consulte le catalogue (glpi_order_references) et "
            . "demande ce qui manque (fournisseur, quantités, budget). La validation se demande ensuite avec glpi_order_workflow. "
            . "Aperçu avec les totaux puis confirmation.";
    }

    public function inputSchema(): array
    {
        return self::obj(self::headerSchema() + [
            'entities_id' => self::int('Entité (défaut : entité active)'),
            'is_recursive' => self::bool('Visible dans les sous-entités'),
            'lines' => ['type' => 'array', 'description' => 'Lignes de la commande', 'items' => self::lineSchema()],
        ], ['num_order', 'supplier']);
    }

    public function call(array $args, Context $ctx): mixed
    {
        $warnings = [];
        $input = OrderPlugin::headerInput($args, $warnings);
        if (empty($input['suppliers_id'])) {
            throw new ToolException('Fournisseur obligatoire (identifiant ou nom exact).');
        }
        $input['order_date'] ??= date('Y-m-d');
        $input['entities_id'] = isset($args['entities_id']) ? (int) $args['entities_id'] : (int) $_SESSION['glpiactive_entity'];
        if (isset($args['is_recursive'])) {
            $input['is_recursive'] = $args['is_recursive'] ? 1 : 0;
        }
        if (empty($input['plugin_order_ordertaxes_id'])) {
            $input['plugin_order_ordertaxes_id'] = (int) OrderPlugin::config()->getDefaultTaxes();
        }
        $lines = OrderPlugin::linesInput((array) ($args['lines'] ?? []), (int) $input['suppliers_id'], (int) $input['plugin_order_ordertaxes_id'], $warnings);
        if ($lines === []) {
            $warnings[] = 'Commande sans ligne : elle ne pourra être validée qu\'après ajout de lignes (glpi_order_update).';
        }
        $op = ['op' => OrderPlugin::OP, 'action' => 'create', 'itemtype' => 'PluginOrderOrder', 'ref' => 'commande', 'input' => $input, 'lines' => $lines];
        $out = PendingActions::propose($ctx, $this->name(), sprintf(__('Order « %s »', 'glpimcp'), $input['num_order']), [$op]);
        array_push($out['avertissements'], ...$warnings);
        return $out;
    }
}
