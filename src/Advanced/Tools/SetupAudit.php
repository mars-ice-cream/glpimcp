<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced\Tools;

use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Advanced\AdvancedTool;
use GlpiPlugin\Glpimcp\Advanced\Setup;
use GlpiPlugin\Glpimcp\Advanced\Socle;

class SetupAudit extends AdvancedTool
{
    public function name(): string
    {
        return 'glpi_setup_audit';
    }

    public function title(): string
    {
        return 'État des lieux du paramétrage GLPI';
    }

    public function isAvailable(Context $ctx): bool
    {
        return !$ctx->isHelpdeskInterface();
    }

    public function description(): string
    {
        return "Fait l'état des lieux du paramétrage (organisation, utilisateurs, sécurité, e-mails, catégories, SLA, règles, formulaires, inventaire, tâches "
            . "automatiques) et renvoie une checklist avec statut (ok / à faire / à vérifier) et priorité. Base du premier paramétrage et des audits.";
    }

    public function inputSchema(): array
    {
        return self::obj([]);
    }

    protected function run(Socle $socle, array $args, Context $ctx): mixed
    {
        return Setup::audit($socle);
    }
}
