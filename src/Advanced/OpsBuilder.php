<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced;

use GlpiPlugin\Glpimcp\Mcp\ToolException;

/** Accumule les opérations du nettoyage logiciel (catégories / éditeurs créés au besoin, règles) */
final class OpsBuilder
{
    public array $ops = [];
    private array $cache = [];
    private int $n = 0;

    public function __construct(private Socle $socle)
    {
    }

    public function dropdown(string $itemtype, string $name): int|string
    {
        $name = trim($name);
        $k = $itemtype . '|' . mb_strtolower($name, 'UTF-8');
        if (isset($this->cache[$k])) {
            return $this->cache[$k];
        }
        if (Common::isDigits($name)) {
            return $this->cache[$k] = (int) $name;
        }
        $found = null;
        foreach ($itemtype === 'SoftwareCategory' ? ['completename', 'name'] : ['name'] as $f) {
            $found = Common::findOrNone($this->socle, $itemtype, $name, $f);
            if ($found) {
                break;
            }
        }
        if ($found) {
            return $this->cache[$k] = $found;
        }
        $ref = ($itemtype === 'SoftwareCategory' ? 'catégorie ' : 'éditeur ') . $name;
        $inp = ['name' => $name];
        if ($itemtype === 'SoftwareCategory') {
            $inp['softwarecategories_id'] = 0;
        }
        $this->ops[] = ['op' => 'add', 'itemtype' => $itemtype, 'ref' => $ref, 'input' => $inp];
        return $this->cache[$k] = '@ref:' . $ref;
    }

    public function rule(string $cls, string $name, int $condition, array $values, array $actions): void
    {
        $this->n++;
        $ref = 'swrule_' . $this->n;
        $this->ops[] = ['op' => 'add', 'itemtype' => $cls, 'ref' => $ref, 'input' => [
            'name' => mb_substr($name, 0, 255), 'description' => 'Créée via l\'assistant IA', 'sub_type' => $cls, 'match' => count($values) > 1 ? 'OR' : 'AND',
            'condition' => 0, 'is_active' => 1, 'entities_id' => 0, 'is_recursive' => 1]];
        foreach ($values as $v) {
            if ($condition === Software::REGEX_MATCH && !preg_match('/^\/.+\/[imsxu]*$/', $v)) {
                throw new ToolException("Règle « {$name} » : expression régulière invalide « {$v} » (format /.../i).");
            }
            $this->ops[] = ['op' => 'add', 'itemtype' => 'RuleCriteria', 'rule_class' => $cls,
                'input' => ['rules_id' => '@ref:' . $ref, 'criteria' => 'name', 'condition' => $condition, 'pattern' => $v]];
        }
        foreach ($actions as $a) {
            $this->ops[] = ['op' => 'add', 'itemtype' => 'RuleAction', 'rule_class' => $cls, 'input' => ['rules_id' => '@ref:' . $ref] + $a];
        }
    }
}
