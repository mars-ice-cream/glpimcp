<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpimcp\Tools;

use GlpiPlugin\Glpimcp\Integrations\VulnWatch;
use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Mcp\Tool;
use GlpiPlugin\Glpimcp\Mcp\ToolException;
use GlpiPlugin\Vulnwatch\AiReview;

class VulnWatchCpeLookup extends Tool
{
    public function name(): string
    {
        return 'glpi_vulnwatch_cpe_lookup';
    }

    public function title(): string
    {
        return __('Check a CPE product in the collected CVEs', 'glpimcp');
    }

    public function isAvailable(Context $ctx): bool
    {
        return VulnWatch::canReadMappings() && !$ctx->isHelpdeskInterface();
    }

    public function description(): string
    {
        return "Vérifie qu'un produit CPE vendor:product existe dans les CVE déjà collectées par VulnWatch : nombre de CVE, plages de "
            . "versions vulnérables, CVE récentes, présence dans le dictionnaire du plugin ; sinon, produits proches. À utiliser avant "
            . "toute proposition d'association, pour s'appuyer sur les données de l'instance plutôt que deviner.";
    }

    public function inputSchema(): array
    {
        return self::obj([
            'cpe'     => self::str('Produit au format vendor:product (ex. videolan:vlc_media_player)'),
            'vendor'  => self::str('Vendor CPE (si cpe absent)'),
            'product' => self::str('Product CPE (si cpe absent)'),
        ]);
    }

    public function call(array $args, Context $ctx): mixed
    {
        $vendor = (string) ($args['vendor'] ?? '');
        $product = (string) ($args['product'] ?? '');
        if (!empty($args['cpe'])) {
            $parts = explode(':', preg_replace('/^cpe:2\.3:[aho]:/', '', (string) $args['cpe']));
            [$vendor, $product] = [$parts[0] ?? '', $parts[1] ?? ''];
        }
        try {
            return AiReview::cpeLookup($vendor, $product);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
    }
}
