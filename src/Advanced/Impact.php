<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced;

use DateTimeImmutable;
use GlpiPlugin\Glpimcp\Mcp\ToolException;

/** Analyse d'impact : construction du graphe, requêtes « qui est touché si… », faiblesses de l'infrastructure */
final class Impact
{
    public const WEIGHTS = ['Appliance' => 5, 'DatabaseInstance' => 3, 'Database' => 3, 'NetworkEquipment' => 2, 'Rack' => 2, 'Enclosure' => 2, 'Cluster' => 3, 'Computer' => 1];
    public const OS_EOL = [
        ['windows\s*xp', '2014-04-08'], ['windows\s*7\b', '2020-01-14'], ['windows\s*8(\.1)?\b', '2023-01-10'], ['windows\s*10\b', '2025-10-14'],
        ['server\s*2008', '2020-01-14'], ['server\s*2012', '2023-10-10'], ['server\s*2016', '2027-01-12'], ['centos.*\b[67]\b', '2024-06-30'],
        ['debian.*\b(8|9|10)\b', '2024-06-30'], ['ubuntu.*\b(14|16|18)\.04', '2023-05-31'], ['ubuntu.*20\.04', '2025-05-31'],
    ];

    public static function build(Socle $socle, array $args): array
    {
        $g = (new ImpactGraph($socle))->collect();
        $deduce = !array_key_exists('deduce', $args) || Common::t($args['deduce']);
        $deduced = $deduce ? $g->missingEdges() : [];
        $ops = [];
        $lines = [];
        $created = [];
        $n = 0;

        $rel = fn(array $src, array $imp, string $prov) => ['op' => 'add', 'itemtype' => 'ImpactRelation', 'input' => [
            'name' => mb_substr($prov, 0, 255), 'itemtype_source' => $src[0], 'items_id_source' => $src[1],
            'itemtype_impacted' => $imp[0], 'items_id_impacted' => $imp[1]]];

        foreach ($deduced as $e) {
            $ops[] = $rel($e['src'], $e['imp'], 'Inventaire GLPI : ' . $e['why']);
            $lines[] = sprintf('%s → %s (%s)', $g->label($e['src']), $g->label($e['imp']), $e['why']);
        }

        $ref_or_create = function (array $spec, string $prov) use ($g, &$ops, &$created, &$n): array {
            $r = $g->resolve($spec, Common::t($spec['create'] ?? null));
            if ($r !== null) {
                return $r;
            }
            $t = ImpactGraph::canonicalType($spec['itemtype']);
            $k = $t . '|' . mb_strtolower(trim((string) $spec['name']), 'UTF-8');
            if (!isset($created[$k])) {
                $n++;
                $ref = "impact_{$n}";
                $inp = ['name' => trim((string) $spec['name']), 'comment' => "Créé par l'assistant IA (source : {$prov}) — à confirmer par l'inventaire."];
                foreach (['uuid', 'serial'] as $f) {
                    if (Common::t($spec[$f] ?? null) && $t === 'Computer') {
                        $inp[$f] = (string) $spec[$f];
                    }
                }
                $ops[] = ['op' => 'add', 'itemtype' => $t, 'ref' => $ref, 'input' => $inp];
                $created[$k] = [$t, '@ref:' . $ref];
            }
            return $created[$k];
        };
        $desc = fn(array $ref, array $spec) => is_string($ref[1]) ? '« ' . ($spec['name'] ?? '?') . ' » (à créer)' : $g->label($ref);

        foreach ((array) ($args['add_links'] ?? []) as $link) {
            $prov = trim((string) ($link['provenance'] ?? ''));
            if ($prov === '') {
                $prov = "indiqué par l'utilisateur";
            }
            $src = $ref_or_create((array) $link['source'], $prov);
            foreach ((array) ($link['impacted'] ?? []) as $ispec) {
                $imp = $ref_or_create((array) $ispec, $prov);
                if (!ImpactGraph::same($src, $imp)) {
                    $ops[] = $rel($src, $imp, 'Via IA — ' . $prov);
                    $lines[] = sprintf('%s → %s (%s)', $desc($src, (array) $link['source']), $desc($imp, (array) $ispec), $prov);
                }
            }
        }

        // Dédoublonnage (liens répétés ou déjà enregistrés)
        $known = [];
        foreach ($g->existing as $r) {
            $known[$r['itemtype_source'] . '|' . (int) $r['items_id_source'] . '|' . $r['itemtype_impacted'] . '|' . (int) $r['items_id_impacted']] = true;
        }
        $seen = [];
        $final = [];
        foreach ($ops as $op) {
            if ($op['itemtype'] === 'ImpactRelation') {
                $ip = $op['input'];
                $k = $ip['itemtype_source'] . '|' . $ip['items_id_source'] . '|' . $ip['itemtype_impacted'] . '|' . $ip['items_id_impacted'];
                if (isset($seen[$k]) || isset($known[$k])) {
                    continue;
                }
                $seen[$k] = true;
            }
            $final[] = $op;
        }
        if (count($final) > 600) {
            throw new ToolException(count($final) . ' opérations : trop pour une seule action. Procède par morceaux (add_links) ou désactive deduce.');
        }

        $all_edges = [];
        foreach ($g->edges as $k => $e) {
            $all_edges[] = $e + ['déduit' => isset($deduced[$k])];
        }
        $analysis = [
            'liens_connus_dans_glpi' => count($g->existing), 'liens_déduits_à_créer' => count($deduced),
            'schéma_mermaid' => $all_edges ? $g->mermaid(array_slice($all_edges, 0, 150)) : null,
            'légende' => 'A --> B : si A tombe, B est touché. Pointillés : lien déduit, pas encore enregistré dans GLPI.',
            'points_manquants' => array_values($g->questions),
            'consigne' => 'Dessine le schéma. Pour les points manquants, cherche d\'abord dans tes autres sources (en citant la source), puis pose à '
                . 'l\'utilisateur seulement le reste, regroupé et simple ; renvoie les réponses dans add_links avec leur provenance.',
        ];
        if ($g->skipped) {
            $sk = array_keys($g->skipped);
            sort($sk, SORT_STRING);
            $analysis['types_non_activés_pour_l_analyse_d_impact'] = $sk;
        }
        if (Common::t($args['questions_only'] ?? null) || !$final) {
            return array_merge($analysis, ['statut' => !$final ? 'rien à créer' : 'analyse seule']);
        }
        $nb = count(array_filter($final, fn($o) => $o['itemtype'] === 'ImpactRelation'));
        $summary = Common::t($args['summary'] ?? null) ? (string) $args['summary']
            : "Analyse d'impact : {$nb} lien(s) de dépendance" . ($created ? ', ' . count($created) . ' élément(s) créé(s)' : '');
        $res = $socle->apply($summary, $final, "Assistant IA — analyse d'impact");
        return array_merge(['liens_lisibles' => array_slice($lines, 0, 200)], $res, $analysis);
    }

    public static function query(Socle $socle, array $args): array
    {
        $g = new ImpactGraph($socle);
        $inc = !array_key_exists('include_deduced', $args) || Common::t($args['include_deduced']);
        if ($inc) {
            $g->collect();
        } else {
            $g->loadExisting();
        }
        $start = $g->resolve($args);
        $direction = Common::t($args['direction'] ?? null) ? (string) $args['direction'] : 'impacts';
        $depth = max(1, min(8, (int) ($args['depth'] ?? 0) ?: 4));
        $edges_all = array_values($g->allEdges($inc));
        $nodes = [ImpactGraph::k($start) => $start];
        $edges = [];
        $frontier = [$start];
        for ($d = 0; $d < $depth; $d++) {
            $next = [];
            foreach ($frontier as $nref) {
                foreach ($edges_all as $e) {
                    $hit = null;
                    if (in_array($direction, ['impacts', 'both'], true) && ImpactGraph::same($e['src'], $nref)) {
                        $hit = $e['imp'];
                    } elseif (in_array($direction, ['depends', 'both'], true) && ImpactGraph::same($e['imp'], $nref)) {
                        $hit = $e['src'];
                    }
                    if ($hit === null) {
                        continue;
                    }
                    $edges[ImpactGraph::k($e['src']) . '>' . ImpactGraph::k($e['imp'])] = $e;
                    if (!isset($nodes[ImpactGraph::k($hit)])) {
                        $nodes[ImpactGraph::k($hit)] = $hit;
                        $next[] = $hit;
                    }
                }
            }
            $frontier = $next;
            if (!$frontier) {
                break;
            }
        }
        $others = array_values(array_filter($nodes, fn($r) => !ImpactGraph::same($r, $start)));
        $by_type = [];
        foreach ($others as $r) {
            $by_type[Common::typeLabel($r[0], true)][] = $g->name($r) . " (#{$r[1]})";
        }
        $ded = count(array_filter($edges, fn($e) => !empty($e['déduit'])));
        $liens = [];
        foreach (array_slice(array_values($edges), 0, 100) as $e) {
            $liens[] = $g->label($e['src']) . ' → ' . $g->label($e['imp'])
                . (!empty($e['déduit']) ? " (déduit : {$e['why']}, non enregistré)" : (!in_array($e['why'], ['', 'lien GLPI'], true) ? " ({$e['why']})" : ''));
        }
        return [
            'élément' => $g->label($start),
            'question' => ['depends' => 'de quoi dépend cet élément', 'both' => 'dépendances dans les deux sens'][$direction] ?? 'ce qui est touché si cet élément tombe',
            'nombre' => count($others), 'par_type' => $by_type ?: new \stdClass(), 'liens_déduits_non_enregistrés' => $ded,
            'liens' => $liens,
            'schéma_mermaid' => $edges ? $g->mermaid(array_values($edges), $start) : null,
            'voir_dans_glpi' => 'onglet « Analyse d\'impact » de la fiche dans GLPI',
            'conseil' => !$edges ? 'Aucun lien connu : lance glpi_impact_build pour déduire les dépendances et poser les questions manquantes.'
                : ($ded ? 'Certains liens sont seulement déduits : glpi_impact_build les enregistre dans GLPI.' : null),
        ];
    }

    public static function addMonths(string $date, int $months): DateTimeImmutable
    {
        $d = new DateTimeImmutable(substr($date, 0, 10));
        $y = (int) $d->format('Y');
        $m = (int) $d->format('n') - 1 + $months;
        $y += intdiv($m, 12) - ($m < 0 && $m % 12 !== 0 ? 1 : 0);
        $m = (($m % 12) + 12) % 12 + 1;
        $last = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m)))->format('t');
        return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $m, min((int) $d->format('j'), $last)));
    }

    public static function risks(Socle $socle, array $args): array
    {
        $inc = !array_key_exists('include_deduced', $args) || Common::t($args['include_deduced']);
        $g = new ImpactGraph($socle);
        if ($inc) {
            $g->collect();
        } else {
            $g->loadExisting();
        }
        $top = max(1, min(50, (int) ($args['top'] ?? 0) ?: 15));
        return (new ImpactRisks($g, $inc))->analyse($top);
    }
}
