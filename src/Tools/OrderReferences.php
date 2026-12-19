<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpimcp\Tools;

use Dropdown;
use GlpiPlugin\Glpimcp\Integrations\OrderPlugin;
use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Mcp\Tool;
use Session;

class OrderReferences extends Tool
{
    public function name(): string
    {
        return 'glpi_order_references';
    }

    public function title(): string
    {
        return __('Order catalog references', 'glpimcp');
    }

    public function isAvailable(Context $ctx): bool
    {
        return OrderPlugin::active() && Session::haveRight('plugin_order_reference', READ);
    }

    public function description(): string
    {
        return "Catalogue des références du plugin Gestion des commandes (produits commandables) : nom, type de matériel, fabricant, "
            . "référence fabricant, modèle, et prix HT par fournisseur avec la référence fournisseur. À consulter avant "
            . "glpi_order_create : une ligne de commande se fait sur une référence, au prix du fournisseur de la commande.";
    }

    public function inputSchema(): array
    {
        return self::obj([
            'q'        => self::str('Texte cherché dans le nom ou la référence fabricant'),
            'supplier' => self::str('Seulement les références proposées par ce fournisseur (identifiant ou nom exact)'),
            'itemtype' => self::str('Type de matériel (Computer, Monitor, Printer, Phone, SoftwareLicense, PluginOrderOther…)'),
            'limit'    => self::int('Nombre maximum (défaut 50, max 200)'),
        ]);
    }

    public function call(array $args, Context $ctx): mixed
    {
        global $DB;
        $t = 'glpi_plugin_order_references';
        $where = ["$t.is_deleted" => 0, "$t.is_active" => 1] + getEntitiesRestrictCriteria($t, '', '', true);
        if (!empty($args['q'])) {
            $q = '%' . trim((string) $args['q']) . '%';
            $where[] = ['OR' => ["$t.name" => ['LIKE', $q], "$t.manufacturers_reference" => ['LIKE', $q]]];
        }
        if (!empty($args['itemtype'])) {
            $where["$t.itemtype"] = (string) $args['itemtype'];
        }
        $sid = !empty($args['supplier']) ? OrderPlugin::pick(\Supplier::class, $args['supplier'], 'Fournisseur') : 0;
        $criteria = ['SELECT' => ["$t.*"], 'DISTINCT' => true, 'FROM' => $t, 'WHERE' => $where, 'ORDER' => "$t.name", 'LIMIT' => min(200, max(1, (int) ($args['limit'] ?? 50)))];
        if ($sid) {
            $criteria['INNER JOIN'] = ['glpi_plugin_order_references_suppliers AS rs' => ['ON' => ['rs' => 'plugin_order_references_id', $t => 'id']]];
            $criteria['WHERE']['rs.suppliers_id'] = $sid;
        }
        $out = [];
        foreach ($DB->request($criteria) as $r) {
            $prices = [];
            foreach ($DB->request(['FROM' => 'glpi_plugin_order_references_suppliers', 'WHERE' => ['plugin_order_references_id' => (int) $r['id']]]) as $p) {
                $prices[] = ['fournisseur' => Dropdown::getDropdownName('glpi_suppliers', (int) $p['suppliers_id']), 'suppliers_id' => (int) $p['suppliers_id'],
                    'prix_HT' => round((float) $p['price_taxfree'], 2), 'référence_fournisseur' => $p['reference_code'] ?: null];
            }
            $type = (string) $r['itemtype'];
            $model_table = class_exists($type . 'Model') ? getTableForItemType($type . 'Model') : null;
            $out[] = array_filter([
                'id'          => (int) $r['id'],
                'nom'         => $r['name'],
                'type'        => OrderPlugin::itemtypeLabel($type),
                'itemtype'    => $type,
                'fabricant'   => (int) $r['manufacturers_id'] ? Dropdown::getDropdownName('glpi_manufacturers', (int) $r['manufacturers_id']) : null,
                'référence_fabricant' => $r['manufacturers_reference'] ?: null,
                'modèle'      => $model_table && (int) $r['models_id'] ? Dropdown::getDropdownName($model_table, (int) $r['models_id']) : null,
                'modèle_de_génération' => (int) $r['templates_id'] ? 'oui (gabarit #' . (int) $r['templates_id'] . ')' : null,
                'écotaxe'     => (float) $r['ecotax_price'] ?: null,
                'prix'        => $prices,
            ], fn($v) => $v !== null);
        }
        return ['références' => $out, 'nombre' => count($out)];
    }
}
