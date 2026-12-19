<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced\Tools;

use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Advanced\AdvancedTool;
use GlpiPlugin\Glpimcp\Advanced\Setup;
use GlpiPlugin\Glpimcp\Advanced\Socle;

class SetupQuestionnaire extends AdvancedTool
{
    public function name(): string
    {
        return 'glpi_setup_questionnaire';
    }

    public function title(): string
    {
        return 'Questionnaire de premier paramétrage';
    }

    public function isAvailable(Context $ctx): bool
    {
        return !$ctx->isHelpdeskInterface();
    }

    public function description(): string
    {
        return "Renvoie le questionnaire guidé du premier paramétrage : étapes, questions à poser (dans l'ordre), pourquoi, réponse recommandée pour une PME, "
            . "et la clé du plan (glpi_setup_apply_plan) que chaque réponse alimente.";
    }

    public function inputSchema(): array
    {
        return self::obj([]);
    }

    protected function run(Socle $socle, array $args, Context $ctx): mixed
    {
        return Setup::questionnaire();
    }
}
