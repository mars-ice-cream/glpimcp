<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpimcp\Tools;

use GlpiPlugin\Glpimcp\Integrations\OrderPlugin;
use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Mcp\Tool;

class OrderFollowup extends Tool
{
    public function name(): string
    {
        return 'glpi_order_followup';
    }

    public function title(): string
    {
        return __('Orders to follow up', 'glpimcp');
    }

    public function isAvailable(Context $ctx): bool
    {
        return OrderPlugin::canView();
    }

    public function description(): string
    {
        return "Tableau de suivi des commandes (plugin Gestion des commandes) dans les entités visibles : en attente de validation, "
            . "validées non livrées, livraisons partielles, en retard (date de livraison prévue dépassée), livrées mais pas encore "
            . "payées. Pour chaque groupe : nombre, montant TTC et les commandes les plus anciennes. Côté matériel issu des commandes : "
            . "garanties qui expirent bientôt et matériel reçu sans garantie renseignée (à compléter avec glpi_order_set_warranty).";
    }

    public function inputSchema(): array
    {
        return self::obj([
            'per_group' => self::int('Commandes ou matériels listés par groupe (défaut 10, max 50)'),
            'warranty_days' => self::int('Horizon des garanties qui expirent, en jours (défaut 90)'),
        ]);
    }

    public function call(array $args, Context $ctx): mixed
    {
        global $DB;
        $t = 'glpi_plugin_order_orders';
        $base = ['is_template' => 0, 'is_deleted' => 0] + getEntitiesRestrictCriteria($t, '', '', true);
        $per = min(50, max(1, (int) ($args['per_group'] ?? 10)));
        $today = date('Y-m-d');
        $groups = [
            'en_attente_de_validation' => [['plugin_order_orderstates_id' => OrderPlugin::stateId('en_attente_validation')], 'order_date'],
            'validées_non_livrées'     => [['plugin_order_orderstates_id' => OrderPlugin::stateId('validée')], 'duedate'],
            'livraisons_partielles'    => [['plugin_order_orderstates_id' => OrderPlugin::stateId('en_cours_de_livraison')], 'duedate'],
            'en_retard'                => [[
                'plugin_order_orderstates_id' => [OrderPlugin::stateId('validée'), OrderPlugin::stateId('en_cours_de_livraison')],
                'OR' => ['is_late' => 1, ['AND' => [['NOT' => ['duedate' => null]], ['duedate' => ['<', $today]]]]],
            ], 'duedate'],
            'livrées_non_payées'       => [['plugin_order_orderstates_id' => OrderPlugin::stateId('livrée'), 'plugin_order_billstates_id' => \PluginOrderBillState::NOTPAID], 'deliverydate'],
        ];
        $out = [];
        foreach ($groups as $name => [$where, $order_by]) {
            $rows = iterator_to_array($DB->request(['FROM' => $t, 'WHERE' => $base + $where, 'ORDER' => [$order_by . ' ASC', 'id ASC']]), false);
            $summaries = array_map([OrderPlugin::class, 'summary'], $rows);
            $out[$name] = [
                'nombre'    => count($rows),
                'total_TTC' => round(array_sum(array_column($summaries, 'total_TTC')), 2),
                'commandes' => array_slice($summaries, 0, $per),
            ];
        }
        $out += $this->warranties($base, $per, max(1, min(730, (int) ($args['warranty_days'] ?? 90))));
        $out['validation_requise'] = (bool) OrderPlugin::config()->useValidation();
        $out['note'] = '« En retard » : date de livraison prévue dépassée ou marquée en retard par la tâche automatique du plugin.';
        return $out;
    }

    /** Garanties du matériel lié aux commandes visibles : qui expirent dans l'horizon, ou non renseignées */
    private function warranties(array $base, int $per, int $days): array
    {
        global $DB, $CFG_GLPI;
        $o = 'glpi_plugin_order_orders';
        $where = ['oi.items_id' => ['>', 0], 'oi.itemtype' => array_values(array_diff((array) $CFG_GLPI['infocom_types'], OrderPlugin::LINK_UNSUPPORTED))];
        foreach ($base as $k => $v) {
            $where[is_string($k) && !str_contains($k, '.') && $k !== 'OR' && $k !== 'AND' ? "$o.$k" : $k] = $v;
        }
        $rows = $DB->request([
            'SELECT' => ['oi.itemtype', 'oi.items_id', 'oi.delivery_date', "$o.id AS orders_id", "$o.num_order", 'ic.warranty_date', 'ic.warranty_duration'],
            'FROM' => 'glpi_plugin_order_orders_items AS oi',
            'INNER JOIN' => [$o => ['ON' => ['oi' => 'plugin_order_orders_id', $o => 'id']]],
            'LEFT JOIN' => ['glpi_infocoms AS ic' => ['ON' => ['oi' => 'items_id', 'ic' => 'items_id', ['AND' => ['ic.itemtype' => new \Glpi\DBAL\QueryExpression($DB->quoteName('oi.itemtype'))]]]]],
            'WHERE' => $where,
            'ORDER' => 'oi.id',
            'LIMIT' => 5000,
        ]);
        $today = date('Y-m-d');
        $limit = date('Y-m-d', strtotime("+{$days} days"));
        $expiring = [];
        $missing = [];
        foreach ($rows as $r) {
            $type = (string) $r['itemtype'];
            if (!class_exists($type)) {
                continue;
            }
            $item = new $type();
            if (!$item->getFromDB((int) $r['items_id']) || !empty($item->fields['is_deleted']) || !$item->canViewItem()) {
                continue;
            }
            $line = ['matériel' => OrderPlugin::itemtypeLabel($type) . ' « ' . $item->getName() . ' » #' . $item->getID(), 'itemtype' => $type, 'id' => $item->getID(),
                'commande' => $r['num_order'], 'orders_id' => (int) $r['orders_id']];
            $months = (int) $r['warranty_duration'];
            if (empty($r['warranty_date']) || $months === 0) {
                $missing[] = $line + ['reçu_le' => $r['delivery_date']];
            } elseif ($months > 0) {
                $end = date('Y-m-d', strtotime($r['warranty_date'] . " +{$months} months"));
                if ($end >= $today && $end <= $limit) {
                    $expiring[] = $line + ['fin_de_garantie' => $end];
                }
            }
        }
        usort($expiring, fn($a, $b) => strcmp($a['fin_de_garantie'], $b['fin_de_garantie']));
        return [
            'garanties_qui_expirent' => ['horizon_jours' => $days, 'nombre' => count($expiring), 'matériels' => array_slice($expiring, 0, $per)],
            'reçu_sans_garantie'     => ['nombre' => count($missing), 'matériels' => array_slice($missing, 0, $per),
                'note' => 'date de début ou durée de garantie vide : glpi_order_set_warranty pour compléter'],
        ];
    }
}
