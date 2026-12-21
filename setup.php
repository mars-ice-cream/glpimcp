<?php

/**
 * GLPI MCP — serveur MCP natif pour GLPI 11
 *
 * Expose GLPI à un assistant IA (Claude, Copilot, etc.) via le Model Context
 * Protocol, en respectant strictement les droits du compte GLPI utilisé.
 *
 * @license GPL-3.0-or-later
 */

use Glpi\Http\SessionManager;
use Glpi\Plugin\Hooks;
use GlpiPlugin\Glpimcp\Token;

define('PLUGIN_GLPIMCP_VERSION', '1.12.0');
define('PLUGIN_GLPIMCP_MIN_GLPI', '11.0.0');
define('PLUGIN_GLPIMCP_MAX_GLPI', '12.99.99');

function plugin_version_glpimcp(): array
{
    return [
        'name'         => 'GLPI MCP',
        'version'      => PLUGIN_GLPIMCP_VERSION,
        'author'       => 'Gerome Le Duff',
        'license'      => 'GPLv3+',
        'homepage'     => 'https://dokore.fr',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_GLPIMCP_MIN_GLPI,
                'max' => PLUGIN_GLPIMCP_MAX_GLPI,
            ],
            'php'  => [
                'min' => '8.2',
            ],
        ],
    ];
}

function plugin_glpimcp_check_prerequisites(): bool
{
    return true;
}

function plugin_glpimcp_check_config($verbose = false): bool
{
    return true;
}

/**
 * Chemins sans état, enregistrés au démarrage des plugins (BootPlugins), donc AVANT l'ouverture de la session
 * GLPI (SessionStart) : le point d'entrée MCP et les points OAuth appelés par les clients ne démarrent jamais
 * de session à cookie. Enregistrés plus tard (plugin_init), GLPI avait déjà ouvert une session et renvoyait
 * son cookie : le porteur d'un jeton obtenait une session web complète du compte, hors du périmètre du jeton.
 */
function plugin_glpimcp_boot(): void
{
    SessionManager::registerPluginStatelessPath('glpimcp', '#^/mcp$#');
    SessionManager::registerPluginStatelessPath('glpimcp', '#^/oauth/(token|register)$#');
    SessionManager::registerPluginStatelessPath('glpimcp', '#^/\.well-known/#');
}

function plugin_init_glpimcp(): void
{
    global $PLUGIN_HOOKS;

    // Découverte OAuth aux emplacements racine (/.well-known/oauth-*) attendus par claude.ai, ChatGPT…
    global $kernel;
    static $listener_added = false;
    if (!$listener_added && isset($kernel) && $kernel->getContainer() !== null) {
        $kernel->getContainer()->get('event_dispatcher')->addListener(
            \Symfony\Component\HttpKernel\KernelEvents::REQUEST,
            [\GlpiPlugin\Glpimcp\OAuth\WellKnown::class, 'onRequest'],
            512
        );
        $listener_added = true;
    }

    // Onglet « Assistant IA (MCP) » dans les préférences et la fiche utilisateur
    Plugin::registerClass(Token::class, ['addtabon' => ['Preference', 'User']]);

    // Onglet « Assistant IA (MCP) » sur la fiche profil : outils et types d'action par profil
    Plugin::registerClass(\GlpiPlugin\Glpimcp\ProfilePolicy::class, ['addtabon' => ['Profile']]);

    // Outils > Actions IA à valider (tout compte connecté) ; en interface simplifiée : menu Plugins
    $menus = ['tools' => \GlpiPlugin\Glpimcp\ApprovalMenu::class];
    $PLUGIN_HOOKS[Hooks::HELPDESK_MENU_ENTRY]['glpimcp'] = '/front/approval.php';
    $PLUGIN_HOOKS[Hooks::HELPDESK_MENU_ENTRY_ICON]['glpimcp'] = 'ti ti-shield-check';
    if (Session::haveRight('config', UPDATE)) {
        $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['glpimcp'] = 'front/config.form.php';
        // Administration > Assistant IA (MCP)
        $menus['admin'] = \GlpiPlugin\Glpimcp\Menu::class;
    }
    $PLUGIN_HOOKS[Hooks::MENU_TOADD]['glpimcp'] = $menus;
}
