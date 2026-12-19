<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpimcp;

use CommonGLPI;
use Session;

/**
 * Entrée « Outils > Actions IA à valider », ouverte à tout compte connecté : chacun y voit et y décide
 * les actions sensibles que l'assistant IA lui propose. Seul l'utilisateur, connecté à GLPI, peut décider ;
 * l'assistant n'a aucun moyen de le faire à sa place.
 */
class ApprovalMenu extends CommonGLPI
{
    public static function getMenuName()
    {
        return __('AI actions to approve', 'glpimcp');
    }

    public static function getIcon()
    {
        return 'ti ti-shield-check';
    }

    public static function canView(): bool
    {
        return Session::getLoginUserID() !== false;
    }

    public static function getMenuContent()
    {
        if (!self::canView()) {
            return false;
        }
        return [
            'title' => self::getMenuName(),
            'page'  => '/plugins/glpimcp/front/approval.php',
            'icon'  => self::getIcon(),
        ];
    }
}
