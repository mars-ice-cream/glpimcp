<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced;

use GlpiPlugin\Glpimcp\Mcp\ToolException;

/** Formulaires : création en langage naturel, destinations, audit des formulaires jumeaux, consolidation */
final class Forms
{
    public const QUESTION_TYPES = ['texte_court', 'texte_long', 'email', 'nombre', 'date', 'date_heure', 'heure', 'choix_unique', 'choix_multiple', 'liste',
        'demandeur', 'observateur', 'technicien', 'urgence', 'type_demande', 'categorie', 'lieu', 'objet_glpi', 'intitule_glpi',
        'mes_materiels', 'fichier'];
    public const FORM_CLASS = 'Glpi\\Form\\Form';
    public const DEST_CLASS = 'Glpi\\Form\\Destination\\FormDestination';
    public const DEST_TYPES = ['Glpi\\Form\\Destination\\FormDestinationTicket' => 'ticket', 'Glpi\\Form\\Destination\\FormDestinationChange' => 'changement',
        'Glpi\\Form\\Destination\\FormDestinationProblem' => 'probleme'];

    // ------------------------------------------------------------------ schémas

    private static function o(array $props, array $required = []): array
    {
        $s = ['type' => 'object', 'properties' => (object) $props];
        if ($required) {
            $s['required'] = $required;
        }
        return $s;
    }

    private static function s(string $d, ?array $enum = null): array
    {
        return ['type' => 'string', 'description' => $d] + ($enum ? ['enum' => $enum] : []);
    }

    private static function b(string $d): array
    {
        return ['type' => 'boolean', 'description' => $d];
    }

    private static function a(array $items, ?string $d = null): array
    {
        return ['type' => 'array', 'items' => $items] + ($d ? ['description' => $d] : []);
    }

    private static function actors(): array
    {
        return self::o([
            'strategies' => self::a(['type' => 'string'], 'form_filler, form_filler_supervisor, from_template, last_valid_answer…'),
            'users' => self::a(['type' => ['integer', 'string']]), 'groups' => self::a(['type' => ['integer', 'string']]),
            'questions' => self::a(['type' => 'string'], 'Intitulés des questions qui fournissent les acteurs'),
        ]);
    }

    public static function destinationFields(): array
    {
        return [
            'title' => self::s('Titre de l\'objet créé ; {{Intitulé de question}} est remplacé par la réponse'),
            'entity' => ['type' => ['string', 'integer'], 'description' => '"demandeur" (entité de la personne : idéal pour un formulaire commun à plusieurs sites), "utilisateur", "formulaire", id ou "question:<intitulé>"'],
            'category' => ['type' => ['string', 'integer'], 'description' => 'id de catégorie ITIL ou "question:<intitulé>"'],
            'location' => ['type' => ['string', 'integer'], 'description' => 'id de lieu ou "question:<intitulé>"'],
            'urgency' => ['type' => ['string', 'integer'], 'description' => '1 à 5 ou "question:<intitulé>"'],
            'requesters' => self::actors(), 'observers' => self::actors(), 'assignees' => self::actors(),
            'validation' => ['description' => '{"users":[ids],"groups":[ids]} ou {"questions":[intitulés]} ou "aucune". Valideurs différents selon l\'entité : préférer des règles (glpi_rule_create).'],
        ];
    }

    public static function formSchema(): array
    {
        $question = self::o([
            'name' => self::s('Intitulé de la question'), 'type' => self::s('Type de question', self::QUESTION_TYPES), 'mandatory' => self::b('Obligatoire'),
            'description' => self::s('Aide affichée sous la question'), 'options' => self::a(['type' => 'string'], 'Options (choix_unique, choix_multiple, liste)'),
            'multiple' => self::b('Sélection multiple (liste, acteurs)'), 'default' => ['description' => 'Valeur par défaut'], 'default_now' => self::b('Date/heure : maintenant par défaut'),
            'itemtype' => self::s('Pour objet_glpi / intitule_glpi : type GLPI'),
            'show_if' => self::o(['question' => self::s('Intitulé de la question de référence (créée avant)'),
                'operator' => self::s('equals, not_equals, contains, not_contains, empty, not_empty, greater_than, less_than…'),
                'value' => ['description' => 'Valeur (libellé d\'option pour les choix)']]),
            'hide_if' => ['type' => 'object', 'description' => 'Comme show_if, mais masque la question'],
        ], ['name', 'type']);
        return self::o([
            'name' => self::s('Nom du formulaire'), 'description' => self::s('Description affichée dans le catalogue'), 'header' => self::s('Texte d\'introduction'),
            'forms_categories_id' => ['type' => 'integer', 'description' => 'Catégorie du catalogue de services'], 'entities_id' => ['type' => 'integer', 'description' => 'Entité (défaut : entité active)'],
            'is_active' => self::b('Actif immédiatement (défaut : oui)'), 'is_draft' => self::b('Créer en brouillon'),
            'destination' => self::o(self::destinationFields() + ['type' => self::s('incident, demande ou "question:<intitulé>"')]),
            'destinations' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => true], 'description' =>
                'Plusieurs destinations, éventuellement conditionnelles (remplace « destination ») : [{"type":"ticket|changement|probleme","name":"…",'
                . '"when":"toujours" ou {"mode":"si|sauf_si","conditions":[{"question","operator","value","logic":"et|ou"}]}, + champs de destination '
                . '(title, entity, category, validation, assignees…, type_ticket: incident|demande)}]'],
            'translations' => ['type' => 'object', 'additionalProperties' => true, 'description' => 'Par langue (en_GB, it_IT…) : {"name","description","header","sections":{"<section>":{"name","description"}},'
                . '"questions":{"<question>":{"name","description","options":{"<libellé>":"<traduction>"}}}}'],
            'access' => self::o(['users_id' => self::a(['type' => 'integer']), 'groups_id' => self::a(['type' => 'integer']), 'profiles_id' => self::a(['type' => 'integer'])]),
            'sections' => self::a(self::o(['name' => self::s('Titre de la section'), 'description' => self::s('Description'), 'comment' => self::s('Bloc de texte informatif'),
                'questions' => self::a($question)], ['name', 'questions'])),
        ], ['name', 'sections']);
    }

    // ------------------------------------------------------------------ destinations

    public static function destinations(Socle $socle, array $args): array
    {
        $action = (string) ($args['action'] ?? '');
        $fid = (int) ($args['form_id'] ?? 0);
        if (!$fid) {
            throw new ToolException('form_id manquant.');
        }
        if ($action === 'lister') {
            $d = $socle->call('glpi_form_get', ['id' => $fid, 'details' => true]);
            return ['formulaire' => $d['nom'] ?? null, 'destinations' => $d['administration']['destinations'] ?? []];
        }
        $form = $socle->call('glpi_form_get', ['id' => $fid]);
        $spec = (array) ($args['destination'] ?? []);
        if ($action === 'ajouter') {
            $op = ['op' => 'form_destination_add', 'forms_id' => $fid, 'spec' => $spec ?: new \stdClass()];
            $label = Common::t($spec['name'] ?? null) ? $spec['name'] : (Common::t($spec['type'] ?? null) ? $spec['type'] : 'ticket');
            $summary = "Ajout de la destination « {$label} » au formulaire « {$form['nom']} »";
        } elseif (in_array($action, ['modifier', 'supprimer'], true)) {
            $did = (int) ($args['destination_id'] ?? 0);
            $rows = $socle->exportAll(self::DEST_CLASS, ['forms_forms_id', 'itemtype', 'name'], ['id' => $did]);
            if (!$rows || (int) $rows[0]['forms_forms_id'] !== $fid) {
                throw new ToolException("Cette destination n'existe pas ou n'appartient pas à ce formulaire.");
            }
            if ($action === 'modifier') {
                $spec['name'] ??= $rows[0]['name'];
                $spec['type'] ??= self::DEST_TYPES[$rows[0]['itemtype']] ?? 'ticket';
                $op = ['op' => 'form_destination_update', 'forms_id' => $fid, 'destination_id' => $did, 'spec' => $spec];
                $summary = "Modification de la destination « {$spec['name']} » du formulaire « {$form['nom']} »";
            } else {
                $op = ['op' => 'delete', 'itemtype' => self::DEST_CLASS, 'id' => $did, 'purge' => true];
                $summary = "Suppression de la destination « {$rows[0]['name']} » du formulaire « {$form['nom']} »";
            }
        } else {
            throw new ToolException('Action inconnue.');
        }
        return $socle->apply($summary, [$op], 'Assistant IA — formulaires');
    }

    // ------------------------------------------------------------------ audit des formulaires jumeaux

    private static function jaccard(array $a, array $b): float
    {
        if (!$a && !$b) {
            return 1.0;
        }
        $a = array_flip($a);
        $b = array_flip($b);
        return count(array_intersect_key($a, $b)) / max(1, count($a + $b));
    }

    private static function multiset(array $a, array $b): float
    {
        if (!$a && !$b) {
            return 1.0;
        }
        $ca = array_count_values(array_map('strval', $a));
        $cb = array_count_values(array_map('strval', $b));
        $n = 0;
        foreach ($ca as $k => $c) {
            $n += min($c, $cb[$k] ?? 0);
        }
        return $n / max(count($a), count($b));
    }

    /** @return int[][] */
    public static function families(array $forms, array $entity_names, float $threshold): array
    {
        $sig = [];
        foreach ($forms as $fid => $f) {
            $qs = [];
            foreach ($f['sections'] ?? [] as $sec) {
                foreach ($sec['questions'] ?? [] as $q) {
                    $qs[] = $q;
                }
            }
            $ewords = array_flip(explode(' ', Common::norm($entity_names[$f['entity']] ?? '')));
            $title = implode(' ', array_filter(explode(' ', Common::norm($f['nom'] ?? '')), fn($w) => !isset($ewords[$w])));
            $sig[$fid] = ['names' => array_values(array_unique(array_map(fn($q) => Common::norm($q['intitulé'] ?? ''), $qs))),
                'types' => array_map(fn($q) => (string) ($q['type'] ?? ''), $qs), 'title' => $title];
        }
        $ids = array_keys($sig);
        $parent = array_combine($ids, $ids) ?: [];
        $find = function ($x) use (&$parent) {
            while ($parent[$x] !== $x) {
                $parent[$x] = $parent[$parent[$x]];
                $x = $parent[$x];
            }
            return $x;
        };
        $n = count($ids);
        for ($k = 0; $k < $n; $k++) {
            for ($l = $k + 1; $l < $n; $l++) {
                $A = $sig[$ids[$k]];
                $B = $sig[$ids[$l]];
                $jt = self::multiset($A['types'], $B['types']);
                $sc = 0.45 * self::jaccard($A['names'], $B['names']) + 0.35 * $jt + 0.20 * Common::ratio($A['title'], $B['title']);
                if ($jt === 1.0 && count($A['types']) >= 3) {
                    $sc = max($sc, 0.6);
                }
                if ($sc >= $threshold) {
                    $parent[$find($ids[$k])] = $find($ids[$l]);
                }
            }
        }
        $groups = [];
        foreach ($ids as $x) {
            $groups[$find($x)][] = $x;
        }
        return array_values(array_filter($groups, fn($g) => count($g) > 1));
    }

    public static function commonAncestor(array $entity_ids, array $parents): int
    {
        $path = function (int $e) use ($parents): array {
            $out = [$e];
            $seen = [$e => true];
            while ($e !== 0 && isset($parents[$e]) && !isset($seen[$parents[$e]])) {
                $e = $parents[$e];
                $out[] = $e;
                $seen[$e] = true;
            }
            return array_reverse($out);
        };
        $paths = array_map($path, array_values(array_unique(array_map('intval', $entity_ids))));
        $common = $paths[0] ?? [];
        foreach (array_slice($paths, 1) as $p) {
            $common = array_values(array_filter($common, fn($x) => in_array($x, $p, true)));
        }
        return $common ? (int) end($common) : 0;
    }

    public static function audit(Socle $socle, array $args): array
    {
        $filters = [];
        if (!Common::t($args['include_inactive'] ?? null)) {
            $filters['is_active'] = 1;
        }
        if (Common::t($args['forms_id'] ?? null)) {
            $filters['id'] = ['op' => 'IN', 'value' => array_map('intval', (array) $args['forms_id'])];
        }
        $rows = array_slice($socle->exportAll(self::FORM_CLASS, ['name', 'entities_id', 'is_active'], $filters ?: null), 0, 500);
        $ename = [];
        $parents = [];
        foreach ($socle->exportAll('Entity', ['name', 'completename', 'entities_id']) as $e) {
            $id = (int) $e['id'];
            $ename[$id] = Common::t($e['completename'] ?? null) ? $e['completename'] : $e['name'];
            if ($id !== 0) {
                $parents[$id] = (int) ($e['entities_id'] ?? 0);
            }
        }
        $forms = [];
        foreach ($rows as $r) {
            try {
                $d = $socle->call('glpi_form_get', ['id' => (int) $r['id'], 'details' => true]);
            } catch (ToolException) {
                continue;
            }
            $d = (array) $d;
            $d['entity'] = (int) $r['entities_id'];
            $d['adm'] = (array) ($d['administration'] ?? []);
            $forms[(int) $r['id']] = $d;
        }
        $threshold = Common::t($args['family_threshold'] ?? null) ? (float) $args['family_threshold'] : 0.55;
        $fams = self::families($forms, $ename, $threshold);
        $in_family = [];
        $out = [];
        foreach ($fams as $k => $members_ids) {
            $members = [];
            $qsets = [];
            foreach ($members_ids as $fid) {
                $in_family[$fid] = true;
                $f = $forms[$fid];
                $qs = [];
                foreach ($f['sections'] ?? [] as $sec) {
                    foreach ($sec['questions'] ?? [] as $q) {
                        $qs[] = $q;
                    }
                }
                $qsets[$fid] = array_map(fn($q) => mb_strtolower(trim((string) $q['intitulé']), 'UTF-8'), $qs);
                $members[] = [
                    'id' => $fid, 'nom' => $f['nom'], 'entité' => ['id' => $f['entity'], 'nom' => $ename[$f['entity']] ?? null],
                    'langue_principale_estimée' => $f['adm']['langue_principale_estimée'] ?? null, 'traductions' => $f['adm']['traductions'] ?? [],
                    'questions' => array_map(fn($q) => ['intitulé' => $q['intitulé'], 'type' => $q['type'], 'obligatoire' => $q['obligatoire'] ?? null]
                        + (Common::t($q['options'] ?? null) ? ['options' => $q['options']] : []), $qs),
                    'destinations' => $f['adm']['destinations'] ?? [],
                ];
            }
            $langs = [];
            foreach ($members as $m) {
                $l = (string) $m['langue_principale_estimée'];
                $langs[$l] = ($langs[$l] ?? 0) + 1;
            }
            $main = array_keys($langs, max($langs))[0];
            $same = array_values(array_filter($members, fn($m) => (string) $m['langue_principale_estimée'] === (string) $main));
            $common = $qsets[$same[0]['id']];
            foreach (array_slice($same, 1) as $m) {
                $common = array_values(array_filter($common, fn($q) => in_array($q, $qsets[$m['id']], true)));
            }
            $alignment = [];
            $maxq = max(array_map(fn($m) => count($m['questions']), $members));
            for ($rank = 0; $rank < $maxq; $rank++) {
                $row = [];
                foreach ($members as $m) {
                    $row['#' . $m['id']] = $rank < count($m['questions'])
                        ? "{$m['questions'][$rank]['intitulé']} [{$m['questions'][$rank]['type']}]" : '—';
                }
                $alignment[] = $row;
            }
            $specific = [];
            foreach ($members as $m) {
                $v = array_values(array_filter($qsets[$m['id']], fn($q) => !in_array($q, $common, true)));
                if ($v) {
                    $specific["{$m['nom']} (#{$m['id']})"] = $v;
                }
            }
            $validators = [];
            foreach ($members as $m) {
                foreach ($m['destinations'] as $d) {
                    foreach ((array) ($d['validation'] ?? []) as $v) {
                        if (is_array($v) && Common::t($v['valideurs'] ?? null)) {
                            $validators[(string) $m['entité']['nom']] = $v['valideurs'];
                        }
                    }
                }
            }
            $anc = self::commonAncestor(array_map(fn($m) => $m['entité']['id'], $members), $parents);
            $ents = array_values(array_unique(array_map(fn($m) => (string) $m['entité']['nom'], $members)));
            sort($ents, SORT_STRING);
            $all_langs = [];
            foreach ($members as $m) {
                foreach ([$m['langue_principale_estimée'], ...(array) $m['traductions']] as $l) {
                    if (Common::t($l)) {
                        $all_langs[] = (string) $l;
                    }
                }
            }
            $all_langs = array_values(array_unique($all_langs));
            sort($all_langs, SORT_STRING);
            $anc_name = $ename[$anc] ?? null;
            $out[] = [
                'famille' => $k + 1, 'formulaires' => $members, 'entités' => $ents,
                'entité_commune_proposée' => ['id' => $anc, 'nom' => $anc_name], 'questions_communes' => $common,
                'questions_spécifiques' => $specific ?: new \stdClass(), 'alignement_questions' => $alignment, 'langues' => $all_langs,
                'valideurs_par_entité' => $validators ?: new \stdClass(),
                'piste' => "Un formulaire unique dans « {$anc_name} » (récursif), destination entity=\"demandeur\" (pas de question « site »), une catégorie dédiée, "
                    . "puis une règle par entité « entité + catégorie → validation par le groupe de valideurs de l'entité », traductions reprises des versions en "
                    . 'langue étrangère, et désactivation des anciens formulaires (sans suppression : les réponses passées restent liées).',
            ];
        }
        $alone = [];
        foreach ($forms as $fid => $f) {
            if (!isset($in_family[$fid])) {
                $alone[] = ['id' => $fid, 'nom' => $f['nom'], 'entité' => $ename[$f['entity']] ?? null,
                    'nb_questions' => array_sum(array_map(fn($sec) => count($sec['questions'] ?? []), $f['sections'] ?? [])),
                    'langue' => $f['adm']['langue_principale_estimée'] ?? null];
            }
        }
        return ['nb_formulaires' => count($forms), 'nb_familles' => count($out), 'familles' => $out, 'formulaires_isolés' => $alone,
            'suite' => 'Pour une famille : propose le formulaire unique (questions, traductions, valideurs par entité), puis glpi_form_consolidate.'];
    }

    // ------------------------------------------------------------------ consolidation

    public static function consolidate(Socle $socle, array $args): array
    {
        $switch = Common::t($args['switch_now'] ?? null);
        $sources = array_map('intval', (array) ($args['source_forms'] ?? []));
        $visible = [];
        if ($sources) {
            foreach ($socle->exportAll(self::FORM_CLASS, ['name'], ['id' => ['op' => 'IN', 'value' => $sources]]) as $r) {
                $visible[] = (int) $r['id'];
            }
        }
        $missing = array_values(array_filter($sources, fn($x) => !in_array($x, $visible, true)));
        if ($missing) {
            throw new ToolException('Formulaires introuvables ou non visibles : [' . implode(', ', $missing) . ']');
        }
        $ops = [];
        $grefs = [];
        foreach ((array) ($args['groups'] ?? []) as $g) {
            $ref = 'grp_' . preg_replace('/[^a-z0-9_]/i', '_', (string) $g['ref']);
            $grefs[(string) $g['ref']] = $ref;
            $ops[] = ['op' => 'add', 'itemtype' => 'Group', 'ref' => $ref, 'input' => [
                'name' => (string) $g['name'], 'entities_id' => array_key_exists('entity', $g) && $g['entity'] !== null ? Rules::resolveValue($socle, 'entity', $g['entity']) : 0,
                'is_recursive' => 1, 'is_requester' => 0, 'is_watcher' => 0, 'is_assign' => 0, 'is_task' => 0, 'is_notify' => 1, 'is_itemgroup' => 0,
                'is_usergroup' => 1, 'is_manager' => 1,
                'comment' => Common::t($g['comment'] ?? null) ? (string) $g['comment'] : 'Valideurs — créé lors de la consolidation de formulaires (assistant IA)']];
            foreach ((array) ($g['members'] ?? []) as $m) {
                $ops[] = ['op' => 'add', 'itemtype' => 'Group_User', 'input' => ['groups_id' => '@ref:' . $ref, 'users_id' => Rules::resolveValue($socle, 'user', $m)]];
            }
        }
        $fix = function ($v) use (&$fix, $grefs) {
            if (is_string($v) && str_starts_with($v, '@ref:') && isset($grefs[substr($v, 5)])) {
                return '@ref:' . $grefs[substr($v, 5)];
            }
            if (is_array($v)) {
                return array_map($fix, $v);
            }
            return $v;
        };
        $form = $fix((array) ($args['form'] ?? []));
        if (!$switch) {
            $form['is_active'] = 0;
        }
        $ops[] = ['op' => 'form_build', 'ref' => 'new_form', 'spec' => $form];
        foreach (array_values((array) ($args['rules'] ?? [])) as $k => $rule) {
            $rule = $fix((array) $rule);
            if (!$switch) {
                $rule['active'] = false;
            }
            array_push($ops, ...Rules::ruleOps($socle, $rule, "cons_rule_{$k}"));
        }
        if ($switch) {
            foreach ($sources as $sid) {
                $ops[] = ['op' => 'update', 'itemtype' => self::FORM_CLASS, 'id' => $sid, 'input' => ['is_active' => 0]];
            }
        }
        $summary = Common::t($args['summary'] ?? null) ? (string) $args['summary'] : sprintf('Consolidation de %d formulaires en un seul', count($sources));
        $res = $socle->apply($summary, $ops, 'Assistant IA — formulaires');
        $res['mode'] = $switch ? 'bascule immédiate : nouveau formulaire et règles actifs, anciens formulaires désactivés'
            : 'mode test : nouveau formulaire et règles créés INACTIFS ; les anciens restent en service';
        if (!$switch) {
            $res['pour_basculer_ensuite'] = 'Après confirmation et test, glpi_update_items : nouveau formulaire (is_active=1), chaque règle créée (RuleTicket, '
                . 'is_active=1) et chaque ancien formulaire (is_active=0) : ' . implode(', ', $sources) . '.';
        }
        return $res;
    }
}
