<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced\Tools;

use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Advanced\Common;
use GlpiPlugin\Glpimcp\Advanced\AdvancedTool;
use GlpiPlugin\Glpimcp\Advanced\Socle;
use GlpiPlugin\Glpimcp\Advanced\Software;

class SoftwareNormalize extends AdvancedTool
{
    public function name(): string
    {
        return 'glpi_software_normalize';
    }

    public function title(): string
    {
        return 'Nettoyer et normaliser les logiciels';
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function isAvailable(Context $ctx): bool
    {
        return \Software::canUpdate();
    }

    public function description(): string
    {
        return "Prépare en UNE action (tout ou rien, annulable) le nettoyage du catalogue logiciel, généralement après glpi_software_audit : "
            . "merges = fusionner des doublons (renommer, éditeur, catégorie) ; categorize = classer ; trash = mettre du bruit à la corbeille ; "
            . "rules = règles du DICTIONNAIRE pour les prochains inventaires (renommer_en, editeur, categorie, ou ignorer=true) ; "
            . "category_rules = classement automatique par mots-clés. Catégories/éditeurs créés s'ils n'existent pas. Aperçu puis glpi_confirm_action.";
    }

    public function inputSchema(): array
    {
        return self::obj([
            'summary'        => self::str('Résumé en une phrase'),
            'merges'         => self::arr(self::obj([
                'target_id' => self::int('Logiciel gardé'), 'source_ids' => self::ints(), 'name' => self::str('Nouveau nom'),
                'manufacturer' => self::str('Éditeur'), 'category' => self::str('Catégorie'),
            ], ['source_ids']), null, ['maxItems' => 200]),
            'categorize'     => self::arr(self::obj(['category' => self::str('Catégorie'), 'software_ids' => self::ints()], ['category', 'software_ids'])),
            'trash'          => self::ints(),
            'rules'          => self::arr(self::obj([
                'name' => self::str('Nom de la règle'), 'operateur' => self::str('Comparaison sur le nom', array_keys(Software::OPERATORS)),
                'valeurs' => self::strs(), 'renommer_en' => self::str('Nom normalisé'), 'editeur' => self::str('Éditeur'),
                'categorie' => self::str('Catégorie'), 'ignorer' => self::bool('Ne plus importer'),
            ], ['operateur', 'valeurs']), null, ['maxItems' => 200]),
            'category_rules' => self::arr(self::obj(['category' => self::str('Catégorie'), 'contains' => self::strs()], ['category', 'contains'])),
        ]);
    }

    protected function run(Socle $socle, array $args, Context $ctx): mixed
    {
        $ops = Software::buildOps($socle, $args);
        $summary = Common::t($args['summary'] ?? null) ? (string) $args['summary']
            : sprintf('Nettoyage logiciels : %d fusion(s), %d règle(s) de dictionnaire, %d classement(s)',
                count((array) ($args['merges'] ?? [])), count((array) ($args['rules'] ?? [])), count((array) ($args['categorize'] ?? [])));
        return $socle->apply($summary, $ops, 'Assistant IA — logiciels');
    }
}
