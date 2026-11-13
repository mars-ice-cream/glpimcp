<?php

/**
 * @license GPL-3.0-or-later
 */

use GlpiPlugin\Glpimcp\Token;

Session::checkLoginUser();

$users_id = (int) Session::getLoginUserID();

if (isset($_POST['generate'])) {
    // Pour soi (préférences), ou par un administrateur pour un autre compte (fiche utilisateur)
    $for = (int) ($_POST['for_users_id'] ?? 0);
    $by_admin = $for > 0 && $for !== $users_id;
    if ($by_admin) {
        // Créer une clé pour un compte = agir en son nom : droit de configuration ET droit GLPI de modifier ce compte
        // (GLPI refuse de modifier un compte qui a plus de droits que soi : pas d'escalade)
        Session::checkRight('config', UPDATE);
        if (!\GlpiPlugin\Glpimcp\Compat::canUpdateUser($for)) {
            Session::addMessageAfterRedirect(__('You cannot create a key for this account.', 'glpimcp'), false, ERROR);
            Html::back();
        }
        \GlpiPlugin\Glpimcp\Compat::requireReauth();
    }
    $target = $by_admin ? $for : $users_id;
    // Le profil choisi devient la LIMITE du jeton ; « profil par défaut » est résolu maintenant et figé
    $profiles_id = \GlpiPlugin\Glpimcp\Mcp\TokenScope::resolveProfile($target, (int) ($_POST['profiles_id'] ?? 0));
    $entities_id = isset($_POST['entities_id']) && $_POST['entities_id'] !== '' && (int) $_POST['entities_id'] >= 0 ? (int) $_POST['entities_id'] : null;
    $recursive   = !empty($_POST['is_recursive']);
    if (!$by_admin && !\GlpiPlugin\Glpimcp\Mcp\Access::canCreateOwnKeys()) {
        Session::addMessageAfterRedirect(__('API keys are created by your GLPI administrator.', 'glpimcp'), false, ERROR);
    } elseif (\GlpiPlugin\Glpimcp\Mcp\Access::check($target) !== null) {
        Session::addMessageAfterRedirect($by_admin
            ? __('This account is not allowed to use the AI assistant.', 'glpimcp')
            : __('Your administrator has not allowed this account to use an AI assistant with GLPI.', 'glpimcp'), false, ERROR);
    } elseif ($profiles_id <= 0) {
        Session::addMessageAfterRedirect(__('Choose the profile the assistant will be limited to.', 'glpimcp'), false, ERROR);
    } elseif ($entities_id !== null && !Token::profileCoversEntity($target, $profiles_id, $entities_id)) {
        Session::addMessageAfterRedirect(__('This entity is not reachable with the chosen profile.', 'glpimcp'), false, ERROR);
    } else {
        $days = max(0, min(3650, (int) ($_POST['days'] ?? 90)));
        $name = trim((string) ($_POST['name'] ?? ''));
        $_SESSION['glpimcp_new_token'] = Token::generate($target, mb_substr($name, 0, 100), $profiles_id, $entities_id, $days, $recursive);
        if ($by_admin) {
            \GlpiPlugin\Glpimcp\Mcp\AuditLog::write(new \GlpiPlugin\Glpimcp\Mcp\Context($users_id, ['id' => 0, 'name' => 'Interface GLPI']),
                'plugin_settings', 'exécuté', 'Assistant IA : clé API créée par l\'administrateur pour ' . getUserName($target),
                ['users_id' => $target, 'nom' => $name, 'profiles_id' => $profiles_id, 'entities_id' => $entities_id, 'jours' => $days]);
        }
        Session::addMessageAfterRedirect($by_admin
            ? __('Token generated. Copy it now and give it to the user through a secure channel.', 'glpimcp')
            : __('Token generated. Copy it now.', 'glpimcp'));
    }
} elseif (isset($_POST['block_user']) || isset($_POST['unblock_user']) || isset($_POST['revoke_all'])) {
    // Administration de l'accès d'un compte (droit de modifier la configuration)
    Session::checkRight('config', UPDATE);
    \GlpiPlugin\Glpimcp\Compat::requireReauth();
    $target = (int) ($_POST['users_id'] ?? 0);
    if ($target > 0) {
        if (isset($_POST['revoke_all'])) {
            $n = \GlpiPlugin\Glpimcp\Mcp\Access::revokeAll($target);
            \GlpiPlugin\Glpimcp\Mcp\AuditLog::write(new \GlpiPlugin\Glpimcp\Mcp\Context($users_id, ['id' => 0, 'name' => 'Interface GLPI']),
                'plugin_settings', 'exécuté', 'Assistant IA : tous les jetons de ' . getUserName($target) . ' révoqués', ['users_id' => $target, 'jetons_révoqués' => $n]);
            Session::addMessageAfterRedirect(sprintf(__('%d token(s) revoked.', 'glpimcp'), $n));
        } else {
            $n = \GlpiPlugin\Glpimcp\Mcp\Access::setBlocked($target, isset($_POST['block_user']));
            Session::addMessageAfterRedirect(isset($_POST['block_user'])
                ? sprintf(__('AI assistant access blocked, %d token(s) revoked.', 'glpimcp'), $n)
                : __('AI assistant access unblocked.', 'glpimcp'));
        }
    }
} elseif (isset($_POST['revoke'])) {
    $token = new Token();
    if ($token->getFromDB((int) $_POST['id'])) {
        $owner = (int) $token->fields['users_id'];
        $can   = $owner === $users_id
            || \GlpiPlugin\Glpimcp\Compat::canUpdateUser($owner);
        if ($can) {
            Token::internal(fn() => $token->update(['id' => $token->getID(), 'is_active' => 0]));
            Session::addMessageAfterRedirect(__('Token revoked.', 'glpimcp'));
        } else {
            Session::addMessageAfterRedirect(__('You cannot revoke this token.', 'glpimcp'), false, ERROR);
        }
    }
}

Html::back();
