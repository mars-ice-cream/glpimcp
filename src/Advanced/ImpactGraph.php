<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced;

use GlpiPlugin\Glpimcp\Mcp\ToolException;

/**
 * Graphe de dépendances (Analyse d'impact GLPI) : liens déduits des données, points manquants, rendu Mermaid.
 * Un élément est désigné par [itemtype, id] ; sa clé est « itemtype#id ».
 */
final class ImpactGraph
{
    public const NETWORK_TYPES = ['NetworkEquipment'];
    public const SERVER_WORDS = ['serveur', 'server', 'srv', 'hyperviseur', 'hypervisor', 'nas', 'esx', 'proxmox'];
    public const ALIASES = ['switch' => 'NetworkEquipment', 'ordinateur' => 'Computer', 'pc' => 'Computer', 'serveur' => 'Computer', 'application' => 'Appliance',
        'applicatif' => 'Appliance', 'imprimante' => 'Printer', 'baie' => 'Rack', 'écran' => 'Monitor', 'ecran' => 'Monitor', 'base' => 'DatabaseInstance',
        'vm' => 'Computer', 'box' => 'NetworkEquipment', 'routeur' => 'NetworkEquipment', 'pare-feu' => 'NetworkEquipment', 'firewall' => 'NetworkEquipment'];

    public array $enabled = [];
    /** @var array<string, array> clé → ligne exportée */
    public array $nodes = [];
    private array $loaded = [];
    /** @var array<string, array{src: array, imp: array, why: string}> */
    public array $edges = [];
    public array $questions = [];
    public array $skipped = [];
    public array $existing = [];

    public function __construct(public Socle $socle)
    {
        $this->enabled = array_flip((array) ($socle->facts()['types_analyse_impact'] ?? []));
    }

    public static function k(array $ref): string
    {
        return $ref[0] . '#' . $ref[1];
    }

    public static function same(array $a, array $b): bool
    {
        return $a[0] === $b[0] && (string) $a[1] === (string) $b[1];
    }

    public static function canonicalType(mixed $t): string
    {
        $t = trim((string) ($t ?? ''));
        return self::ALIASES[mb_strtolower($t, 'UTF-8')] ?? $t;
    }

    // ------------------------------------------------------------------ éléments visibles

    public function loadType(string $t): void
    {
        if (isset($this->loaded[$t])) {
            return;
        }
        $this->loaded[$t] = true;
        $fields = ['name', 'entities_id', 'locations_id', 'states_id'];
        if ($t === 'Computer') {
            array_push($fields, 'uuid', 'serial', 'computertypes_id');
        }
        if ($t === 'DatabaseInstance') {
            array_push($fields, 'itemtype', 'items_id', 'is_onbackup');
        }
        try {
            $rows = $this->socle->exportAll($t, $fields);
        } catch (ToolException) {
            return;
        }
        foreach ($rows as $r) {
            $this->nodes[$t . '#' . (int) $r['id']] = $r + ['_ref' => [$t, (int) $r['id']]];
        }
    }

    /** @return array<string, array> clé → ligne, pour un type */
    public function nodesOf(string $t): array
    {
        $this->loadType($t);
        return array_filter($this->nodes, fn($n) => $n['_ref'][0] === $t);
    }

    public function visible(array $ref): bool
    {
        $this->loadType($ref[0]);
        return isset($this->nodes[self::k($ref)]);
    }

    public function name(array $ref): string
    {
        $n = $this->nodes[self::k($ref)] ?? null;
        return $n ? (string) $n['name'] : "{$ref[0]} {$ref[1]}";
    }

    public function label(array $ref): string
    {
        return $this->visible($ref) ? sprintf('« %s » (%s #%s)', $this->name($ref), Common::typeLabel($ref[0]), $ref[1]) : "{$ref[0]} #{$ref[1]}";
    }

    public function refJson(array $ref): array
    {
        return ['itemtype' => $ref[0], 'id' => $ref[1], 'nom' => $this->visible($ref) ? $this->name($ref) : null];
    }

    // ------------------------------------------------------------------ collecte

    public function loadExisting(): void
    {
        $this->existing = $this->socle->exportAll('ImpactRelation', ['name', 'itemtype_source', 'items_id_source', 'itemtype_impacted', 'items_id_impacted']);
    }

    public function collect(): self
    {
        $this->loadExisting();
        $this->network();
        $this->cables();
        $this->peripherals();
        $this->vms();
        $this->racks();
        $this->databases();
        $this->appliances();
        $this->gaps();
        return $this;
    }

    private function exp(string $itemtype, array $fields, ?array $filters = null): array
    {
        try {
            return $this->socle->exportAll($itemtype, $fields, $filters);
        } catch (ToolException) {
            return [];
        }
    }

    private function network(): void
    {
        $ports = [];
        foreach ($this->exp('NetworkPort', ['itemtype', 'items_id']) as $p) {
            $ports[(int) $p['id']] = [(string) $p['itemtype'], (int) $p['items_id']];
        }
        foreach ($this->exp('NetworkPort_NetworkPort', ['networkports_id_1', 'networkports_id_2']) as $l) {
            $a = $ports[(int) $l['networkports_id_1']] ?? null;
            $b = $ports[(int) $l['networkports_id_2']] ?? null;
            if ($a && $b) {
                $this->wired($a, $b, 'câble réseau (ports reliés)');
            }
        }
    }

    private function cables(): void
    {
        foreach ($this->exp('Cable', ['name', 'itemtype_endpoint_a', 'items_id_endpoint_a', 'itemtype_endpoint_b', 'items_id_endpoint_b']) as $c) {
            if (Common::t($c['itemtype_endpoint_a'] ?? null) && Common::t($c['itemtype_endpoint_b'] ?? null) && (int) ($c['items_id_endpoint_a'] ?? 0) && (int) ($c['items_id_endpoint_b'] ?? 0)) {
                $this->wired([(string) $c['itemtype_endpoint_a'], (int) $c['items_id_endpoint_a']], [(string) $c['itemtype_endpoint_b'], (int) $c['items_id_endpoint_b']], "câble « {$c['name']} »");
            }
        }
    }

    private static function relSrc(array $r): array
    {
        return [(string) $r['itemtype_source'], (int) $r['items_id_source']];
    }

    private static function relImp(array $r): array
    {
        return [(string) $r['itemtype_impacted'], (int) $r['items_id_impacted']];
    }

    private function knownBetween(array $a, array $b): bool
    {
        foreach ($this->existing as $r) {
            $s = self::relSrc($r);
            $i = self::relImp($r);
            if ((self::same($s, $a) && self::same($i, $b)) || (self::same($s, $b) && self::same($i, $a))) {
                return true;
            }
        }
        return false;
    }

    private function wired(array $a, array $b, string $why): void
    {
        $na = in_array($a[0], self::NETWORK_TYPES, true);
        $nb = in_array($b[0], self::NETWORK_TYPES, true);
        if ($na && !$nb) {
            $this->add($a, $b, $why);
        } elseif ($nb && !$na) {
            $this->add($b, $a, $why);
        } elseif ($na && $nb && !$this->knownBetween($a, $b) && $this->visible($a) && $this->visible($b)) {
            $this->ask('amont_réseau', sprintf('Entre %s et %s (reliés par %s), lequel alimente l\'autre (lequel est en amont, côté cœur de réseau / box) ?', $this->label($a), $this->label($b), $why),
                ['options' => [['source' => $this->refJson($a), 'impacted' => $this->refJson($b)], ['source' => $this->refJson($b), 'impacted' => $this->refJson($a)]]]);
        }
    }

    private function peripherals(): void
    {
        foreach ($this->exp('Glpi\\Asset\\Asset_PeripheralAsset', ['itemtype_asset', 'items_id_asset', 'itemtype_peripheral', 'items_id_peripheral']) as $r) {
            $this->add([(string) $r['itemtype_asset'], (int) $r['items_id_asset']], [(string) $r['itemtype_peripheral'], (int) $r['items_id_peripheral']], 'périphérique branché sur le poste');
        }
    }

    private function vms(): void
    {
        $by_uuid = [];
        foreach ($this->nodesOf('Computer') as $n) {
            if (Common::t($n['uuid'] ?? null)) {
                $by_uuid[strtolower((string) $n['uuid'])] = $n['_ref'];
            }
        }
        foreach ($this->exp('ItemVirtualMachine', ['itemtype', 'items_id', 'name', 'uuid']) as $vm) {
            $u = trim(strtolower((string) ($vm['uuid'] ?? '')));
            if ($u !== '' && isset($by_uuid[$u])) {
                $this->add([(string) $vm['itemtype'], (int) $vm['items_id']], $by_uuid[$u], "machine virtuelle « {$vm['name']} » hébergée");
            }
        }
    }

    private function racks(): void
    {
        foreach ($this->exp('PDU_Rack', ['pdus_id', 'racks_id']) as $r) {
            $this->add(['PDU', (int) $r['pdus_id']], ['Rack', (int) $r['racks_id']], 'PDU alimentant la baie');
        }
        foreach ($this->exp('Item_Rack', ['racks_id', 'itemtype', 'items_id', 'is_reserved']) as $r) {
            if (!(int) ($r['is_reserved'] ?? 0) && $r['itemtype'] !== 'PDU') {
                $this->add(['Rack', (int) $r['racks_id']], [(string) $r['itemtype'], (int) $r['items_id']], 'installé dans la baie');
            }
        }
    }

    private function databases(): void
    {
        foreach ($this->nodesOf('DatabaseInstance') as $inst) {
            $ref = $inst['_ref'];
            if (Common::t($inst['itemtype'] ?? null) && (int) ($inst['items_id'] ?? 0)) {
                $this->add([(string) $inst['itemtype'], (int) $inst['items_id']], $ref, 'instance de base de données hébergée');
            } else {
                $this->ask('hôte_base', sprintf('Sur quel serveur tourne l\'instance de base de données %s ?', $this->label($ref)),
                    ['impacted' => $this->refJson($ref), 'attendu' => 'source = le serveur (Computer)']);
            }
        }
        foreach ($this->exp('Database', ['databaseinstances_id']) as $d) {
            $this->add(['DatabaseInstance', (int) $d['databaseinstances_id']], ['Database', (int) $d['id']], 'base de données de l\'instance');
        }
    }

    private function appliances(): void
    {
        $with_items = [];
        foreach ($this->exp('Appliance_Item', ['appliances_id', 'itemtype', 'items_id']) as $r) {
            $this->add([(string) $r['itemtype'], (int) $r['items_id']], ['Appliance', (int) $r['appliances_id']], 'composant de l\'application');
            $with_items[(int) $r['appliances_id']] = true;
        }
        $related = [];
        foreach ($this->existing as $r) {
            if ($r['itemtype_impacted'] === 'Appliance') {
                $related[(int) $r['items_id_impacted']] = true;
            }
        }
        foreach ($this->nodesOf('Appliance') as $n) {
            $ref = $n['_ref'];
            if (!isset($with_items[$ref[1]]) && !isset($related[$ref[1]])) {
                $this->ask('composants_application', sprintf('Sur quels serveurs / équipements repose l\'application %s ?', $this->label($ref)),
                    ['impacted' => $this->refJson($ref), 'attendu' => 'une ou plusieurs sources (Computer, NetworkEquipment, DatabaseInstance…)']);
            }
        }
    }

    private function gaps(): void
    {
        $linked = [];
        foreach ($this->edges as $e) {
            $linked[self::k($e['src'])] = true;
            $linked[self::k($e['imp'])] = true;
        }
        foreach ($this->existing as $r) {
            $linked[self::k(self::relSrc($r))] = true;
            $linked[self::k(self::relImp($r))] = true;
        }
        $has_network = $this->nodesOf('NetworkEquipment') !== [];
        $locations = [];
        foreach ($this->exp('Location', ['name', 'completename']) as $l) {
            $locations[(int) $l['id']] = Common::t($l['completename'] ?? null) ? $l['completename'] : $l['name'];
        }
        $by_loc = [];
        foreach (['Computer', 'Printer'] as $t) {
            foreach ($this->nodesOf($t) as $key => $n) {
                if (isset($linked[$key]) || $this->isVm($n['_ref'])) {
                    continue;
                }
                $by_loc[(int) ($n['locations_id'] ?? 0)][] = $n['_ref'];
            }
        }
        foreach ($by_loc as $loc => $refs) {
            $where = $loc ? '« ' . ($locations[$loc] ?? "#{$loc}") . ' »' : 'sans lieu';
            $q = $has_network
                ? sprintf('%d équipement(s) %s ne sont reliés à aucun switch dans GLPI. Sur quel équipement réseau sont-ils branchés (le même pour tous ?) ?', count($refs), $where)
                : sprintf('%d équipement(s) %s, mais aucun switch/box n\'est inventorié. Sur quoi sont-ils branchés ? (on peut créer la fiche du switch ou de la box)', count($refs), $where);
            $this->ask('branchement_réseau', $q, ['éléments' => array_map([$this, 'refJson'], array_slice($refs, 0, 50)),
                'attendu' => 'source = l\'équipement réseau (NetworkEquipment) ; impactés = ces éléments']);
        }
        $ctypes = [];
        foreach ($this->exp('ComputerType', ['name']) as $c) {
            $ctypes[(int) $c['id']] = $c['name'];
        }
        $sources = [];
        foreach ($this->edges as $e) {
            $sources[self::k($e['src'])] = true;
        }
        foreach ($this->existing as $r) {
            $sources[self::k(self::relSrc($r))] = true;
        }
        foreach ($this->nodesOf('Computer') as $key => $n) {
            $hay = mb_strtolower($n['name'] . ' ' . ($ctypes[(int) ($n['computertypes_id'] ?? 0)] ?? ''), 'UTF-8');
            $is_server = false;
            foreach (self::SERVER_WORDS as $w) {
                if (str_contains($hay, $w)) {
                    $is_server = true;
                    break;
                }
            }
            if ($is_server && !isset($sources[$key])) {
                $this->ask('services_serveur', sprintf('Le serveur %s ne porte aucun service connu dans GLPI : quelles applications, bases ou partages en dépendent (ex. « ERP », « partage compta ») ?', $this->label($n['_ref'])),
                    ['source' => $this->refJson($n['_ref']), 'attendu' => 'impactés = applications (Appliance, créées si besoin), instances de bases, postes…']);
            }
        }
    }

    private function isVm(array $ref): bool
    {
        foreach ($this->edges as $e) {
            if (self::same($e['imp'], $ref) && str_starts_with($e['why'], 'machine virtuelle')) {
                return true;
            }
        }
        return false;
    }

    public function add(array $src, array $imp, string $why): void
    {
        if (self::same($src, $imp) || !Common::t($src[0]) || !Common::t($imp[0])) {
            return;
        }
        foreach ([$src, $imp] as $r) {
            if ($this->enabled && !isset($this->enabled[$r[0]])) {
                $this->skipped[$r[0]] = true;
                return;
            }
        }
        if (!$this->visible($src) || !$this->visible($imp)) {
            return;
        }
        $this->edges[self::k($src) . '>' . self::k($imp)] ??= ['src' => $src, 'imp' => $imp, 'why' => $why];
    }

    public function ask(string $kind, string $question, array $data): void
    {
        $this->questions[$kind . $question] ??= ['type' => $kind, 'question' => $question] + $data;
    }

    public function missingEdges(): array
    {
        $known = [];
        foreach ($this->existing as $r) {
            $known[self::k(self::relSrc($r)) . '>' . self::k(self::relImp($r))] = true;
        }
        return array_filter($this->edges, fn($k) => !isset($known[$k]), ARRAY_FILTER_USE_KEY);
    }

    public function allEdges(bool $include_deduced = true): array
    {
        $out = [];
        foreach ($this->existing as $r) {
            $s = self::relSrc($r);
            $i = self::relImp($r);
            if ($this->visible($s) && $this->visible($i)) {
                $out[self::k($s) . '>' . self::k($i)] = ['src' => $s, 'imp' => $i, 'why' => Common::t($r['name'] ?? null) ? (string) $r['name'] : 'lien GLPI', 'déduit' => false];
            }
        }
        if ($include_deduced) {
            foreach ($this->missingEdges() as $k => $e) {
                $out[$k] = $e + ['déduit' => true];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ rendu

    public function mermaid(array $edges, ?array $highlight = null, ?array $critical = null): string
    {
        $ids = [];
        $lines = ['flowchart LR'];
        $declared = [];
        foreach ($edges as $e) {
            foreach ([$e['src'], $e['imp']] as $ref) {
                $k = self::k($ref);
                $ids[$k] ??= 'n' . count($ids);
                $nid = $ids[$k];
                if (!isset($declared[$nid])) {
                    $nm = preg_replace('/["\[\]]/', "'", $this->name($ref));
                    $lines[] = sprintf('  %s["%s<br/><small>%s</small>"]', $nid, $nm, Common::typeLabel($ref[0]));
                    $declared[$nid] = true;
                }
            }
            $lines[] = sprintf('  %s %s %s', $ids[self::k($e['src'])], !empty($e['déduit']) ? '-.->' : '-->', $ids[self::k($e['imp'])]);
        }
        if ($highlight && isset($ids[self::k($highlight)])) {
            $lines[] = '  style ' . $ids[self::k($highlight)] . ' stroke-width:3px';
        }
        if ($critical) {
            $crit = [];
            foreach ($critical as $c) {
                if (isset($ids[self::k($c)])) {
                    $crit[] = $ids[self::k($c)];
                }
            }
            if ($crit) {
                $lines[] = '  classDef critique fill:#fde2e1,stroke:#c0392b,stroke-width:3px';
                $lines[] = '  class ' . implode(',', $crit) . ' critique';
            }
        }
        return implode("\n", $lines);
    }

    /** Élément donné par id, nom, UUID ou n° de série parmi les éléments visibles */
    public function resolve(array $spec, bool $allow_missing = false): ?array
    {
        $t = self::canonicalType($spec['itemtype'] ?? null);
        if ($t === '') {
            throw new ToolException('Élément sans itemtype.');
        }
        $nodes = $this->nodesOf($t);
        if (Common::t($spec['id'] ?? null)) {
            $ref = [$t, (int) $spec['id']];
            if (!$this->visible($ref)) {
                throw new ToolException("{$t} #{$spec['id']} introuvable ou non visible avec tes droits.");
            }
            return $ref;
        }
        foreach (['uuid', 'serial'] as $f) {
            $v = trim(mb_strtolower((string) ($spec[$f] ?? ''), 'UTF-8'));
            if ($v !== '') {
                foreach ($nodes as $n) {
                    if (trim(mb_strtolower((string) ($n[$f] ?? ''), 'UTF-8')) === $v) {
                        return $n['_ref'];
                    }
                }
            }
        }
        $name = trim((string) (Common::t($spec['name'] ?? null) ? $spec['name'] : ($spec['nom'] ?? '')));
        if ($name === '') {
            throw new ToolException('Élément sans id ni nom : ' . json_encode($spec, JSON_UNESCAPED_UNICODE));
        }
        $found = [];
        foreach ($nodes as $n) {
            if (mb_strtolower(trim((string) $n['name']), 'UTF-8') === mb_strtolower($name, 'UTF-8')) {
                $found[] = $n['_ref'];
            }
        }
        if (count($found) > 1) {
            throw new ToolException(sprintf('Plusieurs %s s\'appellent « %s » (ids %s) : précise l\'id.', Common::typeLabel($t, true), $name, implode(', ', array_map(fn($r) => $r[1], $found))));
        }
        if (!$found) {
            if ($allow_missing) {
                return null;
            }
            throw new ToolException(sprintf('Aucun(e) %s nommé(e) « %s » visible avec tes droits.', Common::typeLabel($t), $name));
        }
        return $found[0];
    }
}
