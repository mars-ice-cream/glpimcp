<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced;

use GlpiPlugin\Glpimcp\Mcp\ToolException;

/** Catalogue logiciel : doublons, bruit d'inventaire, catégories ; fusion et règles du dictionnaire */
final class Software
{
    public const PATTERN_IS = 0;
    public const PATTERN_CONTAIN = 2;
    public const PATTERN_BEGIN = 4;
    public const PATTERN_END = 5;
    public const REGEX_MATCH = 6;
    public const OPERATORS = ['est' => 0, 'contient' => 2, 'commence_par' => 4, 'finit_par' => 5, 'regex' => 6];

    public const NOISE = [
        ['Runtimes Visual C++', 'visual c\+\+ .*(redistributable|runtime)|vcredist|visual c\+\+ \d{4} (x64|x86) (additional|minimum) runtime', 'regrouper'],
        ['Runtimes .NET', 'microsoft (asp)?\.net( core)?( runtime| desktop runtime| framework| host| targeting pack| sdk)|windowsdesktop-runtime|aspnetcore-', 'regrouper'],
        ['Mises à jour Windows / Office (KB)', '\bkb\d{6,}\b|^(security )?update for |mise à jour (de sécurité )?pour ', 'ignorer'],
        ['Pilotes', '\b(driver|pilote|chipset|realtek .*audio|intel\(r\) (management engine|serial io|rapid storage|graphics))\b', 'ignorer'],
        ['Composants de mise à jour / services', '(edge|google|chrome) update|update helper|webview2 runtime|maintenance service|click-to-run (extensibility|licensing|localization)|office 16 click-to-run', 'ignorer'],
        ['SDK et outils de développement Windows', 'windows (software development kit|sdk)|winrt intellisense|windows app certification kit|msi development tools|universal crt', 'ignorer'],
        ['Modules de langue / packs', '\b(language pack|module linguistique|proofing tools|outils de vérification linguistique|mui \()', 'ignorer'],
    ];

    public const CATEGORIES = [
        'Navigateurs' => ['chrome', 'firefox', 'edge', 'opera', 'brave', 'vivaldi'],
        'Bureautique' => ['office', 'word', 'excel', 'powerpoint', 'onenote', 'libreoffice', 'openoffice', 'acrobat', 'pdf', 'foxit', 'onlyoffice'],
        'Communication' => ['teams', 'zoom', 'slack', 'outlook', 'thunderbird', 'skype', 'webex', 'discord', 'whatsapp', '3cx'],
        'Sécurité' => ['antivirus', 'defender', 'eset', 'kaspersky', 'sophos', 'bitdefender', 'malwarebytes', 'avast', 'avg', 'norton', 'mcafee', 'trend micro', 'withsecure', 'keepass', 'bitwarden', '1password'],
        'Accès distant & VPN' => ['teamviewer', 'anydesk', 'rustdesk', 'vpn', 'forticlient', 'wireguard', 'openvpn', 'remote desktop', 'vnc'],
        'Développement' => ['visual studio', 'python', 'git', 'node.js', 'nodejs', 'java', 'jdk', 'php', 'docker', 'postman', 'intellij', 'pycharm', 'notepad++', 'sublime'],
        'Multimédia & création' => ['vlc', 'spotify', 'photoshop', 'illustrator', 'gimp', 'inkscape', 'audacity', 'obs studio', 'premiere', 'lightroom', 'creative cloud', 'canva', 'paint.net'],
        'Utilitaires' => ['7-zip', 'winrar', 'winzip', 'ccleaner', 'treesize', 'everything', 'greenshot', 'sharex', 'powertoys', 'rufus', 'filezilla', 'putty', 'winscp'],
        'Stockage & synchro' => ['onedrive', 'dropbox', 'google drive', 'nextcloud', 'synology', 'icloud'],
        'Système & runtimes' => ['redistributable', 'runtime', '.net', 'directx', 'driver', 'pilote', 'chipset', 'firmware', 'bios', 'windows sdk'],
        'Agents & supervision' => ['glpi agent', 'fusioninventory', 'ocs inventory', 'zabbix', 'wazuh', 'nxlog', 'datto', 'ninja'],
    ];

    private const STRIP = [
        '\((?:[^()]*\b(?:x64|x86|64[- ]?bits?|32[- ]?bits?|amd64|arm64|[a-z]{2}-[a-z]{2}|kb\d+|version [\d.]+|v?\d+(?:\.\d+)+)\b[^()]*)\)',
        '\b(?:x64|x86|amd64|arm64|win64|win32|64[- ]?bits?|32[- ]?bits?)\b',
        '\bv(?:ersion)?\s?\d+(?:\.\d+)+\S*',
        '(?<![\d-])\b\d+(?:\.\d+){1,}\S*',
        '\b(?:[a-z]{2}-[a-z]{2}|fr|en|en-us|fr-fr|french|english|français|anglais)\b\s*$',
        '\s+-\s*$',
    ];

    private static function rx(string $p): string
    {
        return '/' . str_replace('/', '\/', $p) . '/iu';
    }

    public static function cleanName(string $name): string
    {
        $x = $name;
        foreach (self::STRIP as $rx) {
            $x = (string) preg_replace(self::rx($rx), ' ', $x);
        }
        $x = (string) preg_replace('/\s{2,}/u', ' ', $x);
        $x = (string) preg_replace('/[\s\-–_,;:]+$/u', '', $x);
        $x = (string) preg_replace('/^[ \t\-–_,;:()]+|[ \t\-–_,;:()]+$/u', '', $x);
        return $x !== '' ? $x : trim($name);
    }

    public static function key(string $name, ?string $manufacturer = null): string
    {
        $k = mb_strtolower(self::cleanName($name), 'UTF-8');
        if (Common::t($manufacturer)) {
            $m = (string) preg_replace('/\b(inc|corp|corporation|ltd|gmbh|sa|sas|llc|co)\b\.?/iu', '', (string) $manufacturer);
            $m = mb_strtolower(trim($m, ' .,'), 'UTF-8');
            $first = $m !== '' ? explode(' ', $m)[0] : '';
            if ($first !== '' && str_starts_with($k, $first . ' ')) {
                $k = substr($k, strlen($first) + 1);
            }
        }
        $k = (string) preg_replace('/[^\w+#]+/u', ' ', $k);
        return trim((string) preg_replace('/\s+/u', ' ', $k));
    }

    public static function noiseOf(string $name): ?array
    {
        foreach (self::NOISE as [$label, $rx, $advice]) {
            if (preg_match(self::rx($rx), $name)) {
                return ['type' => $label, 'conseil' => $advice];
            }
        }
        return null;
    }

    public static function suggestCategory(string $name): ?string
    {
        $n = ' ' . mb_strtolower($name, 'UTF-8') . ' ';
        foreach (self::CATEGORIES as $cat => $words) {
            foreach ($words as $w) {
                if (preg_match('/(?<![\w])' . preg_quote($w, '/') . '(?![\w])/u', $n)) {
                    return $cat;
                }
            }
        }
        return null;
    }

    /** @return array<int, array> */
    public static function load(Socle $socle, ?string $name_filter = null): array
    {
        $filters = Common::t($name_filter) ? ['name' => ['op' => 'LIKE', 'value' => "%{$name_filter}%"]] : null;
        $softs = $socle->exportAll('Software', ['name', 'entities_id', 'manufacturers_id', 'softwarecategories_id'], $filters);
        if (!$softs) {
            return [];
        }
        $manus = [];
        foreach ($socle->exportAll('Manufacturer', ['name']) as $r) {
            $manus[(int) $r['id']] = $r['name'];
        }
        $cats = [];
        foreach ($socle->exportAll('SoftwareCategory', ['name', 'completename']) as $r) {
            $cats[(int) $r['id']] = Common::t($r['completename'] ?? null) ? $r['completename'] : $r['name'];
        }
        $versions = $socle->exportAll('SoftwareVersion', ['softwares_id']);
        $soft_of_version = [];
        foreach ($versions as $v) {
            $soft_of_version[(int) $v['id']] = (int) $v['softwares_id'];
        }
        $rows = [];
        foreach ($softs as $r) {
            $id = (int) $r['id'];
            $mid = (int) ($r['manufacturers_id'] ?? 0);
            $cid = (int) ($r['softwarecategories_id'] ?? 0);
            $rows[$id] = [
                'id' => $id, 'name' => (string) $r['name'], 'manufacturers_id' => $mid, 'softwarecategories_id' => $cid,
                'manufacturer' => $manus[$mid] ?? null, 'category' => $cats[$cid] ?? null, 'versions' => 0, 'installations' => 0,
            ];
        }
        foreach ($versions as $v) {
            $sid = (int) $v['softwares_id'];
            if (isset($rows[$sid])) {
                $rows[$sid]['versions']++;
            }
        }
        foreach ($socle->countBy('Item_SoftwareVersion', 'softwareversions_id') as $vid => $n) {
            $sid = $soft_of_version[(int) $vid] ?? null;
            if ($sid !== null && isset($rows[$sid])) {
                $rows[$sid]['installations'] += $n;
            }
        }
        return $rows;
    }

    public static function ruleSuggestion(string $canonical, array $names): array
    {
        $prefix = mb_strtolower($canonical, 'UTF-8');
        $all = true;
        foreach ($names as $n) {
            if (!str_starts_with(mb_strtolower($n, 'UTF-8'), $prefix)) {
                $all = false;
                break;
            }
        }
        if ($all) {
            // le nom suivi d'une version, d'une architecture ou de rien (évite « Firefox » → « Firefox ESR »)
            return ['operateur' => 'regex', 'valeurs' => ['/^' . Common::phpQuote($canonical) . '(?=$|[\s\-]*(?:\d|\(|x64|x86|amd64|arm64|64|32))/i'], 'renommer_en' => $canonical];
        }
        $u = array_values(array_unique($names));
        sort($u, SORT_STRING);
        return ['operateur' => 'est', 'valeurs' => $u, 'renommer_en' => $canonical];
    }

    public static function audit(array $rows, int $max_families = 60): array
    {
        $groups = [];
        foreach ($rows as $sid => $r) {
            if (self::noiseOf($r['name']) === null) {
                $groups[self::key($r['name'], $r['manufacturer'])][] = $sid;
            }
        }
        $families = [];
        foreach ($groups as $k => $members) {
            if (count($members) < 2 || (string) $k === '') {
                continue;
            }
            usort($members, fn($a, $b) => [$rows[$b]['installations'], $rows[$b]['versions']] <=> [$rows[$a]['installations'], $rows[$a]['versions']]);
            $target = $members[0];
            $canonical = self::cleanName($rows[$target]['name']);
            $manus = array_values(array_filter(array_map(fn($m) => $rows[$m]['manufacturer'], $members), fn($x) => Common::t($x)));
            $names = array_map(fn($m) => $rows[$m]['name'], $members);
            $exact = array_values(array_unique($names));
            sort($exact, SORT_STRING);
            $families[] = [
                'nom_proposé' => $canonical, 'garder_id' => $target, 'fusionner_ids' => array_slice($members, 1),
                'éditeur' => $manus[0] ?? null, 'catégorie_proposée' => self::suggestCategory($canonical),
                'installations' => array_sum(array_map(fn($m) => $rows[$m]['installations'], $members)),
                'variantes' => array_map(fn($m) => sprintf('#%d %s (%d inst., %d ver.)', $m, $rows[$m]['name'], $rows[$m]['installations'], $rows[$m]['versions']), $members),
                'noms_exacts' => $exact, 'règle_suggérée' => self::ruleSuggestion($canonical, $names),
            ];
        }
        usort($families, fn($a, $b) => $b['installations'] <=> $a['installations']);

        $noise = [];
        foreach ($rows as $sid => $r) {
            $n = self::noiseOf($r['name']);
            if ($n === null) {
                continue;
            }
            $e = &$noise[$n['type']];
            $e ??= ['type' => $n['type'], 'conseil' => $n['conseil'], 'nb_logiciels' => 0, 'installations' => 0, 'ids' => [], 'exemples' => []];
            $e['nb_logiciels']++;
            $e['installations'] += $r['installations'];
            if (count($e['ids']) < 300) {
                $e['ids'][] = $sid;
            }
            if (count($e['exemples']) < 5) {
                $e['exemples'][] = $r['name'];
            }
            unset($e);
        }

        $no_manu = count(array_filter($rows, fn($r) => !$r['manufacturers_id']));
        $no_cat = 0;
        $categorize = [];
        $many = [];
        foreach ($rows as $sid => $r) {
            if (!$r['softwarecategories_id']) {
                $no_cat++;
                if (self::noiseOf($r['name']) === null && ($c = self::suggestCategory($r['name'])) !== null) {
                    $categorize[$c][] = $sid;
                }
            }
            if ($r['versions'] >= 10) {
                $many[] = sprintf('#%d %s : %d versions', $sid, $r['name'], $r['versions']);
            }
        }
        ksort($categorize, SORT_STRING);
        $dup = array_sum(array_map(fn($f) => count($f['fusionner_ids']), $families));
        $nz = array_sum(array_map(fn($e) => $e['nb_logiciels'], $noise));
        $cats = [];
        foreach ($categorize as $c => $v) {
            $cats[$c] = ['nb' => count($v), 'ids' => array_slice($v, 0, 300)];
        }
        return [
            'synthèse' => ['logiciels' => count($rows), 'doublons_fusionnables' => $dup, 'familles_de_doublons' => count($families), 'bruit_inventaire' => $nz,
                'sans_éditeur' => $no_manu, 'sans_catégorie' => $no_cat, 'après_nettoyage_estimé' => count($rows) - $dup - $nz],
            'familles' => array_slice($families, 0, $max_families), 'familles_non_affichées' => max(0, count($families) - $max_families),
            'bruit' => array_values($noise),
            'catégories_proposées' => $cats === [] ? new \stdClass() : $cats,
            'beaucoup_de_versions' => array_slice($many, 0, 30),
            'conseils' => [
                'Fusionner les familles (glpi_software_normalize, merges) : installations, versions et licences rattachées au logiciel gardé ; doublons à la corbeille. Annulable.',
                'Créer les règles du dictionnaire (rules) pour que les prochains inventaires arrivent déjà propres — sinon l\'agent recrée les doublons.',
                'Bruit : « ignorer » = règle qui n\'importe plus ces logiciels (+ corbeille de l\'existant) ; « regrouper » = un seul logiciel.',
                'Catégories : classer l\'existant (categorize) et ajouter des règles de catégorie (category_rules) pour les nouveaux.',
            ],
        ];
    }

    /** Opérations du nettoyage, à confier à glpi_apply_operations */
    public static function buildOps(Socle $socle, array $spec): array
    {
        $bd = new OpsBuilder($socle);
        foreach ((array) ($spec['merges'] ?? []) as $m) {
            $sources = array_values(array_unique(array_map('intval', (array) ($m['source_ids'] ?? []))));
            $target = (int) ($m['target_id'] ?? 0);
            if ($target <= 0) {
                $target = $sources ? array_shift($sources) : 0;
            }
            $sources = array_values(array_filter($sources, fn($x) => $x !== $target));
            if ($target <= 0 || !$sources) {
                throw new ToolException('Fusion : il faut target_id (logiciel gardé) et au moins un id dans source_ids.');
            }
            $bd->ops[] = ['op' => 'software_merge', 'target_id' => $target, 'source_ids' => $sources];
            $upd = [];
            if (Common::t($m['name'] ?? null)) {
                $upd['name'] = mb_substr(trim((string) $m['name']), 0, 255);
            }
            if (Common::t($m['manufacturer'] ?? null)) {
                $upd['manufacturers_id'] = $bd->dropdown('Manufacturer', (string) $m['manufacturer']);
            }
            if (Common::t($m['category'] ?? null)) {
                $upd['softwarecategories_id'] = $bd->dropdown('SoftwareCategory', (string) $m['category']);
            }
            if ($upd) {
                $bd->ops[] = ['op' => 'update', 'itemtype' => 'Software', 'id' => $target, 'input' => $upd];
            }
        }
        foreach ((array) ($spec['categorize'] ?? []) as $c) {
            $cat = trim((string) ($c['category'] ?? ''));
            $sids = array_values(array_unique(array_map('intval', (array) ($c['software_ids'] ?? []))));
            if ($cat === '' || !$sids) {
                throw new ToolException('categorize : il faut category et software_ids.');
            }
            $cid = $bd->dropdown('SoftwareCategory', $cat);
            foreach ($sids as $sid) {
                $bd->ops[] = ['op' => 'update', 'itemtype' => 'Software', 'id' => $sid, 'input' => ['softwarecategories_id' => $cid]];
            }
        }
        foreach ((array) ($spec['trash'] ?? []) as $sid) {
            $bd->ops[] = ['op' => 'delete', 'itemtype' => 'Software', 'id' => (int) $sid, 'purge' => false];
        }
        foreach ((array) ($spec['rules'] ?? []) as $r) {
            $vals = $r['valeurs'] ?? null;
            if (!Common::t($vals)) {
                $vals = $r['values'] ?? [];
            }
            $values = array_values(array_filter(array_map('strval', (array) $vals), fn($v) => $v !== ''));
            $op = (string) (Common::t($r['operateur'] ?? null) ? $r['operateur'] : 'est');
            if (!isset(self::OPERATORS[$op])) {
                throw new ToolException(sprintf('Règle : opérateur « %s » inconnu (%s).', $op, implode(', ', array_keys(self::OPERATORS))));
            }
            if (!$values) {
                throw new ToolException('Règle : il faut au moins une valeur (nom du logiciel à reconnaître).');
            }
            $actions = [];
            if (Common::t($r['ignorer'] ?? null)) {
                $actions[] = ['field' => '_ignore_import', 'action_type' => 'assign', 'value' => 1];
            } else {
                if (Common::t($r['renommer_en'] ?? null)) {
                    $actions[] = ['field' => 'name', 'action_type' => 'assign', 'value' => (string) $r['renommer_en']];
                }
                if (Common::t($r['editeur'] ?? null)) {
                    $actions[] = ['field' => 'manufacturer', 'action_type' => 'assign', 'value' => trim((string) $r['editeur'])];
                }
                if (Common::t($r['categorie'] ?? null)) {
                    $actions[] = ['field' => 'softwarecategories_id', 'action_type' => 'assign', 'value' => $bd->dropdown('SoftwareCategory', (string) $r['categorie'])];
                }
            }
            if (!$actions) {
                throw new ToolException('Règle : indique renommer_en, editeur, categorie ou ignorer=true.');
            }
            $name = Common::t($r['name'] ?? null) ? (string) $r['name']
                : ((Common::t($r['ignorer'] ?? null) ? 'Ignorer : ' : 'Normaliser : ') . (Common::t($r['renommer_en'] ?? null) ? (string) $r['renommer_en'] : $values[0]));
            $bd->rule('RuleDictionnarySoftware', $name, self::OPERATORS[$op], $values, $actions);
        }
        foreach ((array) ($spec['category_rules'] ?? []) as $r) {
            $cat = trim((string) (Common::t($r['category'] ?? null) ? $r['category'] : ($r['categorie'] ?? '')));
            $w = $r['contains'] ?? null;
            if (!Common::t($w)) {
                $w = $r['contient'] ?? [];
            }
            $words = array_values(array_filter(array_map('strval', (array) $w), fn($v) => $v !== ''));
            if ($cat === '' || !$words) {
                throw new ToolException('category_rules : il faut category et contains (mots-clés).');
            }
            $bd->rule('RuleSoftwareCategory', Common::t($r['name'] ?? null) ? (string) $r['name'] : "Catégorie : {$cat}", self::PATTERN_CONTAIN, $words,
                [['field' => 'softwarecategories_id', 'action_type' => 'assign', 'value' => $bd->dropdown('SoftwareCategory', $cat)]]);
        }
        if (!$bd->ops) {
            throw new ToolException('Rien à faire : indique au moins merges, categorize, trash, rules ou category_rules.');
        }
        return $bd->ops;
    }
}
