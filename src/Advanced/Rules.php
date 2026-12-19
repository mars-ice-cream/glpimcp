<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced;

use GlpiPlugin\Glpimcp\Mcp\ToolException;

/** Règles métier des tickets décrites en langage simple → règles GLPI natives (via le socle) */
final class Rules
{
    public const ONADD = 1;
    public const ONUPDATE = 2;
    public const CRITERIA = [
        'entite' => 'entities_id', 'categorie' => 'itilcategories_id', 'type' => 'type', 'titre' => 'name', 'contenu' => 'content', 'urgence' => 'urgency',
        'source' => 'requesttypes_id', 'demandeur' => '_users_id_requester', 'groupe_demandeur' => '_groups_id_of_requester',
        'lieu_demandeur' => '_locations_id_of_requester', 'profil' => 'profiles_id',
    ];
    public const OPERATORS = ['est' => 0, 'n_est_pas' => 1, 'contient' => 2, 'ne_contient_pas' => 3, 'commence_par' => 4, 'finit_par' => 5, 'sous' => 11, 'pas_sous' => 12];
    public const ACTIONS = [
        'validation_groupe' => ['groups_id_validate_any', 'add_validation', 'group'],
        'validation_membres_groupe' => ['groups_id_validate', 'add_validation', 'group'],
        'validation_utilisateur' => ['users_id_validate', 'add_validation', 'user'],
        'validation_responsable' => ['users_id_validate_requester_supervisor', 'add_validation', 'yes'],
        'attribuer_groupe' => ['_groups_id_assign', 'assign', 'group'],
        'attribuer_technicien' => ['_users_id_assign', 'assign', 'user'],
        'observateur_groupe' => ['_groups_id_observer', 'assign', 'group'],
        'observateur_utilisateur' => ['_users_id_observer', 'assign', 'user'],
        'categorie' => ['itilcategories_id', 'assign', 'category'],
        'urgence' => ['urgency', 'assign', 'int'],
        'type' => ['type', 'assign', 'int'],
    ];
    public const TYPE_MAP = [
        'user' => ['User', ['name']], 'group' => ['Group', ['completename', 'name']], 'entity' => ['Entity', ['completename', 'name']],
        'category' => ['ITILCategory', ['completename', 'name']], 'location' => ['Location', ['completename', 'name']],
    ];

    public static function resolveValue(Socle $socle, string $vtype, mixed $v): mixed
    {
        if (is_bool($v)) {
            return (int) $v;
        }
        if (is_int($v)) {
            return $v;
        }
        if (is_string($v) && str_starts_with($v, '@ref:')) {
            return $v;
        }
        if (Common::isDigits($v)) {
            return (int) $v;
        }
        $v = trim((string) (Common::t($v) ? $v : ''));
        if (in_array($vtype, ['yes', 'int'], true)) {
            return (int) ($v !== '' ? $v : 1);
        }
        if (isset(self::TYPE_MAP[$vtype])) {
            [$it, $fields] = self::TYPE_MAP[$vtype];
            return Common::find($socle, $it, $v, $fields);
        }
        return $v;
    }

    public static function criteriaValue(Socle $socle, string $key, mixed $v, int $op): mixed
    {
        if (in_array($op, [2, 3, 4, 5], true)) {
            return (string) $v;
        }
        return match ($key) {
            'entities_id' => self::resolveValue($socle, 'entity', $v),
            'itilcategories_id' => self::resolveValue($socle, 'category', $v),
            '_groups_id_of_requester' => self::resolveValue($socle, 'group', $v),
            '_users_id_requester' => self::resolveValue($socle, 'user', $v),
            '_locations_id_of_requester' => self::resolveValue($socle, 'location', $v),
            'type' => strtolower((string) $v) === 'incident' ? 1 : (strtolower((string) $v) === 'demande' ? 2 : $v),
            default => $v,
        };
    }

    public static function ruleOps(Socle $socle, array $spec, string $ref): array
    {
        $name = trim((string) ($spec['name'] ?? ''));
        if ($name === '') {
            throw new ToolException('La règle doit avoir un nom.');
        }
        if (!Common::t($spec['criteria'] ?? null) || !Common::t($spec['actions'] ?? null)) {
            throw new ToolException("La règle « {$name} » doit avoir au moins un critère et une action.");
        }
        $quand = Common::t($spec['quand'] ?? null) ? (string) $spec['quand'] : 'creation';
        $match = strtoupper((string) (Common::t($spec['match'] ?? null) ? $spec['match'] : 'ET'));
        $ops = [['op' => 'add', 'itemtype' => 'RuleTicket', 'ref' => $ref, 'input' => [
            'name' => mb_substr($name, 0, 255), 'description' => Common::t($spec['description'] ?? null) ? $spec['description'] : 'Créée via l\'assistant IA',
            'sub_type' => 'RuleTicket', 'match' => in_array($match, ['OU', 'OR'], true) ? 'OR' : 'AND',
            'condition' => ['modification' => self::ONUPDATE, 'les_deux' => self::ONADD | self::ONUPDATE][$quand] ?? self::ONADD,
            'is_active' => (!array_key_exists('active', $spec) || Common::t($spec['active'])) ? 1 : 0, 'entities_id' => 0, 'is_recursive' => 1]]];
        foreach ((array) $spec['criteria'] as $c) {
            $crit = (string) ($c['critere'] ?? '');
            $key = self::CRITERIA[$crit] ?? $crit;
            if (!in_array($key, self::CRITERIA, true)) {
                throw new ToolException(sprintf('Règle « %s » : critère « %s » inconnu. Critères : %s', $name, $key, implode(', ', array_keys(self::CRITERIA))));
            }
            $op_name = Common::t($c['operateur'] ?? null) ? (string) $c['operateur'] : 'est';
            if (!isset(self::OPERATORS[$op_name])) {
                throw new ToolException(sprintf('Règle « %s » : opérateur « %s » inconnu (%s).', $name, $op_name, implode(', ', array_keys(self::OPERATORS))));
            }
            $op = self::OPERATORS[$op_name];
            $ops[] = ['op' => 'add', 'itemtype' => 'RuleCriteria', 'rule_class' => 'RuleTicket', 'input' => [
                'rules_id' => '@ref:' . $ref, 'criteria' => $key, 'condition' => $op, 'pattern' => self::criteriaValue($socle, $key, $c['valeur'] ?? '', $op)]];
        }
        foreach ((array) $spec['actions'] as $a) {
            $d = self::ACTIONS[(string) ($a['action'] ?? '')] ?? null;
            if (!$d) {
                throw new ToolException(sprintf('Règle « %s » : action « %s » inconnue. Actions : %s', $name, (string) ($a['action'] ?? ''), implode(', ', array_keys(self::ACTIONS))));
            }
            [$field, $atype, $vtype] = $d;
            $ops[] = ['op' => 'add', 'itemtype' => 'RuleAction', 'rule_class' => 'RuleTicket', 'input' => [
                'rules_id' => '@ref:' . $ref, 'action_type' => $atype, 'field' => $field,
                'value' => self::resolveValue($socle, $vtype, array_key_exists('valeur', $a) ? $a['valeur'] : 1)]];
        }
        return $ops;
    }

    public static function schema(): array
    {
        $v = ['type' => ['string', 'integer'], 'description' => 'id ou nom'];
        return [
            'type' => 'object',
            'properties' => (object) [
                'name' => ['type' => 'string', 'description' => 'Nom de la règle'],
                'description' => ['type' => 'string', 'description' => 'Description'],
                'match' => ['type' => 'string', 'description' => 'ET ou OU entre les critères (défaut ET)', 'enum' => ['ET', 'OU']],
                'quand' => ['type' => 'string', 'description' => 'creation (défaut), modification, les_deux', 'enum' => ['creation', 'modification', 'les_deux']],
                'active' => ['type' => 'boolean', 'description' => 'Active (défaut oui)'],
                'criteria' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => (object) [
                    'critere' => ['type' => 'string', 'description' => 'Critère'], 'operateur' => ['type' => 'string', 'description' => 'Opérateur (défaut est)'], 'valeur' => $v,
                ], 'required' => ['critere', 'valeur']]],
                'actions' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => (object) [
                    'action' => ['type' => 'string', 'description' => 'Action'], 'valeur' => $v,
                ], 'required' => ['action']]],
            ],
            'required' => ['name', 'criteria', 'actions'],
        ];
    }
}
