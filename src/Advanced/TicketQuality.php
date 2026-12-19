<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced;

use DateTime;
use GlpiPlugin\Glpimcp\Mcp\ToolException;
use Throwable;

/** Contrôle qualité ITIL des tickets : type, catégorie, acteurs, délais, langue */
final class TicketQuality
{
    public const INCIDENT = 1;
    public const DEMAND = 2;
    public const SOLVED = 5;
    public const CLOSED = 6;
    public const REQUESTER = 1;
    public const ASSIGN = 2;

    public const INCIDENT_WORDS = ['panne', 'erreur', 'ne fonctionne', 'fonctionne plus', 'ne marche', 'marche plus', 'bloqué', 'bloque', 'plante', 'planté',
        'impossible', 'lent', 'lenteur', 'bug', 'crash', 'écran noir', 'ne démarre', 'demarre plus', 'coupure', 'coupé', 'hs', 'hors service',
        'virus', 'piraté', "ne s'allume", "n'imprime", 'bourrage', 'perdu', 'disparu', "message d'erreur", 'down', 'not working',
        'broken', 'error', 'cannot', "can't", 'failed', 'slow', 'non funziona', 'errore', 'guasto', 'no funciona', 'funktioniert nicht'];
    public const REQUEST_WORDS = ['demande', 'besoin', 'souhaite', 'voudrais', 'pourriez', 'installer', 'installation', 'accès', 'acces', 'créer', 'création', 'commander',
        'commande', 'nouveau', 'nouvelle', 'arrivée', 'départ', 'prêt', 'droits', 'ajouter', 'activer', 'abonnement', 'licence', 'devis',
        'please', 'request', 'need', 'install', 'access', 'new', 'richiesta', 'vorrei', 'solicitud', 'necesito', 'anfrage', 'bitte'];
    public const LANG_WORDS = [
        'fr_FR' => ['le', 'la', 'les', 'de', 'des', 'du', 'et', 'est', 'pour', 'vous', 'nous', 'une', 'un', 'pas', 'avec', 'sur', 'votre', 'bonjour', 'merci', 'cordialement', 'je', 'il', 'que', 'qui', 'ce'],
        'en_GB' => ['the', 'and', 'is', 'for', 'you', 'we', 'your', 'of', 'to', 'with', 'on', 'not', 'hello', 'thanks', 'regards', 'please', 'it', 'this', 'that', 'have'],
        'it_IT' => ['il', 'lo', 'gli', 'di', 'per', 'e', 'che', 'non', 'con', 'una', 'sono', 'del', 'della', 'buongiorno', 'grazie', 'cordiali', 'saluti', 'questo'],
        'es_ES' => ['el', 'los', 'las', 'de', 'para', 'y', 'que', 'no', 'con', 'una', 'es', 'del', 'hola', 'gracias', 'saludos', 'por', 'favor', 'esto'],
        'de_DE' => ['der', 'die', 'das', 'und', 'ist', 'für', 'sie', 'wir', 'nicht', 'mit', 'auf', 'ein', 'eine', 'hallo', 'danke', 'grüße', 'bitte', 'ich'],
        'pt_PT' => ['o', 'os', 'as', 'de', 'para', 'e', 'que', 'não', 'com', 'uma', 'do', 'da', 'olá', 'obrigado', 'cumprimentos'],
    ];
    public const LANG_NAMES = ['fr' => 'français', 'en' => 'anglais', 'it' => 'italien', 'es' => 'espagnol', 'de' => 'allemand', 'pt' => 'portugais'];
    public const THEMES = [
        'matériel|materiel|hardware' => ['pc', 'ordinateur', 'écran', 'ecran', 'clavier', 'souris', 'imprimante', 'portable', 'disque', 'allume', 'bourrage'],
        'réseau|reseau|internet|wifi' => ['wifi', 'internet', 'réseau', 'reseau', 'connexion', 'vpn', 'câble', 'cable', 'box', 'débit'],
        'messagerie|mail|outlook' => ['mail', 'outlook', 'messagerie', 'boîte', 'boite', 'courriel', 'thunderbird'],
        'compte|accès|acces|mot de passe' => ['mot de passe', 'compte', 'accès', 'acces', 'identifiant', 'connecter', 'session', 'droits', 'verrouillé'],
        'logiciel|application' => ['logiciel', 'application', 'installer', 'excel', 'word', 'office', 'licence', 'mise à jour'],
        'téléphon|telephon' => ['téléphone', 'telephone', 'poste', 'standard', 'portable', 'smartphone', 'appel'],
    ];
    public const TICKET_FIELDS = ['name', 'content', 'type', 'itilcategories_id', 'entities_id', 'status', 'date', 'time_to_resolve', 'time_to_own', 'takeintoaccount_delay_stat'];

    public array $cats = [];
    public array $entities = [];
    private ?string $default_lang;
    private array $users = [];

    public function __construct(public Socle $socle)
    {
        foreach ($socle->exportAll('ITILCategory', ['name', 'completename', 'entities_id', 'is_recursive', 'is_incident', 'is_request']) as $c) {
            $this->cats[(int) $c['id']] = $c;
        }
        foreach ($socle->exportAll('Entity', ['name', 'completename', 'entities_id']) as $e) {
            $this->entities[(int) $e['id']] = $e;
        }
        $l = $socle->facts()['langue_par_défaut'] ?? null;
        $this->default_lang = Common::t($l) ? (string) $l : null;
    }

    public static function guessLanguage(string $text): ?string
    {
        $words = explode(' ', ' ' . Common::norm($text) . ' ');
        if (count($words) < 6) {
            return null;
        }
        $counts = array_count_values($words);
        $scores = [];
        foreach (self::LANG_WORDS as $l => $ws) {
            $scores[$l] = 0;
            foreach ($ws as $w) {
                $scores[$l] += $counts[Common::norm($w)] ?? 0;
            }
        }
        $ranked = $scores;
        uasort($ranked, fn($a, $b) => $b <=> $a);
        $keys = array_keys($ranked);
        return $ranked[$keys[0]] >= 2 && $ranked[$keys[0]] > $ranked[$keys[1]] ? $keys[0] : null;
    }

    public static function family(?string $lang): ?string
    {
        $p = strtolower(substr((string) $lang, 0, 2));
        foreach (array_keys(self::LANG_WORDS) as $l) {
            if (str_starts_with(strtolower($l), $p)) {
                return $l;
            }
        }
        return $lang;
    }

    public static function langName(?string $l): string
    {
        return self::LANG_NAMES[substr((string) $l, 0, 2)] ?? (string) $l;
    }

    public static function score(string $text, array $words): int
    {
        $t = ' ' . mb_strtolower($text, 'UTF-8') . ' ';
        $n = 0;
        foreach ($words as $w) {
            if (preg_match('/(?<![^\W\d_])' . preg_quote($w, '/') . '/u', $t)) {
                $n++;
            }
        }
        return $n;
    }

    public static function duration(float $hours): string
    {
        return $hours < 1 ? round($hours * 60) . ' min' : ($hours < 48 ? round($hours) . ' h' : round($hours / 24) . ' jours');
    }

    public function ancestors(int $eid): array
    {
        $out = [];
        $seen = [];
        $cur = $this->entities[$eid] ?? null;
        while ($cur && (int) $cur['id'] !== 0 && !isset($seen[(int) $cur['id']])) {
            $seen[(int) $cur['id']] = true;
            $parent = (int) ($cur['entities_id'] ?? 0);
            $out[] = $parent;
            $cur = $this->entities[$parent] ?? null;
        }
        return $out;
    }

    /** @return array<int, string> */
    public function validCategories(int $entity, int $ttype): array
    {
        $anc = $this->ancestors($entity);
        $flag = $ttype === self::INCIDENT ? 'is_incident' : 'is_request';
        $out = [];
        foreach ($this->cats as $cid => $c) {
            $ce = (int) $c['entities_id'];
            if (!(int) $c[$flag]) {
                continue;
            }
            if ($ce === $entity || ((int) $c['is_recursive'] && in_array($ce, $anc, true))) {
                $out[$cid] = Common::t($c['completename'] ?? null) ? $c['completename'] : $c['name'];
            }
        }
        uasort($out, fn($a, $b) => strcmp((string) $a, (string) $b));
        return $out;
    }

    public function userLang(int $uid): ?string
    {
        if (!isset($this->users[$uid])) {
            $rows = $this->socle->call('glpi_export', ['itemtype' => 'User', 'filters' => ['id' => $uid], 'fields' => ['name', 'language'], 'limit' => 1])['lignes'] ?? [];
            $this->users[$uid] = $rows[0] ?? [];
        }
        $lang = Common::t($this->users[$uid]['language'] ?? null) ? $this->users[$uid]['language'] : $this->default_lang;
        return Common::t($lang) ? self::family((string) $lang) : null;
    }

    public function entityName(int $eid): string
    {
        $e = $this->entities[$eid] ?? null;
        return $e ? (Common::t($e['completename'] ?? null) ? $e['completename'] : $e['name']) : "#{$eid}";
    }

    public static function suggestCategories(string $text, array $valid): array
    {
        $words = array_values(array_filter(explode(' ', Common::norm($text)), fn($w) => strlen($w) > 3));
        $t = mb_strtolower($text, 'UTF-8');
        $out = [];
        foreach ($valid as $cid => $name) {
            $sc = 0;
            foreach (array_filter(explode(' ', Common::norm($name)), fn($w) => strlen($w) > 2) as $w) {
                foreach ($words as $tw) {
                    if (str_starts_with($tw, substr($w, 0, 5)) || str_starts_with($w, substr($tw, 0, 5))) {
                        $sc++;
                    }
                }
            }
            foreach (self::THEMES as $cat_re => $ws) {
                if (preg_match('/' . $cat_re . '/u', mb_strtolower((string) $name, 'UTF-8'))) {
                    $sc += 2 * count(array_filter($ws, fn($w) => str_contains($t, $w)));
                }
            }
            if ($sc > 0) {
                $out[] = ['id' => $cid, 'nom' => $name, 'score' => $sc];
            }
        }
        usort($out, fn($a, $b) => $b['score'] <=> $a['score']);
        return $out;
    }

    private static function date(mixed $v): ?DateTime
    {
        if (!Common::t($v)) {
            return null;
        }
        try {
            return new DateTime((string) $v);
        } catch (Throwable) {
            return null;
        }
    }

    private static function hoursBetween(DateTime $from, DateTime $to): float
    {
        return ($to->getTimestamp() - $from->getTimestamp()) / 3600;
    }

    public function check(array $t, ?string $draft = null): array
    {
        $socle = $this->socle;
        $tid = (int) $t['id'];
        $entity = (int) $t['entities_id'];
        $ttype = (int) $t['type'];
        $cat_id = (int) ($t['itilcategories_id'] ?? 0);
        $text = Common::plain(($t['name'] ?? '') . ' ' . ($t['content'] ?? ''));
        $findings = [];
        $fix = [];
        $tlabel = fn(int $v) => $v === self::INCIDENT ? 'Incident' : 'Demande';

        $inc = self::score($text, self::INCIDENT_WORDS);
        $req = self::score($text, self::REQUEST_WORDS);
        $guess = $inc > $req ? self::INCIDENT : ($req > $inc ? self::DEMAND : null);
        if ($guess !== null && $guess !== $ttype && abs($inc - $req) >= 2) {
            $findings[] = ['contrôle' => 'type', 'gravité' => 'à vérifier', 'constat' => sprintf(
                'Classé « %s » mais le texte évoque plutôt %s (indices incident : %d, demande : %d).',
                $tlabel($ttype), $guess === self::INCIDENT ? 'une panne / un dysfonctionnement' : 'une demande de service', $inc, $req
            )];
            $fix['type'] = $guess;
        }
        $target_type = $fix['type'] ?? $ttype;

        $valid = $this->validCategories($entity, $target_type);
        $sugg = self::suggestCategories($text, $valid);
        if ($cat_id === 0) {
            $findings[] = ['contrôle' => 'catégorie', 'gravité' => 'à corriger', 'constat' => "Aucune catégorie : le ticket échappe aux règles d'attribution et aux statistiques."];
            if ($sugg) {
                $fix['itilcategories_id'] = $sugg[0]['id'];
            }
        } elseif (!isset($valid[$cat_id])) {
            $c = $this->cats[$cat_id] ?? null;
            $why = [];
            if ($c) {
                if ($target_type === self::INCIDENT && !(int) $c['is_incident']) {
                    $why[] = "elle n'est pas prévue pour les incidents";
                }
                if ($target_type === self::DEMAND && !(int) $c['is_request']) {
                    $why[] = "elle n'est pas prévue pour les demandes";
                }
                $ce = (int) $c['entities_id'];
                if (!($ce === $entity || ((int) $c['is_recursive'] && in_array($ce, $this->ancestors($entity), true)))) {
                    $why[] = "elle n'est pas visible dans l'entité du ticket";
                }
            } else {
                $why[] = "elle n'existe plus ou n'est pas visible";
            }
            $name = $c ? (Common::t($c['completename'] ?? null) ? $c['completename'] : $c['name']) : "#{$cat_id}";
            $findings[] = ['contrôle' => 'catégorie', 'gravité' => 'à corriger', 'constat' => sprintf('Catégorie « %s » invalide : %s.', $name, implode(', ', $why ?: ['non utilisable ici']))];
            if ($sugg) {
                $fix['itilcategories_id'] = $sugg[0]['id'];
            }
        }

        $users = $socle->exportAll('Ticket_User', ['users_id', 'type'], ['tickets_id' => $tid]);
        $groups = $socle->exportAll('Group_Ticket', ['groups_id', 'type'], ['tickets_id' => $tid]);
        $suppliers = $socle->exportAll('Supplier_Ticket', ['suppliers_id', 'type'], ['tickets_id' => $tid]);
        $requesters = array_values(array_map(fn($u) => (int) $u['users_id'], array_filter($users, fn($u) => (int) $u['type'] === self::REQUESTER)));
        $assigned = count(array_filter([...$users, ...$groups, ...$suppliers], fn($x) => (int) $x['type'] === self::ASSIGN));
        $is_open = !in_array((int) $t['status'], [self::SOLVED, self::CLOSED], true);
        $now = new DateTime();
        if (!$requesters && !array_filter($groups, fn($g) => (int) $g['type'] === self::REQUESTER)) {
            $findings[] = ['contrôle' => 'acteurs', 'gravité' => 'à corriger', 'constat' => 'Aucun demandeur : personne ne sera notifié de la résolution.'];
        }
        $d = self::date($t['date'] ?? null);
        $age = $d ? self::hoursBetween($d, $now) : 0;
        if ($is_open && $assigned === 0 && $age >= 1) {
            $findings[] = ['contrôle' => 'acteurs', 'gravité' => $age > 4 ? 'à corriger' : 'info', 'constat' => 'Non attribué depuis ' . self::duration($age) . '.'];
        }
        $ttr = self::date($t['time_to_resolve'] ?? null);
        if ($is_open && $ttr && $ttr < $now) {
            $findings[] = ['contrôle' => 'échéance', 'gravité' => 'à corriger', 'constat' => 'Délai de résolution dépassé depuis ' . self::duration(self::hoursBetween($ttr, $now)) . '.'];
        }
        $tto = self::date($t['time_to_own'] ?? null);
        if ($is_open && $tto && !Common::t($t['takeintoaccount_delay_stat'] ?? null) && $tto < $now) {
            $findings[] = ['contrôle' => 'échéance', 'gravité' => 'à corriger', 'constat' => 'Délai de prise en charge dépassé.'];
        }

        $req_lang = $requesters ? $this->userLang($requesters[0]) : null;
        $langs = ['demandeur' => $req_lang];
        $tl = self::guessLanguage($text);
        if ($tl) {
            $langs['ticket_rédigé_en'] = $tl;
        }
        foreach ([['suivi', 'ITILFollowup', ['is_private' => 0]], ['solution', 'ITILSolution', []]] as [$kind, $itemtype, $extra]) {
            $rows = $socle->exportAll($itemtype, ['content'], ['itemtype' => 'Ticket', 'items_id' => $tid] + $extra);
            if ($rows) {
                $l = self::guessLanguage(Common::plain(end($rows)['content'] ?? ''));
                if ($l && $req_lang && $l !== $req_lang) {
                    $findings[] = ['contrôle' => 'langue', 'gravité' => 'à vérifier', 'constat' => sprintf(
                        'Dernier(e) %s rédigé(e) en %s alors que le demandeur est en %s.', $kind, self::langName($l), self::langName($req_lang)
                    )];
                }
            }
        }
        if ($draft !== null && trim($draft) !== '') {
            $l = self::guessLanguage(Common::plain($draft));
            $expected = $req_lang ?: $tl;
            $langs['brouillon'] = $l;
            if ($l && $expected && $l !== $expected) {
                $findings[] = ['contrôle' => 'langue', 'gravité' => 'à corriger', 'constat' => sprintf(
                    'Le texte à envoyer est en %s, alors que le demandeur utilise GLPI en %s : demander à l\'utilisateur dans quelle langue répondre avant d\'envoyer.',
                    self::langName($l), self::langName($expected)
                )];
            }
        }

        $out = [
            'ticket' => "#{$tid} {$t['name']}", 'entité' => $this->entityName($entity), 'type' => $tlabel($ttype),
            'catégorie' => isset($this->cats[$cat_id]) ? (Common::t($this->cats[$cat_id]['completename'] ?? null) ? $this->cats[$cat_id]['completename'] : $this->cats[$cat_id]['name']) : null,
            'langues' => $langs, 'constats' => $findings, 'ok' => !$findings,
        ];
        if ($fix) {
            $lisible = array_filter([
                'type'      => isset($fix['type']) ? $tlabel($fix['type']) : null,
                'catégorie' => isset($fix['itilcategories_id']) ? ($valid[$fix['itilcategories_id']] ?? null) : null,
            ], fn($v) => Common::t($v));
            $out['correction_proposée'] = [
                'explication' => 'Type et catégorie se corrigent ensemble (une catégorie peut être réservée aux incidents ou aux demandes). '
                    . "Montrer à l'utilisateur puis, s'il accepte, glpi_update_items avec :",
                'glpi_update_items' => ['items' => [['itemtype' => 'Ticket', 'id' => $tid, 'fields' => $fix]]],
                'lisible' => $lisible ?: new \stdClass(),
            ];
        }
        if ($sugg) {
            $out['catégories_valides_suggérées'] = array_slice($sugg, 0, 5);
        }
        return $out;
    }

    public static function run(Socle $socle, array $args): array
    {
        $ids = array_map('intval', (array) ($args['ids'] ?? []));
        $review = !$ids;
        $limit = max(1, min(200, (int) ($args['limit'] ?? 0) ?: 30));
        $draft = Common::t($args['draft'] ?? null) ? (string) $args['draft'] : null;
        if (count($ids) > 1 && $draft !== null) {
            throw new ToolException('draft : un seul ticket à la fois.');
        }
        if ($review) {
            $rows = $socle->exportAll('Ticket', self::TICKET_FIELDS, ['status' => ['op' => 'NOT IN', 'value' => [self::SOLVED, self::CLOSED]]]);
            usort($rows, fn($a, $b) => strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? '')));
            $rows = array_slice($rows, 0, $limit * 3);
        } else {
            $rows = $socle->exportAll('Ticket', self::TICKET_FIELDS, ['id' => ['op' => 'IN', 'value' => $ids]]);
        }
        $found = array_map(fn($r) => (int) $r['id'], $rows);
        $ctx = new self($socle);
        $results = [];
        $counts = [];
        if (!$review) {
            foreach ($ids as $x) {
                if (!in_array($x, $found, true)) {
                    $results[] = ['ticket' => "#{$x}", 'erreur' => 'introuvable ou non visible avec tes droits'];
                }
            }
        }
        $only_problems = !array_key_exists('only_problems', $args) || Common::t($args['only_problems']);
        foreach ($rows as $t) {
            $r = $ctx->check($t, $draft);
            foreach ($r['constats'] as $f) {
                $counts[$f['contrôle']] = ($counts[$f['contrôle']] ?? 0) + 1;
            }
            if (!$review || !$only_problems || !$r['ok']) {
                $results[] = $r;
            }
            if ($review && count($results) >= $limit) {
                break;
            }
        }
        if (count($ids) === 1 && !$review && $results) {
            return $results[0];
        }
        return ['tickets_contrôlés' => count($rows), 'constats_par_contrôle' => $counts ?: new \stdClass(), 'tickets' => $results,
            'consigne' => 'Présente les constats par ticket, en commençant par « à corriger ». Propose les corrections (glpi_update_items), jamais sans accord.'];
    }
}
