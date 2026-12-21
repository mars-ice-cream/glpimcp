<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpimcp\Tools;

use GlpiPlugin\Glpimcp\Integrations\VulnWatch;
use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Mcp\Tool;
use GlpiPlugin\Vulnwatch\AiReview;

class VulnWatchDictionaryEntries extends Tool
{
    public function name(): string
    {
        return 'glpi_vulnwatch_dictionary_entries';
    }

    public function title(): string
    {
        return __('Validated associations as dictionary entries', 'glpimcp');
    }

    public function isAvailable(Context $ctx): bool
    {
        return VulnWatch::canReadMappings() && !$ctx->isHelpdeskInterface();
    }

    public function description(): string
    {
        return "Associations validées par une personne, au format de data/dictionary.json de VulnWatch (cpe, names, publishers, examples), "
            . "pour enrichir le dictionnaire livré avec le plugin. Par défaut, les noms déjà reconnus par le dictionnaire actuel sont écartés. "
            . "Ne contient que des noms de logiciels et des produits CPE.";
    }

    public function inputSchema(): array
    {
        return self::obj([
            'only_new' => self::bool('Écarter ce que le dictionnaire reconnaît déjà (défaut : oui)'),
        ]);
    }

    public function call(array $args, Context $ctx): mixed
    {
        return AiReview::dictionaryEntries(!array_key_exists('only_new', $args) || !empty($args['only_new']))
            + ['note' => VulnWatch::INVENTORY_NOTE . ' À relire avant de fusionner dans le dictionnaire.'];
    }
}
