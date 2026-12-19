<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpimcp\Tools;

use GlpiPlugin\Glpimcp\Integrations\OrderPlugin;
use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Mcp\Tool;
use GlpiPlugin\Glpimcp\Mcp\ToolException;

class OrderList extends Tool
{
    public function name(): string
    {
        return 'glpi_order_list';
    }

    public function title(): string
    {
        return __('Search orders', 'glpimcp');
    }

    public function isAvailable(Context $ctx): bool
    {
        return OrderPlugin::canView();
    }

    public function description(): string
    {
        return "Cherche les commandes du plugin Gestion des commandes (menu Gestion > Commandes) dans les entités visibles : "
            . "par état, fournisseur, budget, période de commande, retard ou texte (numéro, nom). Renvoie pour chacune l'état, "
            . "le fournisseur, le budget, les dates, les unités reçues sur commandées, la facturation et les totaux HT/TTC.";
    }

    public function inputSchema(): array
    {
        return self::obj([
            'state'     => self::str('État', array_keys(OrderPlugin::STATES)),
            'supplier'  => self::str('Fournisseur (identifiant ou nom exact)'),
            'budget'    => self::str('Budget (identifiant ou nom exact)'),
            'q'         => self::str('Texte cherché dans le numéro ou le nom de la commande'),
            'date_from' => self::str('Commandées à partir du (AAAA-MM-JJ)'),
            'date_to'   => self::str('Commandées jusqu\'au (AAAA-MM-JJ)'),
            'late'      => self::bool('Seulement les commandes en retard de livraison'),
            'limit'     => self::int('Nombre maximum (défaut 50, max 200)'),
            'offset'    => self::int('Décalage pour la page suivante'),
        ]);
    }

    public function call(array $args, Context $ctx): mixed
    {
        global $DB;
        $t = 'glpi_plugin_order_orders';
        $where = ["$t.is_template" => 0, "$t.is_deleted" => 0] + getEntitiesRestrictCriteria($t, '', '', true);
        if (!empty($args['state'])) {
            if (!isset(OrderPlugin::STATES[$args['state']])) {
                throw new ToolException('État inconnu : ' . implode(', ', array_keys(OrderPlugin::STATES)) . '.');
            }
            $where["$t.plugin_order_orderstates_id"] = OrderPlugin::stateId((string) $args['state']);
        }
        if (!empty($args['supplier'])) {
            $where["$t.suppliers_id"] = OrderPlugin::pick(\Supplier::class, $args['supplier'], 'Fournisseur');
        }
        if (!empty($args['budget'])) {
            $where["$t.budgets_id"] = OrderPlugin::pick(\Budget::class, $args['budget'], 'Budget');
        }
        if (!empty($args['q'])) {
            $q = '%' . trim((string) $args['q']) . '%';
            $where[] = ['OR' => ["$t.num_order" => ['LIKE', $q], "$t.name" => ['LIKE', $q]]];
        }
        if (!empty($args['date_from'])) {
            $where[] = ["$t.order_date" => ['>=', OrderPlugin::date((string) $args['date_from'], 'date_from')]];
        }
        if (!empty($args['date_to'])) {
            $where[] = ["$t.order_date" => ['<=', OrderPlugin::date((string) $args['date_to'], 'date_to')]];
        }
        if (!empty($args['late'])) {
            $where["$t.is_late"] = 1;
        }
        $limit = min(200, max(1, (int) ($args['limit'] ?? 50)));
        $offset = max(0, (int) ($args['offset'] ?? 0));
        $total = (int) $DB->request(['COUNT' => 'c', 'FROM' => $t, 'WHERE' => $where])->current()['c'];
        $rows = [];
        foreach ($DB->request(['FROM' => $t, 'WHERE' => $where, 'ORDER' => ["$t.order_date DESC", "$t.id DESC"], 'LIMIT' => $limit, 'START' => $offset]) as $f) {
            $rows[] = OrderPlugin::summary($f);
        }
        return [
            'total'     => $total,
            'affichées' => count($rows),
            'suite'     => $offset + count($rows) < $total ? ['offset' => $offset + count($rows)] : null,
            'commandes' => $rows,
        ];
    }
}
