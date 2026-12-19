<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced;

use DateTimeImmutable;
use GlpiPlugin\Glpimcp\Mcp\ToolException;
use Throwable;

/** Faiblesses de l'infrastructure : éléments critiques, points uniques de défaillance, maillons faibles */
final class ImpactRisks
{
    private Socle $socle;
    /** @var array<string, array<string, array>> clé source → clé impacté → ref impacté */
    private array $out = [];
    private array $inn = [];
    private array $edges = [];
    private array $refs = [];
    private array $infocom = [];
    private array $active_contract = [];
    private array $os = [];
    private array $states = [];
    private array $incidents = [];
    private array $problems = [];

    public function __construct(private ImpactGraph $g, bool $include_deduced)
    {
        $this->socle = $g->socle;
        foreach ($g->allEdges($include_deduced) as $e) {
            $s = ImpactGraph::k($e['src']);
            $i = ImpactGraph::k($e['imp']);
            $this->refs[$s] = $e['src'];
            $this->refs[$i] = $e['imp'];
            $this->out[$s][$i] = true;
            $this->inn[$i][$s] = true;
            $this->edges[$s . '>' . $i] = $e;
        }
        $this->prefetch();
    }

    private function exp(string $itemtype, array $fields, ?array $filters = null): array
    {
        try {
            return $this->socle->exportAll($itemtype, $fields, $filters);
        } catch (ToolException) {
            return [];
        }
    }

    private static function today(): DateTimeImmutable
    {
        return new DateTimeImmutable('today');
    }

    private function prefetch(): void
    {
        $today = self::today();
        foreach ($this->exp('Infocom', ['itemtype', 'items_id', 'warranty_date', 'warranty_duration', 'businesscriticities_id']) as $r) {
            $this->infocom[$r['itemtype'] . '#' . (int) $r['items_id']] = $r;
        }
        $contracts = [];
        foreach ($this->exp('Contract', ['name', 'begin_date', 'duration']) as $c) {
            $contracts[(int) $c['id']] = $c;
        }
        foreach ($this->exp('Contract_Item', ['contracts_id', 'itemtype', 'items_id']) as $ci) {
            $c = $contracts[(int) $ci['contracts_id']] ?? null;
            if (!$c) {
                continue;
            }
            $ok = !Common::t($c['begin_date'] ?? null) || (int) ($c['duration'] ?? 0) === 0;
            if (!$ok) {
                try {
                    $ok = Impact::addMonths((string) $c['begin_date'], (int) $c['duration']) >= $today;
                } catch (Throwable) {
                    $ok = false;
                }
            }
            if ($ok) {
                $this->active_contract[$ci['itemtype'] . '#' . (int) $ci['items_id']] = true;
            }
        }
        $os_names = [];
        foreach ($this->exp('OperatingSystem', ['name']) as $o) {
            $os_names[(int) $o['id']] = $o['name'];
        }
        foreach ($this->exp('Item_OperatingSystem', ['itemtype', 'items_id', 'operatingsystems_id']) as $io) {
            $this->os[$io['itemtype'] . '#' . (int) $io['items_id']][] = (string) ($os_names[(int) $io['operatingsystems_id']] ?? '');
        }
        foreach ($this->exp('State', ['name', 'completename']) as $st) {
            $this->states[(int) $st['id']] = Common::t($st['completename'] ?? null) ? $st['completename'] : $st['name'];
        }
        $since = $today->modify('-90 days')->format('Y-m-d');
        $inc_ids = array_map(fn($t) => (int) $t['id'], $this->exp('Ticket', ['type', 'date'], ['type' => 1, 'date' => ['op' => '>=', 'value' => $since]]));
        foreach (array_chunk($inc_ids, 500) as $chunk) {
            foreach ($this->exp('Item_Ticket', ['itemtype', 'items_id', 'tickets_id'], ['tickets_id' => ['op' => 'IN', 'value' => $chunk]]) as $it) {
                $k = $it['itemtype'] . '#' . (int) $it['items_id'];
                $this->incidents[$k] = ($this->incidents[$k] ?? 0) + 1;
            }
        }
        $open_pb = array_map(fn($p) => (int) $p['id'], $this->exp('Problem', ['status'], ['status' => ['op' => 'NOT IN', 'value' => [5, 6]]]));
        foreach (array_chunk($open_pb, 500) as $chunk) {
            foreach ($this->exp('Item_Problem', ['itemtype', 'items_id', 'problems_id'], ['problems_id' => ['op' => 'IN', 'value' => $chunk]]) as $ip) {
                $k = $ip['itemtype'] . '#' . (int) $ip['items_id'];
                $this->problems[$k] = ($this->problems[$k] ?? 0) + 1;
            }
        }
    }

    /** @return string[] clés des éléments touchés si celui-ci tombe */
    private function downstream(string $key): array
    {
        $seen = [];
        $stack = [$key];
        while ($stack) {
            $n = array_pop($stack);
            foreach (array_keys($this->out[$n] ?? []) as $k) {
                if (!isset($seen[$k]) && $k !== $key) {
                    $seen[$k] = true;
                    $stack[] = $k;
                }
            }
        }
        return array_keys($seen);
    }

    private function weaknesses(string $key, array $ref, int $downstream): array
    {
        $w = [];
        $today = self::today();
        $node = $this->g->nodes[$key] ?? [];
        $info = $this->infocom[$key] ?? null;
        if ($info && Common::t($info['warranty_date'] ?? null) && (int) ($info['warranty_duration'] ?? 0) > 0) {
            try {
                $end = Impact::addMonths((string) $info['warranty_date'], (int) $info['warranty_duration']);
                if ($end < $today) {
                    $w[] = ['type' => 'garantie', 'gravité' => 'moyenne', 'constat' => 'Garantie expirée depuis le ' . $end->format('Y-m-d'), 'action' => 'Prolonger la garantie ou planifier le remplacement'];
                }
            } catch (Throwable) {
            }
        } elseif (in_array($ref[0], ['Computer', 'NetworkEquipment', 'PDU', 'Enclosure', 'Printer'], true)) {
            $w[] = ['type' => 'garantie', 'gravité' => 'info', 'constat' => 'Garantie non renseignée'];
        }
        if ($downstream >= 2 && in_array($ref[0], ['Computer', 'NetworkEquipment', 'PDU', 'Enclosure', 'Appliance', 'DatabaseInstance'], true) && !isset($this->active_contract[$key])) {
            $w[] = ['type' => 'contrat', 'gravité' => 'moyenne', 'constat' => 'Aucun contrat de maintenance actif', 'action' => 'Rattacher (ou souscrire) un contrat de maintenance'];
        }
        $iso = $today->format('Y-m-d');
        foreach ($this->os[$key] ?? [] as $osn) {
            foreach (Impact::OS_EOL as [$rx, $eol]) {
                if (preg_match('/' . $rx . '/iu', $osn) && $eol < $iso) {
                    $w[] = ['type' => 'système', 'gravité' => 'élevée', 'constat' => "{$osn} : fin de support depuis le {$eol} (plus de correctifs de sécurité)", 'action' => 'Migrer vers une version supportée'];
                }
            }
        }
        if ($ref[0] === 'DatabaseInstance' && array_key_exists('is_onbackup', $node) && !(int) ($node['is_onbackup'] ?? 0)) {
            $w[] = ['type' => 'sauvegarde', 'gravité' => 'élevée', 'constat' => "Instance non sauvegardée d'après GLPI", 'action' => 'Mettre en place et tester la sauvegarde'];
        }
        $st = mb_strtolower((string) ($this->states[(int) ($node['states_id'] ?? 0)] ?? ''), 'UTF-8');
        if ($st !== '' && preg_match('/répar|repar|panne|rebut|hs|hors service|défect|defect/u', $st)) {
            $w[] = ['type' => 'statut', 'gravité' => 'élevée', 'constat' => "Statut « {$st} »", 'action' => 'Remettre en service ou basculer les dépendances'];
        }
        $n = $this->incidents[$key] ?? 0;
        if ($n >= 3) {
            $w[] = ['type' => 'incidents', 'gravité' => 'élevée', 'constat' => "{$n} incidents en 90 jours", 'action' => 'Ouvrir un problème pour en chercher la cause'];
        } elseif ($n) {
            $w[] = ['type' => 'incidents', 'gravité' => 'info', 'constat' => "{$n} incident(s) en 90 jours"];
        }
        if (!empty($this->problems[$key])) {
            $w[] = ['type' => 'problèmes', 'gravité' => 'moyenne', 'constat' => "{$this->problems[$key]} problème(s) ouvert(s)"];
        }
        return $w;
    }

    public function analyse(int $top): array
    {
        $nodes = array_keys($this->out + $this->inn);
        if (!$nodes) {
            return ['statut' => 'graphe vide', 'conseil' => "Aucune dépendance connue : lance d'abord glpi_impact_build (et complète les points manquants)."];
        }
        $ranked = [];
        foreach ($nodes as $key) {
            $ref = $this->refs[$key];
            $down = $this->downstream($key);
            if (!$down) {
                continue;
            }
            $sc = 0.0;
            $by_type = [];
            $apps = [];
            foreach ($down as $dk) {
                $d = $this->refs[$dk];
                $crit = (int) ($this->infocom[$dk]['businesscriticities_id'] ?? 0) ? 1 : 0;
                $sc += (Impact::WEIGHTS[$d[0]] ?? 1) + 2 * $crit;
                $tl = Common::typeLabel($d[0], true);
                $by_type[$tl] = ($by_type[$tl] ?? 0) + 1;
                if ($d[0] === 'Appliance') {
                    $apps[] = $this->g->name($d);
                }
            }
            $weak = $this->weaknesses($key, $ref, count($down));
            $sc *= 1 + 0.25 * count(array_filter($weak, fn($x) => $x['gravité'] === 'élevée'));
            $ranked[] = ['ref' => $ref, 'élément' => $this->g->label($ref), 'score' => round($sc, 1), 'touchés_si_panne' => count($down), 'détail' => $by_type,
                'applications_touchées' => $apps, 'dépend_de' => count($this->inn[$key] ?? []), 'faiblesses' => $weak];
        }
        usort($ranked, fn($a, $b) => $b['score'] <=> $a['score']);
        $top_list = array_slice($ranked, 0, $top);
        $spof = [];
        $questions = [];
        $actions = [];
        foreach ($top_list as $r) {
            if ($r['touchés_si_panne'] >= 2 || $r['applications_touchées']) {
                $spof[] = "{$r['élément']} : {$r['touchés_si_panne']} élément(s) tombent avec lui"
                    . ($r['applications_touchées'] ? ' dont ' . implode(', ', array_slice($r['applications_touchées'], 0, 5)) : '');
                if (count($questions) < 6) {
                    $questions[] = "{$r['élément']} est-il doublé (second équipement, cluster, réplica, lien de secours) ? Sinon c'est un point unique de défaillance.";
                }
            }
            foreach ($r['faiblesses'] as $w) {
                if ($w['gravité'] !== 'info' && !empty($w['action'])) {
                    $actions[] = ['priorité' => $w['gravité'], 'élément' => $r['élément'], 'action' => $w['action'], 'pourquoi' => "{$r['touchés_si_panne']} élément(s) dépendent de lui"];
                }
            }
        }
        usort($actions, fn($a, $b) => ($a['priorité'] === 'élevée' ? 0 : 1) <=> ($b['priorité'] === 'élevée' ? 0 : 1));
        $blind = [];
        foreach ($this->g->nodesOf('Appliance') as $key => $n) {
            if (empty($this->inn[$key])) {
                $blind[] = $this->g->label($n['_ref']);
            }
        }
        $crit_refs = array_map(fn($r) => $r['ref'], array_slice($top_list, 0, 5));
        $sub = [];
        $frontier = array_map([ImpactGraph::class, 'k'], $crit_refs);
        for ($d = 0; $d < 3; $d++) {
            $next = [];
            foreach ($frontier as $nk) {
                foreach (array_keys($this->out[$nk] ?? []) as $k) {
                    if (!isset($sub[$nk . '>' . $k])) {
                        $sub[$nk . '>' . $k] = $this->edges[$nk . '>' . $k];
                        $next[] = $k;
                    }
                }
            }
            $frontier = $next;
        }
        return [
            'synthèse' => ['éléments_dans_le_graphe' => count($nodes), 'liens' => count($this->edges),
                'dont_liens_déduits_non_enregistrés' => count(array_filter($this->edges, fn($e) => !empty($e['déduit']))),
                'points_uniques_de_défaillance_probables' => count($spof), 'applications_sans_dépendance_connue' => count($blind)],
            'éléments_les_plus_critiques' => array_map(function ($r) {
                unset($r['ref']);
                $r['détail'] = $r['détail'] ?: new \stdClass();
                return $r;
            }, $top_list),
            'points_uniques_de_défaillance_probables' => $spof,
            'actions_recommandées' => array_slice($actions, 0, 30),
            'applications_sans_dépendance_connue' => $blind,
            'questions_redondance' => $questions,
            'schéma_mermaid' => $sub ? $this->g->mermaid(array_slice(array_values($sub), 0, 120), null, $crit_refs) : null,
            'limites' => 'GLPI ne modélise pas la redondance : chaque lien est une dépendance stricte ; confirmer avec l\'utilisateur (questions_redondance). '
                . 'Score : éléments touchés pondérés (application 5, base 3, réseau 2, poste 1) et criticité métier des informations financières.',
            'consigne' => 'Présente un rapport clair : les 5 éléments les plus critiques, les points uniques de défaillance, les actions par priorité, et dessine '
                . 'le schéma (critiques en rouge). Pose les questions de redondance. Propose d\'en faire un document pour le client.',
        ];
    }

}
