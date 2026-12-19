<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced\Tools;

use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Mcp\ToolException;
use GlpiPlugin\Glpimcp\Advanced\Common;
use GlpiPlugin\Glpimcp\Advanced\AdvancedTool;
use GlpiPlugin\Glpimcp\Advanced\Rules;
use GlpiPlugin\Glpimcp\Advanced\Socle;

class RuleCreate extends AdvancedTool
{
    public function name(): string
    {
        return 'glpi_rule_create';
    }

    public function title(): string
    {
        return 'Créer des règles métier (tickets)';
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function isAvailable(Context $ctx): bool
    {
        return \RuleTicket::canCreate();
    }

    public function description(): string
    {
        return "Prépare des règles métier sur les tickets, décrites simplement (ex : « si entité = Site Lyon ET catégorie = Demande de matériel → validation "
            . 'par le groupe Valideurs Lyon »). Critères : ' . implode(', ', array_keys(Rules::CRITERIA)) . '. Opérateurs : ' . implode(', ', array_keys(Rules::OPERATORS))
            . '. Actions : ' . implode(', ', array_keys(Rules::ACTIONS)) . '. Valeurs : id ou nom exact. Aperçu puis glpi_confirm_action ; annulable depuis le journal.';
    }

    public function inputSchema(): array
    {
        return self::obj([
            'summary' => self::str('Résumé'),
            'rules'   => self::arr(Rules::schema(), null, ['minItems' => 1, 'maxItems' => 100]),
        ], ['rules']);
    }

    protected function run(Socle $socle, array $args, Context $ctx): mixed
    {
        $ops = [];
        foreach (array_values((array) ($args['rules'] ?? [])) as $k => $rule) {
            array_push($ops, ...Rules::ruleOps($socle, (array) $rule, "rule_{$k}"));
        }
        if (!$ops) {
            throw new ToolException('Aucune règle.');
        }
        $summary = Common::t($args['summary'] ?? null) ? (string) $args['summary'] : sprintf('Création de %d règle(s) métier', count($args['rules']));
        return $socle->apply($summary, $ops, 'Assistant IA — règles');
    }
}
