<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced;

use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Mcp\Tool;

/**
 * Outil avancé : ne touche jamais GLPI directement. Il lit et prépare ses actions par les outils du socle
 * (glpi_export, glpi_apply_operations…), donc avec les droits de l'utilisateur, l'aperçu, la confirmation,
 * les interrupteurs de l'administrateur, le journal et l'annulation.
 */
abstract class AdvancedTool extends Tool
{
    abstract protected function run(Socle $socle, array $args, Context $ctx): mixed;

    public function call(array $args, Context $ctx): mixed
    {
        return $this->run(new Socle($ctx), $args, $ctx);
    }

    public function definition(): array
    {
        $d = parent::definition();
        $d['annotations']['destructiveHint'] = false;
        return $d;
    }

    protected static function arr(array $items, ?string $description = null, array $extra = []): array
    {
        $a = ['type' => 'array', 'items' => $items] + $extra;
        if ($description !== null) {
            $a['description'] = $description;
        }
        return $a;
    }

    protected static function ints(?string $description = null): array
    {
        return self::arr(['type' => 'integer'], $description);
    }

    protected static function strs(?string $description = null): array
    {
        return self::arr(['type' => 'string'], $description);
    }

    protected static function idOrName(string $description): array
    {
        return ['type' => ['string', 'integer'], 'description' => $description];
    }
}
