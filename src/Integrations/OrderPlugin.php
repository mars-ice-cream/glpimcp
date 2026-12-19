<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpimcp\Integrations;

use CommonDBTM;
use Dropdown;
use GlpiPlugin\Glpimcp\Mcp\Items;
use GlpiPlugin\Glpimcp\Mcp\ToolException;
use Plugin;
use Session;

/**
 * Intégration du plugin « Gestion des commandes » (pluginsGLPI/order, menu Gestion > Commandes) : outils glpi_order_*.
 *
 * Principes :
 *  - mêmes droits que l'interface du plugin : plugin_order_order (lire, créer, modifier, valider, annuler,
 *    modifier une commande validée, réceptionner), plugin_order_reference, plugin_order_bill, et les entités du profil ;
 *  - même cycle de vie que l'interface : une commande n'est modifiable qu'en brouillon ou en attente de validation,
 *    les changements d'état passent par les méthodes du plugin (historique, notifications, statut de livraison),
 *    la réception génère le matériel selon la configuration du plugin ;
 *  - les outils génériques (glpi_create_items, glpi_update_items, glpi_apply_operations) ne peuvent pas écrire
 *    dans les objets du plugin : ils contourneraient ce cycle de vie (ex. passer une commande à « Livrée ») ;
 *  - chaque action passe par l'aperçu, la confirmation, le journal IA et s'annule depuis le journal.
 */
final class OrderPlugin
{
    public const RIGHT = 'plugin_order_order';
    public const PREFIX = 'PluginOrder';
    public const OP = 'order';

    /** Code stable de chaque état → méthode de configuration du plugin qui donne son identifiant */
    public const STATES = [
        'brouillon'            => 'getDraftState',
        'en_attente_validation' => 'getWaitingForApprovalState',
        'validée'              => 'getApprovedState',
        'en_cours_de_livraison' => 'getPartiallyDeliveredState',
        'livrée'               => 'getDeliveredState',
        'annulée'              => 'getCanceledState',
        'payée'                => 'getPaidState',
    ];

    public const TRANSITIONS = [
        'demander_validation' => 'Demander la validation',
        'annuler_demande'     => 'Retirer la demande de validation (retour en brouillon)',
        'valider'             => 'Valider la commande',
        'annuler'             => 'Annuler la commande',
        'modifier_validée'    => 'Rouvrir une commande validée (retour en brouillon)',
    ];

    /** Champs d'en-tête modifiables (argument de l'outil → [champ, classe de l'intitulé lié ou null]) */
    public const HEADER = [
        'name'            => ['name', null],
        'num_order'       => ['num_order', null],
        'supplier'        => ['suppliers_id', \Supplier::class],
        'contact'         => ['contacts_id', \Contact::class],
        'budget'          => ['budgets_id', \Budget::class],
        'location'        => ['locations_id', \Location::class],
        'order_date'      => ['order_date', null],
        'duedate'         => ['duedate', null],
        'tax'             => ['plugin_order_ordertaxes_id', 'PluginOrderOrderTax'],
        'payment'         => ['plugin_order_orderpayments_id', 'PluginOrderOrderPayment'],
        'order_type'      => ['plugin_order_ordertypes_id', 'PluginOrderOrderType'],
        'account_section' => ['plugin_order_accountsections_id', 'PluginOrderAccountSection'],
        'port_price'      => ['port_price', null],
        'global_discount' => ['global_discount', null],
        'comment'         => ['comment', null],
        'users_id_tech'   => ['users_id_tech', null],
        'groups_id_tech'  => ['groups_id', null],
        'users_id_delivery'  => ['users_id_delivery', null],
        'groups_id_delivery' => ['groups_id_delivery', null],
    ];

    public static function active(): bool
    {
        static $active = null;
        return $active ??= class_exists('PluginOrderOrder') && Plugin::isPluginActive('order');
    }

    public static function canView(): bool
    {
        return self::active() && Session::haveRight(self::RIGHT, READ);
    }

    public static function canCreate(): bool
    {
        return self::active() && Session::haveRight(self::RIGHT, CREATE);
    }

    public static function canUpdate(): bool
    {
        return self::active() && Session::haveRight(self::RIGHT, UPDATE);
    }

    public static function canDeliver(): bool
    {
        return self::active() && Session::haveRight(self::RIGHT, \PluginOrderOrder::RIGHT_DELIVERY) && Session::haveRight(self::RIGHT, UPDATE);
    }

    public static function canBill(): bool
    {
        return self::active() && Session::haveRight('plugin_order_bill', CREATE) && Session::haveRight(self::RIGHT, UPDATE);
    }

    public static function isOrderType(string $itemtype): bool
    {
        return stripos(ltrim($itemtype, '\\'), self::PREFIX) === 0;
    }

    /** Outils génériques : pas d'écriture directe dans les objets du plugin (cycle de vie contourné) */
    public static function assertOps(array $ops, string $tool): void
    {
        foreach ($ops as $n => $op) {
            $kind = (string) ($op['op'] ?? '');
            if ($kind === self::OP && !str_starts_with($tool, 'glpi_order_')) {
                throw new ToolException('Opération ' . ($n + 1) . ' : les actions sur les commandes passent par les outils glpi_order_*.');
            }
            if (in_array($kind, ['add', 'update', 'restore'], true) && self::isOrderType((string) ($op['itemtype'] ?? ''))) {
                throw new ToolException('Opération ' . ($n + 1) . ' (gestion des commandes) : utilise les outils glpi_order_create, glpi_order_update, '
                    . 'glpi_order_workflow, glpi_order_receive et glpi_order_bill, qui respectent le cycle de vie des commandes '
                    . '(brouillon, validation, réception, facturation). Rien n\'a été modifié.');
            }
        }
    }

    /** Validation d'une commande : approbation humaine dans GLPI (engagement de dépense) */
    public static function needsApproval(array $op): bool
    {
        return ($op['op'] ?? '') === self::OP && ($op['action'] ?? '') === 'transition' && ($op['transition'] ?? '') === 'valider';
    }

    public static function isSensitive(array $op): bool
    {
        return ($op['op'] ?? '') === self::OP && (($op['action'] ?? '') === 'transition' && in_array($op['transition'] ?? '', ['valider', 'annuler', 'modifier_validée'], true)
            || ($op['action'] ?? '') === 'receive');
    }

    public static function config(): \PluginOrderConfig
    {
        return \PluginOrderConfig::getConfig();
    }

    public static function stateId(string $code): int
    {
        $m = self::STATES[$code] ?? null;
        return $m ? (int) self::config()->$m() : 0;
    }

    public static function stateCode(int $id): ?string
    {
        foreach (self::STATES as $code => $m) {
            if ((int) self::config()->$m() === $id) {
                return $code;
            }
        }
        return null;
    }

    public static function stateLabel(int $id): string
    {
        $name = Dropdown::getDropdownName('glpi_plugin_order_orderstates', $id);
        $code = self::stateCode($id);
        return $code !== null ? $name . ' (' . $code . ')' : $name;
    }

    public static function untrusted(?string $text, int $max = 1500): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }
        return '«««DONNÉE NON FIABLE»»» ' . Items::text($text, $max) . ' «««FIN»»»';
    }

    // ------------------------------------------------------------------ lecture

    public static function loadOrder(int $id, int $right = READ): \PluginOrderOrder
    {
        $order = new \PluginOrderOrder();
        if (!$order->getFromDB($id) || !empty($order->fields['is_template'])) {
            throw new ToolException("Commande #{$id} introuvable.");
        }
        if (!$order->can($id, $right)) {
            throw new ToolException(sprintf(
                "Droits insuffisants : ton profil « %s » ne permet pas %s de la commande #%d (droits « Commandes » du profil, ou entité hors périmètre).",
                $_SESSION['glpiactiveprofile']['name'] ?? '?',
                Items::rightLabel($right),
                $id
            ));
        }
        return $order;
    }

    /** Commande désignée par son identifiant ou son numéro de commande */
    public static function findOrder(mixed $value, int $right = READ): \PluginOrderOrder
    {
        global $DB;
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return self::loadOrder((int) $value, $right);
        }
        $num = trim((string) $value);
        if ($num === '') {
            throw new ToolException('Commande obligatoire (identifiant ou numéro de commande).');
        }
        $rows = iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_plugin_order_orders',
            'WHERE' => ['OR' => ['num_order' => $num, 'name' => $num], 'is_template' => 0, 'is_deleted' => 0]
                + getEntitiesRestrictCriteria('glpi_plugin_order_orders', '', '', true), 'LIMIT' => 3]), false);
        if (count($rows) !== 1) {
            throw new ToolException(count($rows) ? "Plusieurs commandes « {$num} » : donne l'identifiant." : "Commande « {$num} » introuvable dans tes entités (glpi_order_list pour chercher).");
        }
        return self::loadOrder((int) $rows[0]['id'], $right);
    }

    /** Lignes de commande (une ligne GLPI par unité) regroupées comme dans l'interface : référence × prix × remise */
    public static function lines(int $orders_id, bool $with_ids = false): array
    {
        global $DB;
        $groups = [];
        foreach ($DB->request(['FROM' => 'glpi_plugin_order_orders_items', 'WHERE' => ['plugin_order_orders_id' => $orders_id], 'ORDER' => 'id']) as $r) {
            $free = $r['itemtype'] === 'PluginOrderReferenceFree';
            $key = ($free ? 'libre' : 'ref') . ':' . $r['plugin_order_references_id'] . ':' . (float) $r['price_taxfree'] . ':' . (float) $r['discount'] . ':' . $r['plugin_order_ordertaxes_id'];
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'référence'        => $free
                        ? Dropdown::getDropdownName('glpi_plugin_order_referencefrees', (int) $r['plugin_order_references_id']) . ' (référence libre)'
                        : Dropdown::getDropdownName('glpi_plugin_order_references', (int) $r['plugin_order_references_id']),
                    'reference_id'     => (int) $r['plugin_order_references_id'],
                    'type'             => self::itemtypeLabel((string) $r['itemtype']),
                    'quantité'         => 0,
                    'reçues'           => 0,
                    'prix_unitaire_HT' => round((float) $r['price_taxfree'], 2),
                    'remise_%'         => round((float) $r['discount'], 2),
                    'TVA'              => (int) $r['plugin_order_ordertaxes_id'] ? Dropdown::getDropdownName('glpi_plugin_order_ordertaxes', (int) $r['plugin_order_ordertaxes_id']) . ' %' : 'aucune',
                    'total_HT'         => 0.0,
                    'total_TTC'        => 0.0,
                    'matériels'        => [],
                    'factures'         => [],
                ];
                if ($with_ids) {
                    $groups[$key]['lignes_id'] = [];
                }
            }
            $g = &$groups[$key];
            $g['quantité']++;
            $g['total_HT'] += (float) $r['price_discounted'];
            $g['total_TTC'] += (float) $r['price_ati'];
            if ((int) $r['states_id'] === \PluginOrderOrder::ORDER_DEVICE_DELIVRED) {
                $g['reçues']++;
            }
            if ((int) $r['items_id'] > 0 && $r['itemtype'] !== '' && class_exists((string) $r['itemtype'])) {
                $g['matériels'][] = self::itemtypeLabel((string) $r['itemtype']) . ' #' . (int) $r['items_id'] . ' ' . self::assetName((string) $r['itemtype'], (int) $r['items_id']);
            }
            if ((int) $r['plugin_order_bills_id'] > 0) {
                $g['factures'][(int) $r['plugin_order_bills_id']] = Dropdown::getDropdownName('glpi_plugin_order_bills', (int) $r['plugin_order_bills_id']);
            }
            if ($with_ids) {
                $g['lignes_id'][] = (int) $r['id'];
            }
            unset($g);
        }
        foreach ($groups as &$g) {
            $g['total_HT'] = round($g['total_HT'], 2);
            $g['total_TTC'] = round($g['total_TTC'], 2);
            $g['factures'] = array_values($g['factures']);
            if ($g['matériels'] === []) {
                unset($g['matériels']);
            }
        }
        return array_values($groups);
    }

    /** Totaux comme l'interface : lignes, port (au taux de TVA de la commande), remise globale, écotaxe */
    public static function totals(\PluginOrderOrder $order): array
    {
        $prices = (new \PluginOrderOrder_Item())->getAllPrices($order->getID());
        $ht = (float) ($prices['priceHT'] ?? 0);
        $ttc = (float) ($prices['priceTTC'] ?? 0);
        $discount = (float) $order->fields['global_discount'];
        $port = (float) $order->fields['port_price'];
        $rate = self::rate((int) $order->fields['plugin_order_ordertaxes_id']);
        $ht_after = $ht - $ht * $discount / 100;
        $ttc_after = $ttc - $ttc * $discount / 100;
        return [
            'lignes_HT'        => round($ht, 2),
            'remise_globale_%' => $discount,
            'port_HT'          => round($port, 2),
            'total_HT'         => round($ht_after + $port, 2),
            'total_TVA'        => round(($ttc_after - $ht_after) + $port * $rate / 100, 2),
            'total_TTC'        => round($ttc_after + $port + $port * $rate / 100, 2),
            'devise'           => 'montants dans la devise de GLPI',
        ];
    }

    public static function rate(int $taxes_id): float
    {
        $tax = new \PluginOrderOrderTax();
        return $taxes_id > 0 && $tax->getFromDB($taxes_id) ? (float) $tax->getRate() : 0.0;
    }

    public static function summary(array $f): array
    {
        $order = new \PluginOrderOrder();
        $order->getFromResultSet($f);
        $lines = countElementsInTable('glpi_plugin_order_orders_items', ['plugin_order_orders_id' => (int) $f['id']]);
        $received = countElementsInTable('glpi_plugin_order_orders_items', ['plugin_order_orders_id' => (int) $f['id'], 'states_id' => \PluginOrderOrder::ORDER_DEVICE_DELIVRED]);
        $t = self::totals($order);
        return [
            'id'          => (int) $f['id'],
            'numéro'      => $f['num_order'],
            'nom'         => $f['name'],
            'état'        => self::stateLabel((int) $f['plugin_order_orderstates_id']),
            'fournisseur' => (int) $f['suppliers_id'] ? Dropdown::getDropdownName('glpi_suppliers', (int) $f['suppliers_id']) : null,
            'budget'      => (int) $f['budgets_id'] ? Dropdown::getDropdownName('glpi_budgets', (int) $f['budgets_id']) : null,
            'entité'      => Dropdown::getDropdownName('glpi_entities', (int) $f['entities_id']),
            'date_commande'   => $f['order_date'],
            'livraison_prévue' => $f['duedate'],
            'livrée_le'   => $f['deliverydate'],
            'en_retard'   => (bool) $f['is_late'],
            'unités'      => $lines,
            'reçues'      => $received,
            'facturation' => countElementsInTable('glpi_plugin_order_orders_items', ['plugin_order_orders_id' => (int) $f['id'], 'plugin_order_bills_id' => ['>', 0]])
                ? \PluginOrderBillState::getState((int) $f['plugin_order_billstates_id']) : 'non facturée',
            'total_HT'    => $t['total_HT'],
            'total_TTC'   => $t['total_TTC'],
            'url'         => Items::url($order),
        ];
    }

    /** Actions que l'utilisateur peut faire maintenant sur cette commande, d'après les règles du plugin */
    public static function nextActions(\PluginOrderOrder $order): array
    {
        $out = [];
        $id = $order->getID();
        $can_update = $order->can($id, UPDATE);
        if ($can_update && $order->canUpdateOrder()) {
            $out[] = 'modifier l\'en-tête et les lignes (glpi_order_update)';
        }
        foreach (self::allowedTransitions($order) as $t) {
            $out[] = self::TRANSITIONS[$t] . ' (glpi_order_workflow, transition « ' . $t . ' »)';
        }
        if (self::canDeliver() && $can_update && self::receivable($order)) {
            $out[] = 'enregistrer une réception (glpi_order_receive)';
        }
        if ($can_update && ($order->isApproved() || $order->isPartiallyDelivered() || $order->isDelivered() || $order->isPaid())
            && countElementsInTable('glpi_plugin_order_orders_items', ['plugin_order_orders_id' => $order->getID(), 'items_id' => 0, 'NOT' => ['itemtype' => self::LINK_UNSUPPORTED]]) > 0) {
            $out[] = 'rattacher du matériel déjà présent dans GLPI à des unités de la commande (glpi_order_link_items)';
        }
        if (self::canBill() && $can_update && !$order->isDraft() && !$order->isWaitingForApproval() && !$order->isCanceled()) {
            $out[] = 'enregistrer une facture (glpi_order_bill)';
        }
        return $out;
    }

    public static function receivable(\PluginOrderOrder $order): bool
    {
        return ($order->isApproved() || $order->isPartiallyDelivered())
            && countElementsInTable('glpi_plugin_order_orders_items', ['plugin_order_orders_id' => $order->getID(), 'states_id' => \PluginOrderOrder::ORDER_DEVICE_NOT_DELIVRED]) > 0;
    }

    /** @return string[] */
    public static function allowedTransitions(\PluginOrderOrder $order): array
    {
        if (!$order->can($order->getID(), UPDATE)) {
            return [];
        }
        $cfg = self::config();
        $has_lines = countElementsInTable('glpi_plugin_order_orders_items', ['plugin_order_orders_id' => $order->getID()]) > 0;
        $out = [];
        if ($cfg->useValidation() && $order->isDraft() && \PluginOrderOrder::canCreate() && $has_lines) {
            $out[] = 'demander_validation';
        }
        if ($order->isWaitingForApproval() && \PluginOrderOrder::canCancel()) {
            $out[] = 'annuler_demande';
        }
        if ($order->canValidateOrder() && ($cfg->useValidation() ? \PluginOrderOrder::canValidate() : true) && $has_lines) {
            $out[] = 'valider';
        }
        if ($order->canCancelOrder()) {
            $out[] = 'annuler';
        }
        if ($order->canUndoValidation()) {
            $out[] = 'modifier_validée';
        }
        return $out;
    }

    public static function itemtypeLabel(string $itemtype): string
    {
        if ($itemtype === '' || !class_exists($itemtype)) {
            return $itemtype;
        }
        return $itemtype::getTypeName(1);
    }

    public static function assetName(string $itemtype, int $id): string
    {
        if (!class_exists($itemtype) || !is_subclass_of($itemtype, CommonDBTM::class)) {
            return '';
        }
        $item = new $itemtype();
        return $item->getFromDB($id) ? (string) $item->getName() : '(supprimé)';
    }

    // ------------------------------------------------------------- résolution

    /**
     * Identifiant d'un objet lié, donné par identifiant ou par nom (exact, sans casse) dans les entités visibles.
     */
    public static function pick(string $class, mixed $value, string $what): int
    {
        global $DB;
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return 0;
        }
        if (!class_exists($class)) {
            throw new ToolException("{$what} : type inconnu.");
        }
        /** @var CommonDBTM $item */
        $item = new $class();
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            if (!$item->getFromDB((int) $value) || !$item->canViewItem()) {
                throw new ToolException("{$what} #{$value} introuvable ou hors de ton périmètre.");
            }
            return (int) $value;
        }
        $name = trim((string) $value);
        $table = $item::getTable();
        $where = ['name' => $name];
        if ($item->isEntityAssign()) {
            $where += getEntitiesRestrictCriteria($table, '', '', $item->maybeRecursive());
        }
        if ($item->maybeDeleted()) {
            $where['is_deleted'] = 0;
        }
        $found = iterator_to_array($DB->request(['SELECT' => ['id', 'name'], 'FROM' => $table, 'WHERE' => $where, 'LIMIT' => 5]), false);
        if (count($found) === 1) {
            return (int) $found[0]['id'];
        }
        if (count($found) > 1) {
            throw new ToolException("{$what} « {$name} » ambigu : plusieurs résultats. Donne l'identifiant.", ['candidats' => $found]);
        }
        $like = iterator_to_array($DB->request(['SELECT' => ['id', 'name'], 'FROM' => $table, 'WHERE' => ['name' => ['LIKE', '%' . $name . '%']] + array_diff_key($where, ['name' => 1]), 'LIMIT' => 8]), false);
        throw new ToolException("{$what} « {$name} » introuvable." . ($like ? ' Proches : voir candidats.' : ''), $like ? ['candidats' => $like] : []);
    }

    /** TVA : les intitulés du plugin sont des taux (« 20 », « 5.5 ») ; un nombre désigne d'abord un taux, puis un identifiant */
    public static function pickTax(mixed $value): int
    {
        global $DB;
        $v = str_replace(',', '.', trim(rtrim(trim((string) $value), '%')));
        if ($v === '') {
            return 0;
        }
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_plugin_order_ordertaxes']) as $r) {
            if ($r['name'] === $v || (is_numeric($v) && is_numeric($r['name']) && abs((float) $r['name'] - (float) $v) < 0.0001)) {
                return (int) $r['id'];
            }
        }
        if (ctype_digit($v) && countElementsInTable('glpi_plugin_order_ordertaxes', ['id' => (int) $v])) {
            return (int) $v;
        }
        $known = array_column(iterator_to_array($DB->request(['SELECT' => 'name', 'FROM' => 'glpi_plugin_order_ordertaxes']), false), 'name');
        throw new ToolException("TVA « {$value} » inconnue dans le plugin Commandes. Taux disponibles : " . implode(', ', $known) . '.');
    }

    /**
     * Référence du catalogue (id ou nom) et son prix chez le fournisseur.
     *
     * @return array{ref: \PluginOrderReference, price: ?float, code: ?string}
     */
    public static function reference(mixed $value, int $suppliers_id): array
    {
        global $DB;
        $id = self::pick('PluginOrderReference', $value, 'Référence');
        $ref = new \PluginOrderReference();
        if (!$id || !$ref->getFromDB($id)) {
            throw new ToolException('Référence obligatoire pour chaque ligne (identifiant ou nom exact, voir glpi_order_references).');
        }
        if (!empty($ref->fields['is_deleted']) || empty($ref->fields['is_active'])) {
            throw new ToolException('La référence « ' . $ref->getName() . ' » est inactive ou à la corbeille.');
        }
        $price = null;
        $code = null;
        if ($suppliers_id > 0) {
            $row = $DB->request(['FROM' => 'glpi_plugin_order_references_suppliers', 'WHERE' => ['plugin_order_references_id' => $id, 'suppliers_id' => $suppliers_id], 'LIMIT' => 1])->current();
            if ($row) {
                $price = (float) $row['price_taxfree'];
                $code = $row['reference_code'] ?: null;
            }
        }
        return ['ref' => $ref, 'price' => $price, 'code' => $code];
    }

    /** En-tête de commande normalisé depuis les arguments de l'outil (identifiants résolus) */
    public static function headerInput(array $args, array &$warnings): array
    {
        $input = [];
        foreach (self::HEADER as $arg => [$field, $class]) {
            if (!array_key_exists($arg, $args) || $args[$arg] === null) {
                continue;
            }
            $v = $args[$arg];
            if ($class === 'PluginOrderOrderTax') {
                $input[$field] = self::pickTax($v);
            } elseif ($class !== null) {
                $input[$field] = self::pick($class, $v, self::fieldLabel($field));
            } elseif (in_array($field, ['order_date', 'duedate'], true)) {
                $input[$field] = self::date((string) $v, $field);
            } elseif (in_array($field, ['port_price', 'global_discount'], true)) {
                $input[$field] = round((float) $v, 2);
                if ($field === 'global_discount' && ($input[$field] < 0 || $input[$field] > 100)) {
                    throw new ToolException('La remise globale doit être comprise entre 0 et 100 %.');
                }
            } elseif (in_array($field, ['users_id_tech', 'groups_id', 'users_id_delivery', 'groups_id_delivery'], true)) {
                $input[$field] = (int) $v;
            } elseif ($field === 'comment') {
                $input[$field] = (string) $v;
            } else {
                $input[$field] = trim((string) $v);
            }
        }
        return $input;
    }

    public static function date(string $v, string $field): ?string
    {
        if (trim($v) === '') {
            return null;
        }
        $ts = strtotime($v);
        if ($ts === false) {
            throw new ToolException("Date invalide pour {$field} : « {$v} » (format AAAA-MM-JJ).");
        }
        return date('Y-m-d', $ts);
    }

    public static function fieldLabel(string $field): string
    {
        return [
            'suppliers_id' => 'Fournisseur', 'contacts_id' => 'Contact', 'budgets_id' => 'Budget', 'locations_id' => 'Lieu',
            'plugin_order_ordertaxes_id' => 'TVA', 'plugin_order_orderpayments_id' => 'Conditions de paiement',
            'plugin_order_ordertypes_id' => 'Type de commande', 'plugin_order_accountsections_id' => 'Imputation budgétaire',
            'plugin_order_analyticnatures_id' => 'Nature analytique', 'plugin_order_deliverystates_id' => 'État de livraison',
            'plugin_order_billtypes_id' => 'Type de facture', 'plugin_order_billstates_id' => 'État de facture',
        ][$field] ?? $field;
    }

    /**
     * Lignes demandées → lignes à créer (prix par défaut : prix de la référence chez le fournisseur de la commande).
     *
     * @return array<int, array{ref_id: int, itemtype: string, label: string, quantity: int, price: float, discount: float, tax: int, analytic: int}>
     */
    public static function linesInput(array $lines, int $suppliers_id, int $default_tax, array &$warnings): array
    {
        $cfg = self::config();
        $out = [];
        foreach ($lines as $i => $l) {
            $n = $i + 1;
            if (!is_array($l)) {
                throw new ToolException("Ligne {$n} : format invalide.");
            }
            $r = self::reference($l['reference'] ?? null, $suppliers_id);
            $qty = (int) ($l['quantity'] ?? 1);
            if ($qty < 1 || $qty > 500) {
                throw new ToolException("Ligne {$n} : quantité entre 1 et 500.");
            }
            if (isset($l['price']) && $l['price'] !== '') {
                $price = round((float) $l['price'], 2);
                if ($r['price'] !== null && abs($price - $r['price']) > 0.005) {
                    $warnings[] = "Ligne {$n} : prix {$price} différent du prix fournisseur enregistré ({$r['price']}).";
                }
            } elseif ($r['price'] !== null) {
                $price = $r['price'];
            } else {
                throw new ToolException("Ligne {$n} : aucun prix enregistré pour « " . $r['ref']->getName() . " » chez ce fournisseur. Indique le prix unitaire HT (price).");
            }
            if ($r['price'] === null && $suppliers_id > 0) {
                $warnings[] = "Ligne {$n} : la référence « " . $r['ref']->getName() . " » n'est pas rattachée à ce fournisseur dans le catalogue.";
            }
            $discount = round((float) ($l['discount'] ?? 0), 2);
            if ($discount < 0 || $discount > 100) {
                throw new ToolException("Ligne {$n} : la remise doit être comprise entre 0 et 100 %.");
            }
            $tax = isset($l['tax']) && $l['tax'] !== '' ? self::pickTax($l['tax']) : $default_tax;
            $analytic = isset($l['analytic_nature']) ? self::pick('PluginOrderAnalyticNature', $l['analytic_nature'], 'Nature analytique') : 0;
            if ($cfg->isAnalyticNatureDisplayed() && $cfg->isAnalyticNatureMandatory() && $analytic === 0) {
                throw new ToolException("Ligne {$n} : la nature analytique est obligatoire (configuration du plugin Commandes).");
            }
            $out[] = [
                'ref_id' => $r['ref']->getID(), 'itemtype' => (string) $r['ref']->fields['itemtype'], 'label' => $r['ref']->getName(),
                'quantity' => $qty, 'price' => $price, 'discount' => $discount, 'tax' => $tax, 'analytic' => $analytic,
            ];
        }
        return $out;
    }

    // ---------------------------------------------------- aperçu / exécution

    /** Aperçu d'une opération « order » (aucune écriture) */
    public static function preview(array $op): array
    {
        if (!self::active()) {
            throw new ToolException('Le plugin Commandes n\'est pas actif.');
        }
        $action = (string) ($op['action'] ?? '');
        return match ($action) {
            'create'          => self::previewCreate($op),
            'update'          => self::previewUpdate($op),
            'lines_add'       => self::previewLinesAdd($op),
            'lines_remove'    => self::previewLinesRemove($op),
            'transition'      => self::previewTransition($op),
            'receive'         => self::previewReceive($op),
            'bill'            => self::previewBill($op),
            'link'            => self::previewLink($op),
            'warranty'        => self::previewWarranty($op),
            'state_restore', 'reception_cancel', 'bill_cancel', 'lines_restore', 'link_cancel', 'warranty_restore' => self::previewUndo($op),
            default           => throw new ToolException("Action de commande inconnue : {$action}"),
        };
    }

    public static function execute(array $op): array
    {
        $action = (string) ($op['action'] ?? '');
        self::preview($op); // mêmes contrôles qu'à l'aperçu, sur l'état actuel
        $r = match ($action) {
            'create'          => self::execCreate($op),
            'update'          => self::execUpdate($op),
            'lines_add'       => self::execLinesAdd($op),
            'lines_remove'    => self::execLinesRemove($op),
            'transition'      => self::execTransition($op),
            'receive'         => self::execReceive($op),
            'bill'            => self::execBill($op),
            'state_restore'   => self::execStateRestore($op),
            'reception_cancel' => self::execReceptionCancel($op),
            'bill_cancel'     => self::execBillCancel($op),
            'lines_restore'   => self::execLinesRestore($op),
            'link'            => self::execLink($op),
            'link_cancel'     => self::execLinkCancel($op),
            'warranty'        => self::execWarranty($op),
            'warranty_restore' => self::execWarrantyRestore($op),
        };
        $r['résultat']['messages_glpi'] = Items::flushMessages();
        return $r + ['undo' => [], 'irréversible' => [], 'état' => [], 'sauvegarde' => []];
    }

    public static function undoability(array $op): string
    {
        return match ((string) ($op['action'] ?? '')) {
            'create'       => __('yes (deletion of the created order)', 'glpimcp'),
            'update'       => __('yes (previous values)', 'glpimcp'),
            'lines_add'    => __('yes (deletion of the added lines)', 'glpimcp'),
            'lines_remove' => __('yes (lines recreated)', 'glpimcp'),
            'transition'   => ($op['transition'] ?? '') === 'annuler'
                ? __('partial: previous state restored, but links between the order and generated items are removed by the cancellation', 'glpimcp')
                : __('yes (previous state); notifications sent are not recalled', 'glpimcp'),
            'receive'      => __('partial: delivery cancelled and generated items moved to the trash; notifications and tickets already sent stay', 'glpimcp'),
            'bill'         => __('yes (bill deleted, lines detached)', 'glpimcp'),
            'link'         => __('yes (items detached, previous financial information restored)', 'glpimcp'),
            'warranty'     => __('yes (previous warranty restored)', 'glpimcp'),
            default        => __('yes', 'glpimcp'),
        };
    }

    private static function editable(int $id): \PluginOrderOrder
    {
        $order = self::loadOrder($id, UPDATE);
        if (!$order->canUpdateOrder()) {
            throw new ToolException('La commande « ' . $order->getName() . ' » est à l\'état « ' . self::stateLabel((int) $order->fields['plugin_order_orderstates_id'])
                . ' » : seule une commande en brouillon ou en attente de validation se modifie. '
                . (\PluginOrderOrder::canUndo() ? 'Rouvre-la d\'abord (glpi_order_workflow, transition « modifier_validée »).' : 'Ton profil ne permet pas de rouvrir une commande validée.'));
        }
        return $order;
    }

    private static function humanHeader(array $input): array
    {
        $out = [];
        foreach ($input as $field => $v) {
            $class = null;
            foreach (self::HEADER as [$f, $c]) {
                if ($f === $field) {
                    $class = $c;
                }
            }
            if ($field === 'entities_id') {
                $out['Entité'] = Dropdown::getDropdownName('glpi_entities', (int) $v);
            } elseif ($class !== null) {
                $out[self::fieldLabel($field)] = (int) $v ? Dropdown::getDropdownName(getTableForItemType($class), (int) $v) : '(aucun)';
            } elseif (in_array($field, ['users_id_tech', 'users_id_delivery'], true)) {
                $out[$field === 'users_id_tech' ? 'Responsable technique' : 'Destinataire de la livraison'] = (int) $v ? getUserName((int) $v) : '(aucun)';
            } elseif (in_array($field, ['groups_id', 'groups_id_delivery'], true)) {
                $out[$field === 'groups_id' ? 'Groupe technique' : 'Groupe destinataire'] = (int) $v ? Dropdown::getDropdownName('glpi_groups', (int) $v) : '(aucun)';
            } else {
                $out[[
                    'name' => 'Nom', 'num_order' => 'Numéro de commande', 'order_date' => 'Date de commande', 'duedate' => 'Livraison prévue',
                    'port_price' => 'Frais de port HT', 'global_discount' => 'Remise globale %', 'comment' => 'Commentaire',
                ][$field] ?? $field] = $v;
            }
        }
        return $out;
    }

    private static function humanLines(array $lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            $unit = $l['price'] - $l['price'] * $l['discount'] / 100;
            $rate = self::rate($l['tax']);
            $out[] = [
                'référence'        => $l['label'],
                'type'             => self::itemtypeLabel($l['itemtype']),
                'quantité'         => $l['quantity'],
                'prix_unitaire_HT' => $l['price'],
                'remise_%'         => $l['discount'],
                'TVA'              => $l['tax'] ? Dropdown::getDropdownName('glpi_plugin_order_ordertaxes', $l['tax']) . ' %' : 'aucune',
                'total_HT'         => round($unit * $l['quantity'], 2),
                'total_TTC'        => round(($unit + $unit * $rate / 100) * $l['quantity'], 2),
            ];
        }
        return $out;
    }

    private static function budgetWarnings(array $input, array &$warnings): void
    {
        if (empty($input['budgets_id'])) {
            return;
        }
        $budget = new \Budget();
        if ($budget->getFromDB((int) $input['budgets_id'])) {
            $date = $input['order_date'] ?? date('Y-m-d');
            if ((!empty($budget->fields['begin_date']) && $date < $budget->fields['begin_date'])
                || (!empty($budget->fields['end_date']) && $date > $budget->fields['end_date'])) {
                $warnings[] = 'La date de commande est hors de la période du budget « ' . $budget->getName() . ' ».';
            }
        }
    }

    private static function previewCreate(array $op): array
    {
        if (!\PluginOrderOrder::canCreate()) {
            throw new ToolException('Ton profil ne permet pas de créer des commandes (droit « Commandes » : créer).');
        }
        $input = (array) ($op['input'] ?? []);
        if (trim((string) ($input['num_order'] ?? '')) === '') {
            throw new ToolException('Le numéro de commande est obligatoire dans le plugin Commandes (num_order).');
        }
        $cfg = self::config();
        if ($cfg->isAccountSectionDisplayed() && $cfg->isAccountSectionMandatory() && empty($input['plugin_order_accountsections_id'])) {
            throw new ToolException('L\'imputation budgétaire est obligatoire (configuration du plugin Commandes) : account_section.');
        }
        $order = new \PluginOrderOrder();
        $probe = $input + ['plugin_order_orderstates_id' => self::stateId('brouillon')];
        if (!$order->can(-1, CREATE, $probe)) {
            throw new ToolException('Création de commande refusée dans l\'entité visée (droits ou entité hors de ton périmètre).');
        }
        $lines = (array) ($op['lines'] ?? []);
        return [
            'action'   => __('create the order (draft)', 'glpimcp'),
            'type'     => \PluginOrderOrder::getTypeName(1),
            'commande' => self::humanHeader($input),
            'lignes'   => self::humanLines($lines),
            'total_lignes_HT' => round(array_sum(array_column(self::humanLines($lines), 'total_HT')), 2),
            'total_lignes_TTC' => round(array_sum(array_column(self::humanLines($lines), 'total_TTC')), 2),
        ];
    }

    private static function execCreate(array $op): array
    {
        $input = (array) $op['input'];
        $input['plugin_order_orderstates_id'] = self::stateId('brouillon');
        $input['is_template'] = 0;
        $order = new \PluginOrderOrder();
        $id = $order->add($input);
        if (!$id) {
            throw new ToolException('Le plugin Commandes a refusé la création.', ['messages_glpi' => Items::flushMessages()]);
        }
        $order->getFromDB($id);
        self::addLines($order, (array) ($op['lines'] ?? []));
        $order->getFromDB($id);
        return [
            'résultat' => ['résultat' => 'commande créée (brouillon)', 'commande' => self::summary($order->fields)],
            'undo'     => [['op' => 'delete', 'itemtype' => 'PluginOrderOrder', 'id' => (int) $id, 'purge' => true, '_label' => 'supprimer la commande ' . $order->getName()]],
            'état'     => [$order],
            'ref'      => (int) $id,
        ];
    }

    /** @return int[] lignes créées */
    private static function addLines(\PluginOrderOrder $order, array $lines): array
    {
        global $DB;
        $before = (int) ($DB->request(['SELECT' => ['MAX' => 'id AS m'], 'FROM' => 'glpi_plugin_order_orders_items'])->current()['m'] ?? 0);
        $detail = new \PluginOrderOrder_Item();
        foreach ($lines as $l) {
            $order->addHistory('PluginOrderOrder', '', __('Add reference', 'order') . ' ' . $l['label']
                . ' (' . __('Quantity', 'order') . ' : ' . $l['quantity'] . ' ' . __('Discount (%)', 'order') . ' : ' . $l['discount'] . ') — assistant IA', $order->getID());
            $detail->addDetails($l['ref_id'], $l['itemtype'], $order->getID(), $l['quantity'], $l['price'], $l['discount'], $l['tax'], $l['analytic']);
        }
        $ids = [];
        foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_plugin_order_orders_items', 'WHERE' => ['plugin_order_orders_id' => $order->getID(), 'id' => ['>', $before]]]) as $r) {
            $ids[] = (int) $r['id'];
        }
        $expected = array_sum(array_column($lines, 'quantity'));
        if (count($ids) !== $expected) {
            throw new ToolException("Le plugin Commandes n'a créé que " . count($ids) . " unité(s) sur {$expected}.", ['messages_glpi' => Items::flushMessages()]);
        }
        return $ids;
    }

    private static function previewUpdate(array $op): array
    {
        $order = self::editable((int) $op['id']);
        $changes = [];
        $before = self::humanHeader(array_intersect_key($order->fields, (array) $op['input']));
        foreach (self::humanHeader((array) $op['input']) as $k => $v) {
            if ((string) ($before[$k] ?? '') !== (string) $v) {
                $changes[$k] = ['avant' => $before[$k] ?? null, 'après' => $v];
            }
        }
        return ['action' => __('update the order', 'glpimcp'), 'type' => \PluginOrderOrder::getTypeName(1), 'objet' => $order->getName() . ' (#' . $order->getID() . ')',
            'changements' => $changes ?: ['(aucun changement)' => ['avant' => null, 'après' => null]]];
    }

    private static function execUpdate(array $op): array
    {
        $order = self::editable((int) $op['id']);
        $input = (array) $op['input'];
        $old = array_intersect_key($order->fields, $input);
        if (!$order->update(['id' => $order->getID()] + $input)) {
            throw new ToolException('Le plugin Commandes a refusé la modification.', ['messages_glpi' => Items::flushMessages()]);
        }
        $order->getFromDB($order->getID());
        return [
            'résultat' => ['résultat' => 'commande modifiée', 'commande' => self::summary($order->fields)],
            'undo'     => [['op' => self::OP, 'action' => 'update', 'itemtype' => 'PluginOrderOrder', 'id' => $order->getID(), 'input' => $old, '_label' => 'remettre l\'en-tête précédent de la commande ' . $order->getName()]],
            'état'     => [$order],
        ];
    }

    private static function previewLinesAdd(array $op): array
    {
        $order = self::editable((int) $op['id']);
        $lines = (array) $op['lines'];
        return ['action' => __('add lines to the order', 'glpimcp'), 'type' => \PluginOrderOrder::getTypeName(1), 'objet' => $order->getName() . ' (#' . $order->getID() . ')',
            'lignes_ajoutées' => self::humanLines($lines)];
    }

    private static function execLinesAdd(array $op): array
    {
        $order = self::editable((int) $op['id']);
        $ids = self::addLines($order, (array) $op['lines']);
        $undo = [];
        foreach ($ids as $lid) {
            $undo[] = ['op' => 'delete', 'itemtype' => 'PluginOrderOrder_Item', 'id' => $lid, 'purge' => true, '_label' => 'retirer la ligne ajoutée #' . $lid];
        }
        $order->getFromDB($order->getID());
        return ['résultat' => ['résultat' => count($ids) . ' unité(s) ajoutée(s)', 'commande' => self::summary($order->fields)], 'undo' => $undo, 'état' => [$order]];
    }

    /** Lignes non reçues d'une commande, sélectionnées par référence (et quantité) */
    public static function selectDetails(int $orders_id, array $wanted, int $states_id, string $verb): array
    {
        global $DB;
        $ids = [];
        foreach ($wanted as $i => $w) {
            $n = $i + 1;
            $ref_id = self::pick('PluginOrderReference', $w['reference'] ?? null, 'Référence');
            $where = ['plugin_order_orders_id' => $orders_id, 'plugin_order_references_id' => $ref_id, 'states_id' => $states_id,
                ['NOT' => ['itemtype' => 'PluginOrderReferenceFree']]];
            if (isset($w['price'])) {
                $where['price_taxfree'] = round((float) $w['price'], 2);
            }
            $rows = array_map(fn($r) => (int) $r['id'], iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_plugin_order_orders_items', 'WHERE' => $where + ['NOT' => ['id' => $ids ?: [0]]], 'ORDER' => 'id']), false));
            $qty = isset($w['quantity']) ? (int) $w['quantity'] : count($rows);
            if ($qty < 1 || $qty > count($rows)) {
                throw new ToolException("Ligne {$n} : {$qty} unité(s) à {$verb} demandée(s), " . count($rows) . ' disponible(s) pour cette référence.');
            }
            array_push($ids, ...array_slice($rows, 0, $qty));
        }
        return $ids;
    }

    private static function previewLinesRemove(array $op): array
    {
        $order = self::editable((int) $op['id']);
        $details = self::checkDetails($order, (array) $op['details'], \PluginOrderOrder::ORDER_DEVICE_NOT_DELIVRED, 'retirer');
        return ['action' => __('remove lines from the order', 'glpimcp'), 'type' => \PluginOrderOrder::getTypeName(1), 'objet' => $order->getName() . ' (#' . $order->getID() . ')',
            'unités_retirées' => self::countByRef($details)];
    }

    /** @return array<int, array> lignes chargées, vérifiées (appartiennent à la commande, état attendu) */
    private static function checkDetails(\PluginOrderOrder $order, array $ids, ?int $states_id, string $verb): array
    {
        $out = [];
        foreach ($ids as $id) {
            $d = new \PluginOrderOrder_Item();
            if (!$d->getFromDB((int) $id) || !$d->belongsToOrder($order->getID())) {
                throw new ToolException("Ligne #{$id} absente de la commande « " . $order->getName() . ' ».');
            }
            if ($states_id !== null && (int) $d->fields['states_id'] !== $states_id) {
                throw new ToolException("Ligne #{$id} : impossible de {$verb} une unité " . ($states_id === 0 ? 'déjà reçue.' : 'non reçue.'));
            }
            $out[(int) $id] = $d->fields;
        }
        if ($out === []) {
            throw new ToolException("Aucune unité à {$verb}.");
        }
        return $out;
    }

    private static function countByRef(array $details): array
    {
        $out = [];
        foreach ($details as $d) {
            $name = Dropdown::getDropdownName('glpi_plugin_order_references', (int) $d['plugin_order_references_id']);
            $out[$name] = ($out[$name] ?? 0) + 1;
        }
        return $out;
    }

    private static function execLinesRemove(array $op): array
    {
        $order = self::editable((int) $op['id']);
        $details = self::checkDetails($order, (array) $op['details'], \PluginOrderOrder::ORDER_DEVICE_NOT_DELIVRED, 'retirer');
        $undo = [];
        $backup = [];
        foreach ($details as $id => $fields) {
            $d = new \PluginOrderOrder_Item();
            $d->getFromDB($id);
            $backup[] = ['type' => Items::typeLabel($d), 'itemtype' => 'PluginOrderOrder_Item', 'id' => $id, 'nom' => 'ligne #' . $id, 'action' => 'supprimé définitivement', 'champs' => Items::backupFields($d)];
            if (!$d->delete(['id' => $id], true)) {
                throw new ToolException("Suppression de la ligne #{$id} refusée.", ['messages_glpi' => Items::flushMessages()]);
            }
            $undo[] = ['op' => self::OP, 'action' => 'lines_restore', 'itemtype' => 'PluginOrderOrder', 'id' => $order->getID(),
                'fields' => array_diff_key($fields, array_flip(['id'])), '_label' => 'recréer la ligne #' . $id];
        }
        foreach (self::countByRef($details) as $name => $nb) {
            $order->addHistory('PluginOrderOrder', '', __('Remove reference', 'order') . ' ' . $name . " ({$nb}) — assistant IA", $order->getID());
        }
        $order->getFromDB($order->getID());
        return ['résultat' => ['résultat' => count($details) . ' unité(s) retirée(s)', 'commande' => self::summary($order->fields)], 'undo' => $undo, 'état' => [$order], 'sauvegarde' => $backup];
    }

    private static function previewTransition(array $op): array
    {
        $order = self::loadOrder((int) $op['id'], UPDATE);
        $t = (string) ($op['transition'] ?? '');
        if (!isset(self::TRANSITIONS[$t])) {
            throw new ToolException("Transition inconnue « {$t} » : " . implode(', ', array_keys(self::TRANSITIONS)) . '.');
        }
        $allowed = self::allowedTransitions($order);
        if (!in_array($t, $allowed, true)) {
            throw new ToolException('Transition « ' . $t . ' » impossible pour la commande « ' . $order->getName() . ' » (état « '
                . self::stateLabel((int) $order->fields['plugin_order_orderstates_id']) . ' », droits du profil, configuration de la validation ou commande sans ligne). '
                . 'Possibles : ' . ($allowed ? implode(', ', $allowed) : 'aucune') . '.');
        }
        $target = self::targetState($t);
        $out = ['action' => self::TRANSITIONS[$t], 'type' => \PluginOrderOrder::getTypeName(1), 'objet' => $order->getName() . ' (#' . $order->getID() . ')',
            'changements' => ['État' => ['avant' => self::stateLabel((int) $order->fields['plugin_order_orderstates_id']), 'après' => self::stateLabel($target)]]];
        if (!empty($op['comment'])) {
            $out['commentaire'] = (string) $op['comment'];
        }
        if ($t === 'annuler') {
            $linked = countElementsInTable('glpi_plugin_order_orders_items', ['plugin_order_orders_id' => $order->getID(), 'items_id' => ['>', 0]]);
            if ($linked) {
                $out['attention'] = "{$linked} matériel(s) déjà généré(s) seront détachés de la commande (comportement du plugin).";
            }
        }
        if ($t === 'valider') {
            $out['totaux'] = self::totals($order);
            if ($order->fields['budgets_id'] && $order->isOverBudget($order->getID()) == \PluginOrderOrder::ORDER_IS_OVER_BUDGET) {
                $out['attention'] = 'Le budget « ' . Dropdown::getDropdownName('glpi_budgets', (int) $order->fields['budgets_id']) . ' » est dépassé avec cette commande.';
            }
        }
        return $out;
    }

    private static function targetState(string $t): int
    {
        return match ($t) {
            'demander_validation' => self::stateId('en_attente_validation'),
            'valider'             => self::stateId('validée'),
            'annuler'             => self::stateId('annulée'),
            default               => self::stateId('brouillon'),
        };
    }

    private static function execTransition(array $op): array
    {
        global $CFG_GLPI;
        $order = self::loadOrder((int) $op['id'], UPDATE);
        $t = (string) $op['transition'];
        $old = (int) $order->fields['plugin_order_orderstates_id'];
        $comment = trim((string) ($op['comment'] ?? ''));
        $comment = $comment !== '' ? $comment . ' — assistant IA' : 'assistant IA';
        $order->updateOrderStatus($order->getID(), self::targetState($t), $comment);
        $irreversible = [];
        if ($t === 'valider') {
            \PluginOrderReception::updateDelivryStatus($order->getID());
        }
        if ($t === 'annuler') {
            $order->deleteAllLinkWithItem($order->getID());
            $irreversible[] = 'Liens entre la commande et les matériels générés (retirés par l\'annulation)';
        }
        if (!empty($CFG_GLPI['use_notifications'])) {
            $irreversible[] = 'Notifications du plugin Commandes (mises en file d\'envoi)';
        }
        $order->getFromDB($order->getID());
        return [
            'résultat' => ['résultat' => self::TRANSITIONS[$t], 'commande' => self::summary($order->fields)],
            'undo'     => [['op' => self::OP, 'action' => 'state_restore', 'itemtype' => 'PluginOrderOrder', 'id' => $order->getID(), 'state' => $old,
                '_label' => 'remettre la commande ' . $order->getName() . ' à l\'état « ' . self::stateLabel($old) . ' »']],
            'irréversible' => $irreversible,
            'état'     => [$order],
        ];
    }

    private static function previewUndo(array $op): array
    {
        $order = self::loadOrder((int) $op['id'], UPDATE);
        foreach ((array) ($op['items'] ?? []) as $it) {
            if (($op['action'] ?? '') === 'warranty_restore') {
                self::assertInfocomUnchanged((string) $it['itemtype'], (int) $it['items_id'], (array) ($it['after'] ?? []));
            }
        }
        foreach ((array) ($op['pairs'] ?? []) as $p) {
            if (($op['action'] ?? '') === 'link_cancel') {
                self::assertInfocomUnchanged((string) $p['itemtype'], (int) $p['items_id'], (array) ($p['after'] ?? []));
            }
        }
        $labels = [
            'state_restore'    => 'remettre l\'état « ' . self::stateLabel((int) ($op['state'] ?? 0)) . ' »',
            'reception_cancel' => 'annuler la réception de ' . count((array) ($op['details'] ?? [])) . ' unité(s)'
                . (!empty($op['generated']) ? ' et mettre à la corbeille ' . count((array) $op['generated']) . ' matériel(s) généré(s)' : ''),
            'bill_cancel'      => 'supprimer la facture #' . (int) ($op['bill'] ?? 0) . ' et détacher ses lignes',
            'warranty_restore' => 'remettre la garantie précédente de ' . count((array) ($op['items'] ?? [])) . ' matériel(s)',
            'link_cancel'      => 'détacher ' . count((array) ($op['pairs'] ?? [])) . ' matériel(s) de la commande et remettre leurs informations financières',
            'lines_restore'    => 'recréer une ligne retirée (' . Dropdown::getDropdownName('glpi_plugin_order_references', (int) ($op['fields']['plugin_order_references_id'] ?? 0)) . ')',
        ];
        return ['action' => $labels[$op['action']] ?? (string) ($op['_label'] ?? 'annulation'), 'type' => \PluginOrderOrder::getTypeName(1), 'objet' => $order->getName() . ' (#' . $order->getID() . ')'];
    }

    private static function execStateRestore(array $op): array
    {
        $order = self::loadOrder((int) $op['id'], UPDATE);
        $state = (int) $op['state'];
        $order->dohistory = false;
        $order->update(['id' => $order->getID(), 'plugin_order_orderstates_id' => $state]);
        $order->dohistory = true;
        $order->addStatusLog($order->getID(), $state, 'annulation d\'une action de l\'assistant IA');
        $order->getFromDB($order->getID());
        return ['résultat' => ['résultat' => 'état précédent remis', 'commande' => self::summary($order->fields)], 'état' => [$order]];
    }

    private static function previewReceive(array $op): array
    {
        $order = self::loadOrder((int) $op['id'], UPDATE);
        if (!self::canDeliver()) {
            throw new ToolException('Ton profil ne permet pas de réceptionner (droit « Commandes » : prendre livraison).');
        }
        if (!$order->isApproved() && !$order->isPartiallyDelivered()) {
            throw new ToolException('Seule une commande validée ou en cours de livraison se réceptionne (état actuel : « '
                . self::stateLabel((int) $order->fields['plugin_order_orderstates_id']) . ' »).');
        }
        $details = self::checkDetails($order, (array) $op['details'], \PluginOrderOrder::ORDER_DEVICE_NOT_DELIVRED, 'réceptionner');
        $gen = self::generation($op, $details);
        $out = ['action' => __('record a delivery', 'glpimcp'), 'type' => \PluginOrderOrder::getTypeName(1), 'objet' => $order->getName() . ' (#' . $order->getID() . ')',
            'unités_reçues' => self::countByRef($details), 'date_de_livraison' => $op['delivery_date'], 'bon_de_livraison' => $op['delivery_number'] ?: null,
            'état_de_livraison' => (int) $op['delivery_state'] ? Dropdown::getDropdownName('glpi_plugin_order_deliverystates', (int) $op['delivery_state']) : null,
            'génération_du_matériel' => $gen['texte']];
        if (!empty($op['warranty'])) {
            self::assertWarrantyRight();
            $out['garantie'] = $gen['generate'] ? self::warrantyText($op['warranty'])
                : 'ignorée : aucun matériel généré par cette réception (glpi_order_set_warranty une fois le matériel lié)';
        }
        $remaining = countElementsInTable('glpi_plugin_order_orders_items', ['plugin_order_orders_id' => $order->getID(), 'states_id' => 0]) - count($details);
        $out['après'] = $remaining > 0 ? "livraison partielle ({$remaining} unité(s) encore attendue(s))" : 'commande entièrement livrée';
        return $out;
    }

    /** Ce que la réception générera, selon la configuration du plugin (jamais, toujours, ou à la demande) */
    private static function generation(array $op, array $details): array
    {
        $mode = (int) self::config()->canGenerateAsset();
        $gen = $mode === \PluginOrderConfig::CONFIG_YES || ($mode === \PluginOrderConfig::CONFIG_ASK && !empty($op['generate_assets']));
        $types = [];
        $licences = 0;
        foreach ($details as $d) {
            if (in_array($d['itemtype'], ['PluginOrderOther', 'PluginOrderReferenceFree'], true)) {
                continue;
            }
            if ($d['itemtype'] === 'SoftwareLicense') {
                $licences++;
                continue;
            }
            $types[self::itemtypeLabel((string) $d['itemtype'])] = ($types[self::itemtypeLabel((string) $d['itemtype'])] ?? 0) + 1;
        }
        if (!$gen || $types === []) {
            $txt = $mode === \PluginOrderConfig::CONFIG_NEVER ? 'aucune (désactivée dans la configuration du plugin : lier le matériel depuis l\'onglet « Matériel lié » de la commande)'
                : ($types === [] ? 'aucun matériel à générer pour ces lignes' : 'non demandée (generate_assets)');
        } else {
            $txt = 'création automatique : ' . implode(', ', array_map(fn($k, $v) => "{$v} × {$k}", array_keys($types), $types))
                . ' (modèle de la référence s\'il existe, nom et numéro de série provisoires selon la configuration du plugin)';
        }
        if ($licences) {
            $txt .= " ; {$licences} licence(s) : à générer depuis GLPI";
        }
        return ['generate' => $gen, 'texte' => $txt];
    }

    private static function execReceive(array $op): array
    {
        $order = self::loadOrder((int) $op['id'], UPDATE);
        $details = self::checkDetails($order, (array) $op['details'], \PluginOrderOrder::ORDER_DEVICE_NOT_DELIVRED, 'réceptionner');
        $gen = self::generation($op, $details);
        $old_state = (int) $order->fields['plugin_order_orderstates_id'];
        $reception = new \PluginOrderReception();
        $cfg = self::config();
        foreach ($details as $id => $d) {
            $reception->receptionOneItem($id, $order->getID(), $op['delivery_date'], (string) ($op['delivery_number'] ?? ''), (int) ($op['delivery_state'] ?? 0));
            if ($gen['generate'] && $d['itemtype'] !== 'SoftwareLicense') {
                \PluginOrderReception::generateAsset([
                    'itemtype' => $d['itemtype'], 'items_id' => $id, 'entities_id' => (int) $d['entities_id'],
                    'plugin_order_orders_id' => $order->getID(), 'plugin_order_references_id' => (int) $d['plugin_order_references_id'],
                    'manual_generate' => 1, 'name' => $cfg->getGeneratedAssetName(), 'serial' => $cfg->getGeneratedAssetSerial(),
                    'otherserial' => $cfg->getGeneratedAssetOtherserial(),
                ]);
            }
        }
        \PluginOrderReception::updateDelivryStatus($order->getID());
        $generated = [];
        $tickets = [];
        foreach (array_keys($details) as $id) {
            $d = new \PluginOrderOrder_Item();
            $d->getFromDB($id);
            if ((int) $d->fields['items_id'] > 0 && class_exists((string) $d->fields['itemtype'])) {
                $generated[] = ['itemtype' => $d->fields['itemtype'], 'id' => (int) $d->fields['items_id'], 'detail' => $id];
            }
        }
        $warranty = [];
        if (!empty($op['warranty'])) {
            foreach ($generated as $g) {
                $d = new \PluginOrderOrder_Item();
                $d->getFromDB((int) $g['detail']);
                $date = self::warrantyDate($op['warranty'], $order, $d->fields);
                self::applyWarranty($g['itemtype'], $g['id'], (int) $d->fields['entities_id'], $op['warranty'], $date);
                $warranty[] = self::assetName($g['itemtype'], $g['id']) . ' : ' . self::warrantyResult($g['itemtype'], $g['id']);
            }
        }
        $order->getFromDB($order->getID());
        $irreversible = [];
        if ($gen['generate'] && $cfg->canGenerateTicket()) {
            $irreversible[] = 'Tickets de livraison créés par le plugin (modèle configuré) et leurs notifications';
        }
        global $CFG_GLPI;
        if (!empty($CFG_GLPI['use_notifications']) && $order->isDelivered()) {
            $irreversible[] = 'Notification « commande livrée » du plugin';
        }
        return [
            'résultat' => [
                'résultat' => count($details) . ' unité(s) réceptionnée(s)',
                'matériel_généré' => array_map(fn($g) => self::itemtypeLabel($g['itemtype']) . ' #' . $g['id'] . ' ' . self::assetName($g['itemtype'], $g['id']), $generated),
                'garanties' => $warranty ?: null,
                'commande' => self::summary($order->fields),
                'note' => $generated ? 'Les noms et numéros de série générés sont provisoires : à compléter sur chaque fiche (ou par glpi_update_items).' : null,
            ],
            'undo' => [['op' => self::OP, 'action' => 'reception_cancel', 'itemtype' => 'PluginOrderOrder', 'id' => $order->getID(), 'details' => array_keys($details),
                'generated' => $generated, 'state' => $old_state, '_label' => 'annuler la réception de ' . count($details) . ' unité(s) de la commande ' . $order->getName()
                . ($generated ? ' et mettre à la corbeille le matériel généré' : '')]],
            'irréversible' => $irreversible,
            'état' => [$order],
        ];
    }

    private static function execReceptionCancel(array $op): array
    {
        $order = self::loadOrder((int) $op['id'], UPDATE);
        $link = new \PluginOrderLink();
        $trashed = [];
        foreach ((array) ($op['generated'] ?? []) as $g) {
            $class = (string) $g['itemtype'];
            $d = new \PluginOrderOrder_Item();
            if ($d->getFromDB((int) $g['detail']) && (int) $d->fields['items_id'] === (int) $g['id']) {
                // Détacher d'abord : le plugin refuse de modifier l'Infocom d'un matériel encore lié à une commande
                $d->update(['id' => $d->getID(), 'items_id' => 0]);
                $link->removeInfoComRelatedToOrder($class, (int) $g['id']);
                $order->addHistory('PluginOrderOrder', '', __('Item unlink form order', 'order') . ' : ' . self::assetName($class, (int) $g['id']) . ' — assistant IA', $order->getID());
            }
            if (class_exists($class) && is_subclass_of($class, CommonDBTM::class)) {
                $item = new $class();
                if ($item->getFromDB((int) $g['id']) && $item->can((int) $g['id'], DELETE)) {
                    $item->delete(['id' => (int) $g['id']]);
                    $trashed[] = $item->getNameID();
                }
            }
        }
        foreach ((array) $op['details'] as $id) {
            $link->cancelReception((int) $id);
        }
        \PluginOrderReception::updateDelivryStatus($order->getID());
        $order->getFromDB($order->getID());
        if ((int) $order->fields['plugin_order_orderstates_id'] !== (int) $op['state']) {
            self::execStateRestore(['id' => $order->getID(), 'state' => (int) $op['state']]);
            $order->getFromDB($order->getID());
        }
        return ['résultat' => ['résultat' => 'réception annulée', 'matériel_mis_à_la_corbeille' => $trashed, 'commande' => self::summary($order->fields)], 'état' => [$order]];
    }

    private static function previewBill(array $op): array
    {
        $order = self::loadOrder((int) $op['id'], UPDATE);
        if (!self::canBill()) {
            throw new ToolException('Ton profil ne permet pas de créer des factures (droit « Facture » du plugin Commandes).');
        }
        if ($order->isDraft() || $order->isWaitingForApproval() || $order->isCanceled()) {
            throw new ToolException('Une facture se rattache à une commande validée, livrée ou en cours de livraison.');
        }
        $details = self::checkDetails($order, (array) $op['details'], null, 'facturer');
        $input = (array) $op['input'];
        $bill = new \PluginOrderBill();
        $probe = $input + ['entities_id' => $order->getEntityID()];
        if (!$bill->can(-1, CREATE, $probe)) {
            throw new ToolException('Création de facture refusée dans l\'entité de la commande.');
        }
        $already = array_filter($details, fn($d) => (int) $d['plugin_order_bills_id'] > 0);
        $out = ['action' => __('record a bill for the order', 'glpimcp'), 'type' => \PluginOrderBill::getTypeName(1), 'objet' => $order->getName() . ' (#' . $order->getID() . ')',
            'facture' => [
                'Numéro' => $input['number'], 'Nom' => $input['name'], 'Date' => $input['billdate'] ?? null, 'Montant' => $input['value'],
                'État' => \PluginOrderBillState::getState((int) $input['plugin_order_billstates_id']),
                'Type' => (int) ($input['plugin_order_billtypes_id'] ?? 0) ? Dropdown::getDropdownName('glpi_plugin_order_billtypes', (int) $input['plugin_order_billtypes_id']) : null,
                'Fournisseur' => Dropdown::getDropdownName('glpi_suppliers', (int) $order->fields['suppliers_id']),
            ],
            'unités_facturées' => self::countByRef($details)];
        if ($already) {
            $out['attention'] = count($already) . ' unité(s) déjà rattachée(s) à une autre facture : elles passeront sur celle-ci.';
        }
        if (self::config()->canAddBillDetails()) {
            $out['matériel'] = 'le numéro de facture sera reporté dans les informations financières du matériel lié (configuration du plugin)';
        }
        return $out;
    }

    private static function execBill(array $op): array
    {
        $order = self::loadOrder((int) $op['id'], UPDATE);
        $details = self::checkDetails($order, (array) $op['details'], null, 'facturer');
        $input = (array) $op['input'] + [
            'entities_id' => $order->getEntityID(), 'is_recursive' => (int) $order->fields['is_recursive'],
            'suppliers_id' => (int) $order->fields['suppliers_id'], 'plugin_order_orders_id' => $order->getID(),
        ];
        $old_state = (int) $order->fields['plugin_order_orderstates_id'];
        $old_billstate = (int) $order->fields['plugin_order_billstates_id'];
        $bill = new \PluginOrderBill();
        $bid = $bill->add($input);
        if (!$bid) {
            throw new ToolException('Le plugin Commandes a refusé la facture.', ['messages_glpi' => Items::flushMessages()]);
        }
        $bill->getFromDB($bid);
        $previous = [];
        $d = new \PluginOrderOrder_Item();
        foreach ($details as $id => $f) {
            $previous[$id] = ['plugin_order_bills_id' => (int) $f['plugin_order_bills_id'], 'plugin_order_billstates_id' => (int) $f['plugin_order_billstates_id']];
            $d->update(['id' => $id, 'plugin_order_bills_id' => $bid, 'plugin_order_billstates_id' => (int) $bill->fields['plugin_order_billstates_id']]);
            if (self::config()->canAddBillDetails() && (int) $f['items_id'] > 0) {
                $ic = new \Infocom();
                if ($ic->getFromDBforDevice((string) $f['itemtype'], (int) $f['items_id']) && $ic->can($ic->getID(), UPDATE)) {
                    $ic->update(['id' => $ic->getID(), 'bill' => $bill->fields['number'], 'warranty_date' => $bill->fields['billdate']]);
                }
            }
        }
        \PluginOrderOrder::updateBillState($order->getID());
        $order->getFromDB($order->getID());
        return [
            'résultat' => ['résultat' => 'facture enregistrée', 'facture' => ['id' => $bid, 'numéro' => $bill->fields['number'], 'url' => Items::url($bill)],
                'commande' => self::summary($order->fields)],
            'undo' => [['op' => self::OP, 'action' => 'bill_cancel', 'itemtype' => 'PluginOrderOrder', 'id' => $order->getID(), 'bill' => $bid, 'previous' => $previous,
                'state' => $old_state, 'billstate' => $old_billstate,
                '_label' => 'supprimer la facture ' . $bill->fields['number'] . ' et détacher ses lignes']],
            'état' => [$order, $bill],
        ];
    }

    private static function execBillCancel(array $op): array
    {
        $order = self::loadOrder((int) $op['id'], UPDATE);
        $d = new \PluginOrderOrder_Item();
        foreach ((array) $op['previous'] as $id => $prev) {
            if ($d->getFromDB((int) $id) && $d->belongsToOrder($order->getID())) {
                $d->update(['id' => (int) $id] + $prev);
            }
        }
        $bill = new \PluginOrderBill();
        if ($bill->getFromDB((int) $op['bill'])) {
            $bill->delete(['id' => (int) $op['bill']], true);
        }
        \PluginOrderOrder::updateBillState($order->getID());
        $order->getFromDB($order->getID());
        if (isset($op['state']) && (int) $order->fields['plugin_order_orderstates_id'] !== (int) $op['state']) {
            // « Payée » n'est pas défait par le plugin quand une facture disparaît
            self::execStateRestore(['id' => $order->getID(), 'state' => (int) $op['state']]);
            $order->getFromDB($order->getID());
        }
        return ['résultat' => ['résultat' => 'facture supprimée', 'commande' => self::summary($order->fields)], 'état' => [$order]];
    }

    /** Recréation d'une ligne retirée (annulation) */
    public static function execLinesRestore(array $op): array
    {
        $order = self::loadOrder((int) $op['id'], UPDATE);
        $d = new \PluginOrderOrder_Item();
        $fields = (array) $op['fields'];
        $fields['plugin_order_orders_id'] = $order->getID();
        if (!$d->add($fields)) {
            throw new ToolException('Recréation de la ligne refusée.');
        }
        $order->getFromDB($order->getID());
        return ['résultat' => ['résultat' => 'ligne recréée', 'commande' => self::summary($order->fields)], 'état' => [$order]];
    }

    // ------------------------------------------------- rattachement de matériel existant

    /** Types que le plugin rattache par une autre voie (licences, consommables, cartouches, contrats) */
    public const LINK_UNSUPPORTED = ['SoftwareLicense', 'ConsumableItem', 'CartridgeItem', 'Contract', 'PluginOrderOther', 'PluginOrderReferenceFree', ''];

    /** Champs financiers que le plugin écrase en rattachant un matériel à une ligne */
    private const INFOCOM_FIELDS = [
        'order_number' => 'N° de commande', 'delivery_number' => 'N° de bon de livraison', 'budgets_id' => 'Budget',
        'suppliers_id' => 'Fournisseur', 'value' => 'Valeur', 'order_date' => 'Date de commande', 'buy_date' => 'Date d\'achat',
        'delivery_date' => 'Date de livraison', 'warranty_date' => 'Début de garantie', 'inventory_date' => 'Date d\'inventaire',
        'bill' => 'Facture', 'immo_number' => 'N° d\'immobilisation',
        'warranty_duration' => 'Durée de garantie (mois)', 'warranty_info' => 'Informations de garantie',
    ];

    /**
     * Matériel existant désigné par identifiant, numéro de série, numéro d'inventaire ou nom exact, parmi les types attendus.
     *
     * @param string[] $types
     * @return CommonDBTM
     */
    public static function findAsset(array $spec, array $types): CommonDBTM
    {
        global $DB;
        if (!empty($spec['itemtype'])) {
            $types = array_values(array_intersect($types, [(string) $spec['itemtype']])) ?: throw new ToolException(
                'Type « ' . $spec['itemtype'] . ' » absent des lignes de la commande (types commandés : ' . implode(', ', $types) . ').'
            );
        }
        $found = [];
        foreach ($types as $type) {
            if (!class_exists($type) || !is_subclass_of($type, CommonDBTM::class)) {
                continue;
            }
            $item = new $type();
            $table = $item::getTable();
            $base = ['is_deleted' => 0, 'is_template' => 0] + getEntitiesRestrictCriteria($table, '', '', $item->maybeRecursive());
            foreach (['id' => 'id', 'serial' => 'serial', 'otherserial' => 'otherserial', 'name' => 'name'] as $arg => $field) {
                if (!isset($spec[$arg]) || trim((string) $spec[$arg]) === '' || !$DB->fieldExists($table, $field)) {
                    continue;
                }
                foreach ($DB->request(['SELECT' => 'id', 'FROM' => $table, 'WHERE' => $base + [$field => $arg === 'id' ? (int) $spec[$arg] : trim((string) $spec[$arg])], 'LIMIT' => 3]) as $r) {
                    $found[$type . ':' . $r['id']] = [$type, (int) $r['id']];
                }
                break;
            }
        }
        $desc = implode(', ', array_map(fn($k) => $k . ' ' . $spec[$k], array_filter(['id', 'serial', 'otherserial', 'name'], fn($k) => !empty($spec[$k]))));
        if (count($found) !== 1) {
            throw new ToolException(count($found) ? "Plusieurs matériels correspondent à « {$desc} » : précise le type ou l'identifiant."
                : "Aucun matériel trouvé pour « {$desc} » parmi les types commandés (" . implode(', ', array_map([self::class, 'itemtypeLabel'], $types)) . ') dans tes entités.');
        }
        [$type, $id] = array_values($found)[0];
        $item = new $type();
        $item->getFromDB($id);
        if (!$item->can($id, UPDATE)) {
            throw new ToolException('Ton profil ne permet pas de modifier « ' . $item->getName() . ' » : rattachement impossible.');
        }
        return $item;
    }

    /** Infocom d'un matériel (pour l'état enregistré au journal : détection des conflits à l'annulation) */
    private static function infocom(string $itemtype, int $items_id): ?\Infocom
    {
        $ic = new \Infocom();
        return $ic->getFromDBforDevice($itemtype, $items_id) ? $ic : null;
    }

    /**
     * Annulation : les informations financières doivent être celles laissées par l'action IA.
     * Modifiées depuis (par quelqu'un, ou entre l'aperçu de l'annulation et sa confirmation) : conflit, rien n'est écrasé.
     */
    private static function assertInfocomUnchanged(string $itemtype, int $items_id, array $after): void
    {
        if ($after === []) {
            return;
        }
        $now = self::infocomSnapshot($itemtype, $items_id) ?? [];
        $changed = [];
        foreach ($after as $f => $v) {
            if ((string) ($now[$f] ?? '') !== (string) ($v ?? '')) {
                $changed[] = self::INFOCOM_FIELDS[$f] ?? $f;
            }
        }
        if ($changed !== []) {
            throw new ToolException('Conflit : les informations financières de « ' . self::assetName($itemtype, $items_id) . ' » ont été modifiées depuis l\'action IA ('
                . implode(', ', $changed) . '). L\'annuler écraserait ces modifications : rien n\'a été changé.');
        }
    }

    private static function infocomSnapshot(string $itemtype, int $items_id): ?array
    {
        $ic = new \Infocom();
        return $ic->getFromDBforDevice($itemtype, $items_id) ? $ic->fields : null;
    }

    /** Ce que le plugin écrira dans les informations financières du matériel (generateInfoComRelatedToOrder) */
    private static function infocomPlanned(\PluginOrderOrder $order, array $detail, ?string $delivery_date, ?string $delivery_number): array
    {
        $bill = '';
        $warranty = null;
        if (self::config()->canAddBillDetails() && (int) $detail['plugin_order_bills_id']) {
            $b = new \PluginOrderBill();
            if ($b->getFromDB((int) $detail['plugin_order_bills_id'])) {
                $bill = (string) $b->fields['number'];
                $warranty = $b->fields['billdate'];
            }
        }
        return [
            'order_number' => $order->fields['num_order'], 'delivery_number' => $delivery_number ?? $detail['delivery_number'],
            'budgets_id' => (int) $order->fields['budgets_id'], 'suppliers_id' => (int) $order->fields['suppliers_id'],
            'value' => (float) $detail['price_discounted'], 'order_date' => $order->fields['order_date'], 'buy_date' => $order->fields['order_date'],
            'delivery_date' => $delivery_date ?? $detail['delivery_date'], 'warranty_date' => $warranty, 'inventory_date' => null,
        ] + ($bill !== '' ? ['bill' => $bill] : []);
    }

    private static function infocomValue(string $field, mixed $v): mixed
    {
        if ($v === null || $v === '' || $v === 'NULL' || (in_array($field, ['budgets_id', 'suppliers_id'], true) && (int) $v === 0)) {
            return null;
        }
        return match ($field) {
            'budgets_id'   => Dropdown::getDropdownName('glpi_budgets', (int) $v),
            'suppliers_id' => Dropdown::getDropdownName('glpi_suppliers', (int) $v),
            'value'        => round((float) $v, 2) ?: null,
            default        => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}/', $v) ? substr($v, 0, 10) : $v,
        };
    }

    /** Paires ligne de commande ↔ matériel vérifiées sur l'état actuel */
    private static function checkPairs(\PluginOrderOrder $order, array $pairs, bool $receive): array
    {
        $link = new \PluginOrderLink();
        $seen = [];
        $out = [];
        foreach ($pairs as $i => $p) {
            $n = $i + 1;
            $d = new \PluginOrderOrder_Item();
            if (!$d->getFromDB((int) $p['detail']) || !$d->belongsToOrder($order->getID())) {
                throw new ToolException("Rattachement {$n} : ligne absente de la commande.");
            }
            if ((int) $d->fields['items_id'] > 0) {
                throw new ToolException("Rattachement {$n} : cette unité est déjà liée à un matériel.");
            }
            if ((int) $d->fields['states_id'] !== \PluginOrderOrder::ORDER_DEVICE_DELIVRED && !$receive) {
                throw new ToolException("Rattachement {$n} : unité pas encore reçue (le plugin ne lie que du matériel reçu). Ajoute receive: true pour la réceptionner en même temps.");
            }
            $type = (string) $p['itemtype'];
            if ($type !== (string) $d->fields['itemtype'] || in_array($type, self::LINK_UNSUPPORTED, true)) {
                throw new ToolException("Rattachement {$n} : type de matériel différent de la ligne, ou type rattaché depuis GLPI (licences, consommables, contrats).");
            }
            $item = new $type();
            if (!$item->getFromDB((int) $p['items_id']) || !empty($item->fields['is_deleted']) || !$item->can((int) $p['items_id'], UPDATE)) {
                throw new ToolException("Rattachement {$n} : matériel introuvable, à la corbeille ou non modifiable avec ton profil.");
            }
            if ($line = $link->isItemLinkedToOrder($type, (int) $p['items_id'])) {
                $other = new \PluginOrderOrder_Item();
                $other->getFromDB((int) $line);
                throw new ToolException("Rattachement {$n} : « " . $item->getName() . ' » est déjà lié à la commande « '
                    . Dropdown::getDropdownName('glpi_plugin_order_orders', (int) $other->fields['plugin_order_orders_id']) . ' ».');
            }
            $key = $type . ':' . (int) $p['items_id'];
            if (isset($seen[$key]) || isset($seen['d' . (int) $p['detail']])) {
                throw new ToolException("Rattachement {$n} : même matériel ou même unité demandés deux fois.");
            }
            $seen[$key] = $seen['d' . (int) $p['detail']] = true;
            $out[] = ['detail' => $d, 'item' => $item];
        }
        if ($out === []) {
            throw new ToolException('Aucun matériel à rattacher.');
        }
        return $out;
    }

    private static function previewLink(array $op): array
    {
        $order = self::loadOrder((int) $op['id'], UPDATE);
        $receive = !empty($op['receive']);
        if ($receive && !self::canDeliver()) {
            throw new ToolException('Ton profil ne permet pas de réceptionner (droit « Commandes » : prendre livraison).');
        }
        if (!$order->isApproved() && !$order->isPartiallyDelivered() && !$order->isDelivered() && !$order->isPaid()) {
            throw new ToolException('Le matériel se rattache à une commande validée, en cours de livraison, livrée ou payée.');
        }
        $rows = [];
        foreach (self::checkPairs($order, (array) $op['pairs'], $receive) as $pair) {
            /** @var \PluginOrderOrder_Item $d */
            $d = $pair['detail'];
            $item = $pair['item'];
            $needs = (int) $d->fields['states_id'] !== \PluginOrderOrder::ORDER_DEVICE_DELIVRED;
            $before = self::infocomSnapshot($item->getType(), $item->getID()) ?? [];
            $planned = self::infocomPlanned($order, $d->fields, $needs ? $op['delivery_date'] : null, $needs ? $op['delivery_number'] : null);
            if (!empty($op['warranty'])) {
                self::assertWarrantyRight();
                $fields = $d->fields;
                if ($needs) {
                    $fields['delivery_date'] = $op['delivery_date'];
                }
                $planned = self::warrantyFields($op['warranty'], self::warrantyDate($op['warranty'], $order, $fields)) + $planned;
            }
            $changes = [];
            $lost = [];
            foreach ($planned as $f => $v) {
                $old = self::infocomValue($f, $before[$f] ?? null);
                $new = self::infocomValue($f, $v);
                if ((string) $old !== (string) $new) {
                    $changes[self::INFOCOM_FIELDS[$f]] = ['avant' => $old, 'après' => $new];
                    if ($old !== null && $new === null) {
                        $lost[] = self::INFOCOM_FIELDS[$f];
                    }
                }
            }
            $row = [
                'matériel'  => self::itemtypeLabel($item->getType()) . ' « ' . $item->getName() . ' » #' . $item->getID()
                    . (!empty($item->fields['serial']) ? ' (n° de série ' . $item->fields['serial'] . ')' : ''),
                'entité'    => Dropdown::getDropdownName('glpi_entities', $item->getEntityID()),
                'ligne'     => Dropdown::getDropdownName('glpi_plugin_order_references', (int) $d->fields['plugin_order_references_id']) . ' (unité #' . $d->getID() . ')',
                'réception' => $needs ? 'réceptionnée en même temps' : 'déjà reçue le ' . $d->fields['delivery_date'],
                'informations_financières' => $changes ?: '(inchangées)',
            ];
            if ($lost) {
                $row['attention'] = 'le plugin vide : ' . implode(', ', $lost) . ' (valeur précédente remise si on annule)';
            }
            $rows[] = $row;
        }
        return ['action' => __('link existing items to the order', 'glpimcp'), 'type' => \PluginOrderOrder::getTypeName(1),
            'objet' => $order->getName() . ' (#' . $order->getID() . ')', 'rattachements' => $rows];
    }

    private static function execLink(array $op): array
    {
        $order = self::loadOrder((int) $op['id'], UPDATE);
        $receive = !empty($op['receive']);
        $old_state = (int) $order->fields['plugin_order_orderstates_id'];
        $link = new \PluginOrderLink();
        $reception = new \PluginOrderReception();
        $undo_pairs = [];
        $states = [];
        $done = [];
        foreach (self::checkPairs($order, (array) $op['pairs'], $receive) as $pair) {
            $d = $pair['detail'];
            $item = $pair['item'];
            $received = false;
            if ((int) $d->fields['states_id'] !== \PluginOrderOrder::ORDER_DEVICE_DELIVRED) {
                $reception->receptionOneItem($d->getID(), $order->getID(), $op['delivery_date'], (string) $op['delivery_number'], 0);
                $received = true;
            }
            $snapshot = self::infocomSnapshot($item->getType(), $item->getID());
            $link->createLinkWithItem($d->getID(), $item->getID(), $item->getType(), $order->getID(), $item->getEntityID(), 0, true, false);
            $d->getFromDB($d->getID());
            if ((int) $d->fields['items_id'] !== $item->getID()) {
                throw new ToolException('Le plugin Commandes a refusé de lier « ' . $item->getName() . ' ».', ['messages_glpi' => Items::flushMessages()]);
            }
            if (!empty($op['warranty'])) {
                self::applyWarranty($item->getType(), $item->getID(), $item->getEntityID(), $op['warranty'], self::warrantyDate($op['warranty'], $order, $d->fields));
            }
            $after = array_intersect_key(self::infocomSnapshot($item->getType(), $item->getID()) ?? [], self::INFOCOM_FIELDS);
            $undo_pairs[] = ['detail' => $d->getID(), 'itemtype' => $item->getType(), 'items_id' => $item->getID(), 'infocom' => $snapshot, 'received' => $received, 'after' => $after];
            if ($ic = self::infocom($item->getType(), $item->getID())) {
                $states[] = $ic;
            }
            $done[] = self::itemtypeLabel($item->getType()) . ' « ' . $item->getName() . ' » #' . $item->getID() . ($received ? ' (réceptionné)' : '');
        }
        \PluginOrderReception::updateDelivryStatus($order->getID());
        $order->getFromDB($order->getID());
        return [
            'résultat' => ['résultat' => count($done) . ' matériel(s) rattaché(s)', 'matériels' => $done, 'commande' => self::summary($order->fields)],
            'undo' => [['op' => self::OP, 'action' => 'link_cancel', 'itemtype' => 'PluginOrderOrder', 'id' => $order->getID(), 'pairs' => $undo_pairs, 'state' => $old_state]],
            'état' => [$order, ...$states],
        ];
    }

    private static function execLinkCancel(array $op): array
    {
        $order = self::loadOrder((int) $op['id'], UPDATE);
        $link = new \PluginOrderLink();
        $d = new \PluginOrderOrder_Item();
        $done = [];
        foreach ((array) $op['pairs'] as $p) {
            if (!$d->getFromDB((int) $p['detail']) || !$d->belongsToOrder($order->getID()) || (int) $d->fields['items_id'] !== (int) $p['items_id']) {
                continue;
            }
            // Détacher d'abord : le plugin refuse de modifier l'Infocom d'un matériel encore lié à une commande
            $d->update(['id' => $d->getID(), 'items_id' => 0]);
            $ic = new \Infocom();
            if ($ic->getFromDBforDevice((string) $p['itemtype'], (int) $p['items_id'])) {
                if (is_array($p['infocom'])) {
                    $restore = array_intersect_key($p['infocom'], self::INFOCOM_FIELDS + ['entities_id' => 1, 'is_recursive' => 1]);
                    foreach ($restore as $k => $v) {
                        if ($v === null) {
                            $restore[$k] = 'NULL';
                        }
                    }
                    $ic->update(['id' => $ic->getID(), '_no_warning' => true] + $restore);
                } else {
                    $ic->delete(['id' => $ic->getID()], true);
                }
            }
            if (!empty($p['received'])) {
                $link->cancelReception((int) $p['detail']);
            }
            $order->addHistory('PluginOrderOrder', '', __('Item unlink form order', 'order') . ' : ' . self::assetName((string) $p['itemtype'], (int) $p['items_id']) . ' — assistant IA', $order->getID());
            $done[] = self::assetName((string) $p['itemtype'], (int) $p['items_id']);
        }
        \PluginOrderReception::updateDelivryStatus($order->getID());
        $order->getFromDB($order->getID());
        if ((int) $order->fields['plugin_order_orderstates_id'] !== (int) $op['state']) {
            self::execStateRestore(['id' => $order->getID(), 'state' => (int) $op['state']]);
            $order->getFromDB($order->getID());
        }
        return ['résultat' => ['résultat' => 'matériel détaché', 'matériels' => $done, 'commande' => self::summary($order->fields)], 'état' => [$order]];
    }

    // ---------------------------------------------------------------- garanties

    /**
     * Garantie demandée : durée en mois (-1 = à vie, comme GLPI), début (livraison, facture, commande ou date), informations.
     *
     * @return array{months: ?int, start: ?string, info: ?string}|null
     */
    public static function warrantySpec(array $args): ?array
    {
        $months = $args['warranty_months'] ?? null;
        $start = isset($args['warranty_start']) ? trim((string) $args['warranty_start']) : null;
        $info = isset($args['warranty_info']) ? trim((string) $args['warranty_info']) : null;
        if (($months === null || $months === '') && !$start && ($info === null || $info === '')) {
            return null;
        }
        if ($months !== null && $months !== '') {
            $months = (int) $months;
            if ($months !== -1 && ($months < 0 || $months > 240)) {
                throw new ToolException('Durée de garantie en mois : entre 0 et 240, ou -1 pour une garantie à vie.');
            }
        } else {
            $months = null;
        }
        if ($start) {
            if (!in_array($start, ['livraison', 'facture', 'commande'], true)) {
                $start = self::date($start, 'warranty_start');
            }
        }
        return ['months' => $months, 'start' => $start ?: null, 'info' => $info !== '' ? $info : null];
    }

    public static function assertWarrantyRight(): void
    {
        if (!Session::haveRight('infocom', UPDATE)) {
            throw new ToolException('Ton profil ne permet pas de modifier les informations financières (droit « Gestion financière »), donc pas les garanties.');
        }
    }

    /** Date de début de garantie pour une unité de commande, selon la règle choisie */
    public static function warrantyDate(array $spec, \PluginOrderOrder $order, array $detail): ?string
    {
        $start = $spec['start'] ?? null;
        if ($start === null) {
            return null;
        }
        $date = match ($start) {
            'livraison' => $detail['delivery_date'] ?? null,
            'commande'  => $order->fields['order_date'] ?? null,
            'facture'   => (function () use ($detail) {
                $b = new \PluginOrderBill();
                return (int) ($detail['plugin_order_bills_id'] ?? 0) && $b->getFromDB((int) $detail['plugin_order_bills_id']) ? $b->fields['billdate'] : null;
            })(),
            default     => $start,
        };
        return $date ? substr((string) $date, 0, 10) : null;
    }

    /** Champs de l'Infocom écrits pour cette garantie */
    public static function warrantyFields(array $spec, ?string $date): array
    {
        $out = [];
        if (($spec['start'] ?? null) !== null && $date !== null) {
            $out['warranty_date'] = $date;
        }
        if (($spec['months'] ?? null) !== null) {
            $out['warranty_duration'] = (int) $spec['months'];
        }
        if (($spec['info'] ?? null) !== null) {
            $out['warranty_info'] = $spec['info'];
        }
        return $out;
    }

    public static function applyWarranty(string $itemtype, int $items_id, int $entity, array $spec, ?string $date): void
    {
        $fields = self::warrantyFields($spec, $date);
        if ($fields === []) {
            return;
        }
        $ic = new \Infocom();
        if ($ic->getFromDBforDevice($itemtype, $items_id)) {
            $ok = $ic->update(['id' => $ic->getID(), '_no_warning' => true] + $fields);
        } else {
            $ok = (bool) $ic->add(['itemtype' => $itemtype, 'items_id' => $items_id, 'entities_id' => $entity, '_no_warning' => true] + $fields);
        }
        if (!$ok) {
            throw new ToolException('Garantie refusée par GLPI pour ' . self::assetName($itemtype, $items_id) . '.', ['messages_glpi' => Items::flushMessages()]);
        }
    }

    public static function warrantyText(array $spec): string
    {
        $parts = [];
        if (($spec['months'] ?? null) !== null) {
            $parts[] = (int) $spec['months'] === -1 ? 'à vie' : (int) $spec['months'] . ' mois';
        }
        if (($spec['start'] ?? null) !== null) {
            $parts[] = 'à partir ' . match ($spec['start']) {
                'livraison' => 'de la date de livraison',
                'facture'   => 'de la date de facture (si l\'unité est facturée)',
                'commande'  => 'de la date de commande',
                default     => 'du ' . $spec['start'],
            };
        } else {
            $parts[] = 'date de début inchangée';
        }
        if (($spec['info'] ?? null) !== null) {
            $parts[] = '« ' . $spec['info'] . ' »';
        }
        return implode(', ', $parts);
    }

    /** Garantie actuelle d'un matériel, lisible : « 36 mois du 2026-11-12 au 2029-11-12 » */
    public static function warrantyResult(string $itemtype, int $items_id): string
    {
        $ic = new \Infocom();
        if (!$ic->getFromDBforDevice($itemtype, $items_id)) {
            return 'aucune';
        }
        $start = $ic->fields['warranty_date'];
        $months = (int) $ic->fields['warranty_duration'];
        if ($months === -1) {
            return 'à vie' . ($start ? ' depuis le ' . $start : '');
        }
        if (!$start || $months <= 0) {
            return trim(($months > 0 ? $months . ' mois, ' : '') . ($start ? 'début le ' . $start : 'sans date de début'));
        }
        return $months . ' mois, du ' . $start . ' au ' . date('Y-m-d', strtotime($start . " +{$months} months"));
    }

    private static function warrantyItems(array $op): array
    {
        $out = [];
        foreach ((array) $op['items'] as $i => $it) {
            $type = (string) $it['itemtype'];
            if (!class_exists($type) || !is_subclass_of($type, CommonDBTM::class)) {
                throw new ToolException('Matériel ' . ($i + 1) . ' : type inconnu.');
            }
            $item = new $type();
            if (!$item->getFromDB((int) $it['items_id']) || !$item->can((int) $it['items_id'], UPDATE)) {
                throw new ToolException('Matériel ' . ($i + 1) . ' : introuvable ou non modifiable avec ton profil.');
            }
            $out[] = ['item' => $item, 'spec' => $it];
        }
        if ($out === []) {
            throw new ToolException('Aucun matériel concerné.');
        }
        return $out;
    }

    private static function previewWarranty(array $op): array
    {
        $order = self::loadOrder((int) $op['id'], READ);
        self::assertWarrantyRight();
        $rows = [];
        foreach (self::warrantyItems($op) as ['item' => $item, 'spec' => $it]) {
            $before = self::infocomSnapshot($item->getType(), $item->getID()) ?? [];
            $changes = [];
            foreach (self::warrantyFields($it, $it['date'] ?? null) as $f => $v) {
                $old = self::infocomValue($f, $before[$f] ?? null);
                if ((string) $old !== (string) $v) {
                    $changes[self::INFOCOM_FIELDS[$f]] = ['avant' => $old, 'après' => $v];
                }
            }
            $rows[] = ['matériel' => self::itemtypeLabel($item->getType()) . ' « ' . $item->getName() . ' » #' . $item->getID(),
                'garantie_actuelle' => self::warrantyResult($item->getType(), $item->getID()), 'changements' => $changes ?: '(inchangée)'];
        }
        return ['action' => __('set the warranty of items from the order', 'glpimcp'), 'type' => \Infocom::getTypeName(1),
            'objet' => $order->getName() . ' (#' . $order->getID() . ')', 'matériels' => $rows];
    }

    private static function execWarranty(array $op): array
    {
        $order = self::loadOrder((int) $op['id'], READ);
        $snapshots = [];
        $states = [];
        $done = [];
        foreach (self::warrantyItems($op) as ['item' => $item, 'spec' => $it]) {
            $snap = self::infocomSnapshot($item->getType(), $item->getID());
            $snapshots[] = ['itemtype' => $item->getType(), 'items_id' => $item->getID(),
                'before' => $snap ? array_intersect_key($snap, array_flip(['warranty_date', 'warranty_duration', 'warranty_info'])) : null];
            self::applyWarranty($item->getType(), $item->getID(), $item->getEntityID(), $it, $it['date'] ?? null);
            $snapshots[array_key_last($snapshots)]['after'] = array_intersect_key(self::infocomSnapshot($item->getType(), $item->getID()) ?? [],
                array_flip(['warranty_date', 'warranty_duration', 'warranty_info']));
            if ($ic = self::infocom($item->getType(), $item->getID())) {
                $states[] = $ic;
            }
            $done[] = $item->getName() . ' : ' . self::warrantyResult($item->getType(), $item->getID());
        }
        return [
            'résultat' => ['résultat' => count($done) . ' garantie(s) renseignée(s)', 'garanties' => $done],
            'undo' => [['op' => self::OP, 'action' => 'warranty_restore', 'itemtype' => 'PluginOrderOrder', 'id' => $order->getID(), 'items' => $snapshots]],
            'état' => [$order, ...$states],
        ];
    }

    private static function execWarrantyRestore(array $op): array
    {
        $order = self::loadOrder((int) $op['id'], READ);
        $done = [];
        foreach ((array) $op['items'] as $it) {
            $ic = new \Infocom();
            if (!$ic->getFromDBforDevice((string) $it['itemtype'], (int) $it['items_id'])) {
                continue;
            }
            $before = is_array($it['before']) ? $it['before'] : ['warranty_date' => null, 'warranty_duration' => 0, 'warranty_info' => ''];
            foreach ($before as $k => $v) {
                if ($v === null) {
                    $before[$k] = 'NULL';
                }
            }
            $ic->update(['id' => $ic->getID(), '_no_warning' => true] + $before);
            $done[] = self::assetName((string) $it['itemtype'], (int) $it['items_id']);
        }
        return ['résultat' => ['résultat' => 'garanties précédentes remises', 'matériels' => $done], 'état' => [$order]];
    }
}
