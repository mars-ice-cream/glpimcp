<?php

/**
 * GLPI MCP — page de configuration (Administration > Assistant IA (MCP), ou Configuration > Plugins > GLPI MCP)
 *
 * @license GPL-3.0-or-later
 */

use GlpiPlugin\Glpimcp\Mcp\AuditLog;
use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Mcp\Permissions;
use GlpiPlugin\Glpimcp\Mcp\Server;

Session::checkRight('config', UPDATE);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Réglages de sécurité de l'assistant IA : même exigence que la configuration de GLPI 12
    \GlpiPlugin\Glpimcp\Compat::requireReauth();
}

if (isset($_POST['update'])) {
    $mode = in_array($_POST['confirm_mode'] ?? '', ['all', 'sensitive'], true) ? $_POST['confirm_mode'] : 'all';
    $approval = in_array($_POST['approval_scope'] ?? '', \GlpiPlugin\Glpimcp\Mcp\Approval::SCOPES, true) ? $_POST['approval_scope'] : 'critical';
    $before = Config::getConfigurationValues('plugin:glpimcp', ['confirm_mode', 'approval_scope']);
    Config::setConfigurationValues('plugin:glpimcp', [
        'approval_scope'      => $approval,
        'confirm_mode'        => $mode,
        'pending_ttl_minutes' => max(1, min(1440, (int) ($_POST['pending_ttl_minutes'] ?? 30))),
        'max_search_results'  => max(1, min(200, (int) ($_POST['max_search_results'] ?? 50))),
        'log_reads'           => (int) !empty($_POST['log_reads']),
        'log_reads_days'      => max(0, min(3650, (int) ($_POST['log_reads_days'] ?? 90))),
        'oauth_enabled'       => (int) !empty($_POST['oauth_enabled']),
        'oauth_dcr_enabled'   => (int) !empty($_POST['oauth_dcr_enabled']),
        'oauth_access_ttl'    => max(300, min(86400, (int) ($_POST['oauth_access_ttl'] ?? 3600))),
        'rl_requests_per_minute' => max(0, min(100000, (int) ($_POST['rl_requests_per_minute'] ?? 600))),
        'rl_writes_per_hour'     => max(0, min(100000, (int) ($_POST['rl_writes_per_hour'] ?? 200))),
        'rl_tickets_per_hour'    => max(0, min(100000, (int) ($_POST['rl_tickets_per_hour'] ?? 20))),
        'rl_suspend_after'       => max(0, min(100000, (int) ($_POST['rl_suspend_after'] ?? 50))),
        'alert_emails'           => implode(', ', array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) ($_POST['alert_emails'] ?? '')) ?: []), fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL))),
        'trusted_proxies'        => implode(', ', \GlpiPlugin\Glpimcp\OAuth\ClientPolicy::cidrs((string) ($_POST['trusted_proxies'] ?? ''))),
        'oauth_trusted_resources' => json_encode(array_values(array_filter(array_map(
            fn($u) => rtrim(trim($u), '/'),
            preg_split('/\R/', (string) ($_POST['oauth_trusted_resources'] ?? ''))
        ), fn($u) => filter_var($u, FILTER_VALIDATE_URL) && preg_match('#^https?://#', $u)))),
    ]);
    if (($before['confirm_mode'] ?? 'all') !== $mode || ($before['approval_scope'] ?? 'critical') !== $approval) {
        \GlpiPlugin\Glpimcp\Mcp\AuditLog::write(
            new \GlpiPlugin\Glpimcp\Mcp\Context((int) Session::getLoginUserID(), ['id' => 0, 'name' => 'Interface GLPI']),
            'configuration', 'exécuté', 'Politique de confirmation modifiée',
            ['avant' => $before, 'après' => ['confirm_mode' => $mode, 'approval_scope' => $approval]]
        );
    }
    Session::addMessageAfterRedirect(__('Configuration updated', 'glpimcp'));
    Html::back();
}
if (isset($_POST['update_permissions'])) {
    $before = Permissions::all();
    $values = [];
    foreach (array_keys(Permissions::CATEGORIES) as $k) {
        $values['perm_' . $k] = (int) !empty($_POST['perm_' . $k]);
    }
    Config::setConfigurationValues('plugin:glpimcp', $values);
    $changes = [];
    foreach ($before as $k => $on) {
        if ((int) $on !== $values['perm_' . $k]) {
            $changes[] = Permissions::label($k) . ($values['perm_' . $k] ? ' : activé' : ' : désactivé');
        }
    }
    if ($changes !== []) {
        // Traçabilité : toute modification des interrupteurs est inscrite au journal IA
        AuditLog::write(
            new Context((int) Session::getLoginUserID(), ['id' => 0, 'name' => 'Interface GLPI']),
            'plugin_settings',
            'exécuté',
            'Types d\'actions IA modifiés : ' . implode(', ', $changes),
            ['avant' => $before, 'après' => array_map(fn($v) => (bool) $v, array_combine(array_keys(Permissions::CATEGORIES), array_values($values)))]
        );
    }
    Session::addMessageAfterRedirect(__('Configuration updated', 'glpimcp'));
    Html::back();
}
if (isset($_POST['update_access'])) {
    $r = \GlpiPlugin\Glpimcp\Mcp\Access::save([
        'mode'     => $_POST['access_mode'] ?? 'all',
        'users'    => (array) ($_POST['access_users'] ?? []),
        'groups'   => (array) ($_POST['access_groups'] ?? []),
        'profiles' => (array) ($_POST['access_profiles'] ?? []),
        'blocked'  => (array) ($_POST['blocked_users'] ?? []),
        'keys'     => $_POST['token_creation'] ?? 'self',
    ]);
    Session::addMessageAfterRedirect(__('Configuration updated', 'glpimcp')
        . ($r['revoked'] > 0 ? ' — ' . sprintf(__('%d token(s) revoked.', 'glpimcp'), $r['revoked']) : ''));
    Html::back();
}

if (isset($_POST['update_banned'])) {
    $before = Permissions::bannedTools();
    $known = \GlpiPlugin\Glpimcp\ProfilePolicy::allToolNames();
    $banned = array_values(array_diff(array_intersect($known, Permissions::cleanTools($_POST['banned'] ?? [])), Permissions::ALWAYS_ON));
    Config::setConfigurationValues('plugin:glpimcp', ['banned_tools' => json_encode($banned)]);
    Permissions::reset();
    if ($before !== $banned) {
        AuditLog::write(
            new Context((int) Session::getLoginUserID(), ['id' => 0, 'name' => 'Interface GLPI']),
            'plugin_settings', 'exécuté',
            'Assistant IA : outils interdits pour tout le monde modifiés',
            ['avant' => $before, 'après' => $banned]
        );
    }
    Session::addMessageAfterRedirect(__('Configuration updated', 'glpimcp'));
    Html::back();
}
if (isset($_POST['client_policy'])) {
    global $DB;
    $cid = (int) $_POST['id'];
    $before = $DB->request(['FROM' => 'glpi_plugin_glpimcp_oauthclients', 'WHERE' => ['id' => $cid], 'LIMIT' => 1])->current();
    $nullable = fn($k) => isset($_POST[$k]) && $_POST[$k] !== '' ? max(0, (int) $_POST[$k]) : 'NULL';
    $managed = (int) !empty($_POST['managed']);
    $profile = (int) ($_POST['forced_profiles_id'] ?? 0);
    if ($managed && $profile <= 0) {
        Session::addMessageAfterRedirect(__('A managed client needs an imposed profile.', 'glpimcp'), false, ERROR);
        Html::back();
    }
    $values = [
        'managed'            => $managed,
        'forced_profiles_id' => $profile,
        'skip_consent'       => $managed ? (int) !empty($_POST['skip_consent']) : 0,
        'token_days'         => max(0, min(365, (int) ($_POST['token_days'] ?? 0))),
        'allowed_ips'        => implode(', ', \GlpiPlugin\Glpimcp\OAuth\ClientPolicy::cidrs((string) ($_POST['allowed_ips'] ?? ''))),
        'rl_requests_per_minute'    => $nullable('rl_requests_per_minute'),
        'rl_writes_per_hour'        => $nullable('rl_writes_per_hour'),
        'rl_tickets_per_hour'       => $nullable('rl_tickets_per_hour'),
        'rl_client_writes_per_hour' => $nullable('rl_client_writes_per_hour'),
        'date_mod'           => date('Y-m-d H:i:s'),
    ];
    $DB->update('glpi_plugin_glpimcp_oauthclients', $values, ['id' => $cid]);
    $cut = 0;
    if ($before) {
        // Accès déjà accordés qui ne respectent plus la nouvelle politique (consentement implicite retiré, profil
        // imposé changé, durée raccourcie) : coupés tout de suite ; ils seraient de toute façon refusés à l'usage
        $after = array_merge($before, $values);
        foreach ($DB->request(['FROM' => 'glpi_plugin_glpimcp_tokens', 'WHERE' => ['oauthclients_id' => $cid, 'is_active' => 1]]) as $t) {
            if (\GlpiPlugin\Glpimcp\OAuth\ClientPolicy::grantViolation($after, $t) !== null) {
                $DB->update('glpi_plugin_glpimcp_tokens', ['is_active' => 0], ['id' => (int) $t['id']]);
                $cut++;
            }
        }
        if ((int) $before['forced_profiles_id'] !== $profile || (int) $before['managed'] !== $managed || (int) $before['skip_consent'] !== $values['skip_consent']) {
            // Codes d'autorisation pas encore échangés : invalidés
            $DB->delete('glpi_plugin_glpimcp_oauthcodes', ['oauthclients_id' => $cid]);
        }
    }
    AuditLog::write(
        new Context((int) Session::getLoginUserID(), ['id' => 0, 'name' => 'Interface GLPI']),
        'client_policy', 'exécuté', 'Politique du client IA « ' . ($before['name'] ?? '#' . $cid) . ' » modifiée',
        ['avant' => array_intersect_key((array) $before, $values), 'après' => $values, 'accès_coupés' => $cut]
    );
    Session::addMessageAfterRedirect(__('Configuration updated', 'glpimcp'));
    Html::back();
}
if (isset($_POST['token_reactivate'])) {
    global $DB;
    $DB->update('glpi_plugin_glpimcp_tokens', ['is_active' => 1, 'suspended_reason' => null, 'date_suspended' => null], ['id' => (int) $_POST['id'], 'NOT' => ['date_suspended' => null]]);
    // Compteurs de refus et de débit remis à zéro : un nouvel abus doit pouvoir suspendre à nouveau
    $DB->delete('glpi_plugin_glpimcp_counters', ['k' => ['rej:t' . (int) $_POST['id'], 'req:t' . (int) $_POST['id']]]);
    AuditLog::write(new Context((int) Session::getLoginUserID(), ['id' => 0, 'name' => 'Interface GLPI']), 'garde-fou', 'exécuté', 'Jeton #' . (int) $_POST['id'] . ' réactivé par un administrateur');
    Session::addMessageAfterRedirect(__('Configuration updated', 'glpimcp'));
    Html::back();
}
if (isset($_POST['client_toggle'])) {
    global $DB;
    $cid = (int) $_POST['id'];
    $active = (int) !empty($_POST['is_active']);
    $DB->update('glpi_plugin_glpimcp_oauthclients', ['is_active' => $active], ['id' => $cid]);
    if (!$active) {
        // Couper aussi tous les accès déjà accordés à ce client
        $DB->update('glpi_plugin_glpimcp_tokens', ['is_active' => 0], ['oauthclients_id' => $cid]);
    }
    Session::addMessageAfterRedirect(__('Configuration updated', 'glpimcp'));
    Html::back();
}
if (isset($_POST['revoke'])) {
    global $DB;
    $DB->update('glpi_plugin_glpimcp_tokens', ['is_active' => 0], ['id' => (int) $_POST['id']]);
    Session::addMessageAfterRedirect(__('Token revoked.', 'glpimcp'));
    Html::back();
}

global $DB, $CFG_GLPI;
$cfg = Config::getConfigurationValues('plugin:glpimcp');

Html::header(__('AI assistant (MCP)', 'glpimcp'), '', 'admin', \GlpiPlugin\Glpimcp\Menu::class);

$endpoint = rtrim($CFG_GLPI['url_base'] ?? '', '/') . '/plugins/glpimcp/mcp';

echo '<div class="container-fluid">';

$tabs = [
    'general' => ['ti ti-settings', __('General', 'glpimcp')],
    'access'  => ['ti ti-key', __('Access and keys', 'glpimcp')],
    'tools'   => ['ti ti-shield-lock', __('Tools and rights', 'glpimcp')],
    'clients' => ['ti ti-plug-connected', __('AI clients', 'glpimcp')],
    'journal' => ['ti ti-history', __('AI log', 'glpimcp')],
];
$tab = isset($tabs[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'general';
$nb_suspended = countElementsInTable('glpi_plugin_glpimcp_tokens', ['is_active' => 0, 'NOT' => ['date_suspended' => null]]);
echo '<ul class="nav nav-tabs mb-3">';
foreach ($tabs as $k => [$icon, $label]) {
    $badge = $k === 'access' && $nb_suspended > 0 ? ' <span class="badge bg-danger text-white ms-1" title="' . htmlescape(__('Tokens suspended by abuse protection', 'glpimcp')) . '">' . $nb_suspended . '</span>' : '';
    echo '<li class="nav-item"><a class="nav-link' . ($k === $tab ? ' active' : '') . '" href="?tab=' . $k . '"><i class="' . $icon . ' me-1"></i>' . htmlescape($label) . $badge . '</a></li>';
}
echo '</ul>';

if ($tab === 'general') {
// --- Réglages ---------------------------------------------------------------
echo '<div class="card mb-3"><div class="card-header"><h3 class="card-title"><i class="ti ti-robot me-2"></i>GLPI MCP — ' . __('Settings') . '</h3></div><div class="card-body">';
echo '<p>' . __('MCP server URL', 'glpimcp') . ' : <code>' . htmlescape($endpoint) . '</code></p>';
echo '<form method="post" action="">';
echo \GlpiPlugin\Glpimcp\Compat::csrfField();
echo '<div class="row g-3">';
echo '<div class="col-md-5"><label class="form-label">' . __('Confirmation of AI changes', 'glpimcp') . '</label>';
echo '<select name="confirm_mode" class="form-select">';
echo '<option value="all"' . (($cfg['confirm_mode'] ?? 'all') === 'all' ? ' selected' : '') . '>' . __('Every change is previewed and must be confirmed (recommended)', 'glpimcp') . '</option>';
echo '<option value="sensitive"' . (($cfg['confirm_mode'] ?? '') === 'sensitive' ? ' selected' : '') . '>' . __('Ordinary changes are applied immediately; only sensitive ones need a confirmation', 'glpimcp') . '</option>';
echo '</select><small class="text-muted">' . __('The confirmation is a second call made by the assistant: it does not prove that a human saw the preview.', 'glpimcp') . '</small></div>';
echo '<div class="col-md-4"><label class="form-label">' . __('Human approval in GLPI', 'glpimcp') . '</label>';
echo '<select name="approval_scope" class="form-select">';
echo '<option value="critical"' . (($cfg['approval_scope'] ?? 'critical') === 'critical' ? ' selected' : '') . '>' . __('Critical actions (permanent deletion, users and groups, profile rights, configuration, forced undo)', 'glpimcp') . '</option>';
echo '<option value="sensitive"' . (($cfg['approval_scope'] ?? '') === 'sensitive' ? ' selected' : '') . '>' . __('All sensitive actions (also trash, rules, entities, SLA, notifications, merges)', 'glpimcp') . '</option>';
echo '</select><small class="text-muted">' . __('The user approves in GLPI, logged in with their own account: the assistant cannot do it.', 'glpimcp') . '</small></div>';
echo '<div class="col-md-3"><label class="form-label">' . __('Preview validity (minutes)', 'glpimcp') . '</label>';
echo '<input type="number" min="1" max="1440" name="pending_ttl_minutes" class="form-control" value="' . (int) ($cfg['pending_ttl_minutes'] ?? 30) . '"></div>';
echo '<div class="col-md-3"><label class="form-label">' . __('Max results per search', 'glpimcp') . '</label>';
echo '<input type="number" min="1" max="200" name="max_search_results" class="form-control" value="' . (int) ($cfg['max_search_results'] ?? 50) . '"></div>';
echo '<div class="col-md-4"><div class="form-check form-switch mt-4"><input class="form-check-input" type="checkbox" name="log_reads" value="1" id="log_reads"'
    . (($cfg['log_reads'] ?? '1') !== '0' ? ' checked' : '') . '><label class="form-check-label" for="log_reads">' . __('Also log reads (searches, record views…) in the AI log', 'glpimcp') . '</label></div></div>';
echo '<div class="col-md-3"><label class="form-label">' . __('Keep reads (days, 0 = forever)', 'glpimcp') . '</label>';
echo '<input type="number" min="0" max="3650" name="log_reads_days" class="form-control" value="' . (int) ($cfg['log_reads_days'] ?? 90) . '">';
echo '<small class="text-muted">' . __('Changes are always kept: they carry the undo.', 'glpimcp') . '</small></div>';
echo '</div>';

$check = fn($name, $label, $default = 1) => '<div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="' . $name . '" value="1" id="' . $name . '"'
    . (((int) ($cfg[$name] ?? $default)) ? ' checked' : '') . '><label class="form-check-label" for="' . $name . '">' . $label . '</label></div>';
echo '<h4 class="mt-4">' . __('Remote AI connectors (OAuth): claude.ai, ChatGPT, Le Chat…', 'glpimcp') . '</h4>';
echo '<div class="row g-3">';
echo '<div class="col-md-6">' . $check('oauth_enabled', __('Allow connection through OAuth (user logs in to GLPI and approves)', 'glpimcp'));
echo $check('oauth_dcr_enabled', __('Allow AI clients to register automatically (needed by claude.ai and ChatGPT)', 'glpimcp')) . '</div>';
echo '<div class="col-md-3"><label class="form-label">' . __('Access token lifetime (seconds)', 'glpimcp') . '</label>';
echo '<input type="number" min="300" max="86400" name="oauth_access_ttl" class="form-control" value="' . (int) ($cfg['oauth_access_ttl'] ?? 3600) . '"></div>';
echo '<div class="col-md-12"><label class="form-label">' . __('Trusted relay servers (one MCP URL per line, e.g. Dokore)', 'glpimcp') . '</label>';
echo '<textarea name="oauth_trusted_resources" rows="2" class="form-control" placeholder="https://dokore.example.fr/mcp">' . htmlescape(implode("\n", \GlpiPlugin\Glpimcp\OAuth\OAuthServer::trustedResources())) . '</textarea>';
echo '<small class="text-muted">' . __('An AI client connected to such a relay can obtain a token here; the relay forwards it and GLPI rights still apply. Leave empty if you do not use one.', 'glpimcp') . '</small></div>';
echo '</div>';
echo '<h4 class="mt-4">' . __('Abuse protection (all tokens)', 'glpimcp') . '</h4>';
echo '<p class="text-muted">' . __('Limits per token or per account, 0 = unlimited. Beyond the threshold of refusals within 10 minutes, the token is suspended and the administrators are alerted by e-mail.', 'glpimcp') . '</p><div class="row g-3">';
foreach ([
    'rl_requests_per_minute' => [__('Requests per minute per token', 'glpimcp'), 600],
    'rl_writes_per_hour'     => [__('Changes per hour per account', 'glpimcp'), 200],
    'rl_tickets_per_hour'    => [__('Tickets created per hour per account', 'glpimcp'), 20],
    'rl_suspend_after'       => [__('Suspend a token after N refusals in 10 min', 'glpimcp'), 50],
] as $k => [$label, $def]) {
    echo '<div class="col-md-3"><label class="form-label">' . $label . '</label><input type="number" min="0" name="' . $k . '" class="form-control" value="' . (int) ($cfg[$k] ?? $def) . '"></div>';
}
echo '<div class="col-md-6"><label class="form-label">' . __('Alert e-mails (suspended token, client quota reached)', 'glpimcp') . '</label><input type="text" name="alert_emails" class="form-control" placeholder="rssi@exemple.fr, support@exemple.fr" value="' . htmlescape((string) ($cfg['alert_emails'] ?? '')) . '"></div>';
echo '<div class="col-md-6"><label class="form-label">' . __('Trusted reverse proxies (IP or CIDR)', 'glpimcp') . '</label><input type="text" name="trusted_proxies" class="form-control" placeholder="10.0.0.1, 100.64.0.0/10" value="' . htmlescape((string) ($cfg['trusted_proxies'] ?? '')) . '">'
    . '<small class="text-muted">' . __('Only behind these proxies is X-Forwarded-For used to know the client IP (IP restrictions of AI clients).', 'glpimcp') . '</small></div>';
echo '</div>';
if (!str_starts_with((string) ($CFG_GLPI['url_base'] ?? ''), 'https://')) {
    echo '<div class="alert alert-warning mt-3 mb-0">' . __('The application URL is not in HTTPS: claude.ai and ChatGPT will refuse to connect. Set a public HTTPS URL in Setup > General.', 'glpimcp') . '</div>';
}
echo '<button type="submit" name="update" class="btn btn-primary mt-3">' . _sx('button', 'Save') . '</button>';
echo '</form>';
echo '<p class="text-muted mt-3 mb-0">' . sprintf(__('%d tools exposed. Each user generates their own token in My settings > AI assistant (MCP); the assistant then acts with exactly that user\'s rights.', 'glpimcp'), count(Server::toolClasses())) . '</p>';
echo '</div></div>';
}

if ($tab === 'access') {
// --- Accès : qui peut utiliser l'assistant IA ------------------------------------
$acc = \GlpiPlugin\Glpimcp\Mcp\Access::settings();
echo '<div class="card mb-3"><div class="card-header"><h3 class="card-title"><i class="ti ti-user-check me-2"></i>' . __('Who can use the AI assistant', 'glpimcp') . '</h3></div><div class="card-body">';
echo '<form method="post" action="">' . \GlpiPlugin\Glpimcp\Compat::csrfField();
foreach ([
    'all'       => __('Every GLPI account (within its rights)', 'glpimcp'),
    'allowlist' => __('Only the accounts, groups and profiles listed below', 'glpimcp'),
] as $v => $label) {
    echo '<div class="form-check"><input class="form-check-input" type="radio" name="access_mode" value="' . $v . '" id="glpimcp_am_' . $v . '"'
        . ($acc['mode'] === $v ? ' checked' : '') . '><label class="form-check-label" for="glpimcp_am_' . $v . '">' . $label . '</label></div>';
}
echo '<div class="row g-3 mt-1">';
echo '<div class="col-md-4"><label class="form-label">' . __('Allowed accounts', 'glpimcp') . '</label>';
User::dropdown(['name' => 'access_users', 'multiple' => true, 'value' => $acc['users'], 'right' => 'all', 'width' => '100%']);
echo '</div><div class="col-md-4"><label class="form-label">' . __('Allowed groups', 'glpimcp') . '</label>';
Group::dropdown(['name' => 'access_groups', 'multiple' => true, 'values' => $acc['groups'], 'entity' => -1, 'width' => '100%']);
echo '</div><div class="col-md-4"><label class="form-label">' . __('Allowed profiles', 'glpimcp') . '</label>';
Profile::dropdown(['name' => 'access_profiles', 'multiple' => true, 'values' => $acc['profiles'], 'width' => '100%']);
echo '<small class="text-muted">' . __('An account is allowed if it has one of these profiles, whatever the profile used.', 'glpimcp') . '</small></div>';
echo '</div>';
echo '<div class="mt-3"><label class="form-label text-danger"><i class="ti ti-lock me-1"></i>' . __('Blocked accounts (refused in every mode, even administrators)', 'glpimcp') . '</label>';
User::dropdown(['name' => 'blocked_users', 'multiple' => true, 'value' => $acc['blocked'], 'right' => 'all', 'width' => '100%']);
echo '<small class="text-muted">' . __('Blocking revokes the tokens and OAuth accesses of the account at once and refuses any new one. GLPI access itself is not affected.', 'glpimcp') . '</small></div>';
echo '<div class="mt-3"><label class="form-label"><i class="ti ti-key me-1"></i>' . __('API keys (personal tokens)', 'glpimcp') . '</label>';
foreach ([
    'self'  => __('Each user can create their own keys in their preferences', 'glpimcp'),
    'admin' => __('Only administrators create keys, from the user form (tab « AI assistant (MCP) »)', 'glpimcp'),
] as $v => $label) {
    echo '<div class="form-check"><input class="form-check-input" type="radio" name="token_creation" value="' . $v . '" id="glpimcp_tc_' . $v . '"'
        . ($acc['keys'] === $v ? ' checked' : '') . '><label class="form-check-label" for="glpimcp_tc_' . $v . '">' . $label . '</label></div>';
}
echo '<small class="text-muted">' . __('Existing keys keep working; users can still see and revoke their own keys. Connection by OAuth (claude.ai, ChatGPT…) is not affected: it is governed by the list above.', 'glpimcp') . '</small></div>';
echo '<p class="text-muted mt-2 mb-0">' . __('A single token can also be revoked in « Active tokens » below, or on the user form (tab « AI assistant (MCP) »).', 'glpimcp') . '</p>';
echo '<button type="submit" name="update_access" class="btn btn-primary mt-3">' . _sx('button', 'Save') . '</button></form>';
echo '</div></div>';

// --- Jetons suspendus par les garde-fous -------------------------------------
$suspended = $DB->request(['FROM' => 'glpi_plugin_glpimcp_tokens', 'WHERE' => ['is_active' => 0, 'NOT' => ['date_suspended' => null]], 'ORDER' => 'date_suspended DESC', 'LIMIT' => 50]);
if (count($suspended) > 0) {
    echo '<div class="card mb-3 border-danger"><div class="card-header"><h3 class="card-title text-danger"><i class="ti ti-alert-triangle me-2"></i>' . __('Tokens suspended by abuse protection', 'glpimcp') . '</h3></div><div class="card-body p-0">';
    echo '<table class="table table-sm mb-0"><tbody>';
    foreach ($suspended as $s) {
        echo '<tr><td>' . htmlescape(getUserName($s['users_id'])) . '</td><td>' . htmlescape($s['name']) . '</td><td>' . Html::convDateTime($s['date_suspended']) . '</td><td>' . htmlescape((string) $s['suspended_reason']) . '</td><td>';
        echo '<form method="post" action="" class="d-inline">' . \GlpiPlugin\Glpimcp\Compat::csrfField() . Html::hidden('id', ['value' => $s['id']]);
        echo '<button type="submit" name="token_reactivate" class="btn btn-sm btn-outline-warning">' . __('Reactivate', 'glpimcp') . '</button></form></td></tr>';
    }
    echo '</tbody></table></div></div>';
}

// --- Jetons actifs ------------------------------------------------------------
echo '<div class="card mb-3"><div class="card-header"><h3 class="card-title">' . __('Active tokens', 'glpimcp') . '</h3></div><div class="card-body p-0">';
echo '<table class="table table-sm table-hover mb-0"><thead><tr><th>' . User::getTypeName(1) . '</th><th>' . __('Name') . '</th><th>' . __('Token', 'glpimcp') . '</th><th>' . __('Expiration date') . '</th><th>' . __('Last use', 'glpimcp') . '</th><th></th></tr></thead><tbody>';
$tokens = $DB->request(['FROM' => 'glpi_plugin_glpimcp_tokens', 'WHERE' => ['is_active' => 1], 'ORDER' => 'last_use DESC']);
foreach ($tokens as $t) {
    echo '<tr><td>' . htmlescape(getUserName($t['users_id'])) . '</td><td>' . htmlescape($t['name']) . '</td><td><code>' . htmlescape($t['token_hint']) . '</code></td>';
    echo '<td>' . ($t['date_expiration'] ? Html::convDateTime($t['date_expiration']) : __('Never')) . '</td>';
    echo '<td>' . ($t['last_use'] ? Html::convDateTime($t['last_use']) : '—') . '</td><td>';
    echo '<form method="post" action="" class="d-inline">' . \GlpiPlugin\Glpimcp\Compat::csrfField() . Html::hidden('id', ['value' => $t['id']]);
    echo '<button type="submit" name="revoke" class="btn btn-sm btn-outline-danger">' . __('Revoke', 'glpimcp') . '</button></form></td></tr>';
}
if (count($tokens) === 0) {
    echo '<tr><td colspan="6" class="text-muted p-3">' . __('No token yet.', 'glpimcp') . '</td></tr>';
}
echo '</tbody></table></div></div>';
}

if ($tab === 'tools') {
// --- Types d'actions autorisés ------------------------------------------------
echo '<div class="card mb-3"><div class="card-header"><h3 class="card-title"><i class="ti ti-shield-lock me-2"></i>' . __('Actions allowed for the AI assistant', 'glpimcp') . '</h3></div><div class="card-body">';
echo '<p class="text-muted">' . __('These switches come on top of GLPI rights: an action must be allowed by the user\'s profile AND enabled here. Risky actions are disabled by default. Every change is recorded in the AI log.', 'glpimcp') . '</p>';
echo '<form method="post" action="">' . \GlpiPlugin\Glpimcp\Compat::csrfField() . '<div class="row g-2">';
$perms = Permissions::all();
foreach (Permissions::CATEGORIES as $k => [$label, $desc, $default]) {
    $label = Permissions::label($k);
    $desc = Permissions::description($k);
    echo '<div class="col-md-6"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="perm_' . $k . '" value="1" id="perm_' . $k . '"' . ($perms[$k] ? ' checked' : '') . '>';
    echo '<label class="form-check-label" for="perm_' . $k . '"><strong>' . htmlescape($label) . '</strong>' . ($default ? '' : ' <span class="badge bg-orange-lt">' . __('risky', 'glpimcp') . '</span>') . '<br><small class="text-muted">' . htmlescape($desc) . '</small></label></div></div>';
}
echo '</div><button type="submit" name="update_permissions" class="btn btn-primary mt-3">' . _sx('button', 'Save') . '</button></form>';
echo '<p class="text-muted mt-2 mb-0"><small>' . __('Reading is always allowed (within GLPI rights). Remote access to files from URLs is never available.', 'glpimcp') . '</small></p>';
echo '</div></div>';

// --- Outils interdits partout -------------------------------------------------
$banned = Permissions::bannedTools();
echo '<div class="card mb-3"><div class="card-header"><h3 class="card-title"><i class="ti ti-ban me-2"></i>' . __('Tools forbidden for everyone', 'glpimcp') . '</h3></div><div class="card-body">';
echo '<p class="text-muted">' . __('A checked tool is hidden from every AI assistant and refused, whatever the profile. It takes precedence over everything else.', 'glpimcp') . ' ' . __('The same operation is also refused through the generic tools (create, update, apply operations).', 'glpimcp') . '</p>';
echo '<form method="post" action="">' . \GlpiPlugin\Glpimcp\Compat::csrfField() . '<div class="row g-3">';
foreach (\GlpiPlugin\Glpimcp\ProfilePolicy::toolGroups() as $group => $tools) {
    echo '<div class="col-md-4"><div class="border rounded p-2 h-100"><strong>' . htmlescape($group) . '</strong>';
    foreach ($tools as $name => [$title, $write]) {
        $always = in_array($name, Permissions::ALWAYS_ON, true);
        echo '<div class="form-check"><input class="form-check-input" type="checkbox" name="banned[]" value="' . htmlescape($name) . '" id="glpimcp_b_' . htmlescape($name) . '"'
            . (in_array($name, $banned, true) ? ' checked' : '') . ($always ? ' disabled' : '') . '>'
            . '<label class="form-check-label" for="glpimcp_b_' . htmlescape($name) . '">' . htmlescape($title)
            . ($write ? ' <span class="badge bg-blue-lt">' . __('change', 'glpimcp') . '</span>' : '')
            . '<br><small class="text-muted"><code>' . htmlescape($name) . '</code></small></label></div>';
    }
    echo '</div></div>';
}
echo '</div><button type="submit" name="update_banned" class="btn btn-danger mt-3">' . _sx('button', 'Save') . '</button></form>';
echo '</div></div>';

// --- Restrictions par profil ----------------------------------------------------
echo '<div class="card mb-3"><div class="card-header"><h3 class="card-title"><i class="ti ti-users me-2"></i>' . __('Restrictions per profile', 'glpimcp') . '</h3></div><div class="card-body p-0">';
echo '<p class="text-muted px-3 pt-3">' . __('Open a profile to choose the tools and action types the AI assistant may use with it (tab « AI assistant (MCP) » of the profile).', 'glpimcp') . '</p>';
echo '<table class="table table-sm table-hover mb-0"><thead><tr><th>' . Profile::getTypeName(1) . '</th><th>' . __('AI assistant', 'glpimcp') . '</th><th></th></tr></thead><tbody>';
foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_profiles', 'ORDER' => 'name']) as $p) {
    $url = Profile::getFormURLWithID((int) $p['id']) . '&forcetab=' . urlencode(\GlpiPlugin\Glpimcp\ProfilePolicy::class . '$1');
    echo '<tr><td>' . htmlescape($p['name']) . '</td><td>' . htmlescape(\GlpiPlugin\Glpimcp\ProfilePolicy::summary(Permissions::policy((int) $p['id']))) . '</td>'
        . '<td><a class="btn btn-sm btn-outline-secondary" href="' . htmlescape($url) . '">' . __('Configure', 'glpimcp') . '</a></td></tr>';
}
echo '</tbody></table></div></div>';
}

if ($tab === 'clients') {
// --- Clients OAuth -----------------------------------------------------------
echo '<div class="card mb-3"><div class="card-header"><h3 class="card-title">' . __('Registered AI clients (OAuth)', 'glpimcp') . '</h3></div><div class="card-body p-0">';
// Recherche et pagination
$cbase = $CFG_GLPI['root_doc'] . '/plugins/glpimcp/front/config.form.php?tab=clients';
$cwhere = [];
$cq = trim((string) ($_GET['q'] ?? ''));
if ($cq !== '') {
    $like = ['LIKE', '%' . $cq . '%'];
    $cwhere[] = ['OR' => [['name' => $like], ['client_id' => $like], ['redirect_uris' => $like]]];
}
$cstate = (string) ($_GET['state'] ?? '');
$cwhere += match ($cstate) {
    'active' => ['is_active' => 1],
    'disabled' => ['is_active' => 0],
    'managed' => ['managed' => 1],
    default => [],
};
$ctotal = (int) $DB->request(['COUNT' => 'cpt', 'FROM' => 'glpi_plugin_glpimcp_oauthclients', 'WHERE' => $cwhere])->current()['cpt'];
$cpager = \GlpiPlugin\Glpimcp\Pager::fromRequest($cbase, ['q', 'state'], $ctotal, 25);
echo '<form method="get" action="' . htmlescape(strtok($cbase, '?')) . '" class="row g-2 align-items-end p-3 border-bottom">' . \GlpiPlugin\Glpimcp\Pager::hiddenFromBase($cbase);
echo '<div class="col-md-5"><label class="form-label">' . __('Search', 'glpimcp') . '</label><input type="search" name="q" class="form-control form-control-sm" value="' . htmlescape($cq)
    . '" placeholder="' . htmlescape(__('Name, client identifier or redirection address', 'glpimcp')) . '"></div>';
echo '<div class="col-md-3"><label class="form-label">' . __('Status') . '</label><select name="state" class="form-select form-select-sm">';
foreach (['' => __('All', 'glpimcp'), 'active' => __('Active', 'glpimcp'), 'disabled' => __('Disabled', 'glpimcp'), 'managed' => __('Managed by the company', 'glpimcp')] as $v => $label) {
    echo '<option value="' . $v . '"' . ($cstate === $v ? ' selected' : '') . '>' . htmlescape($label) . '</option>';
}
echo '</select></div><div class="col-md-3"><button type="submit" class="btn btn-sm btn-primary"><i class="ti ti-search me-1"></i>' . __('Search', 'glpimcp') . '</button>';
if ($cpager->params) {
    echo ' <a class="btn btn-sm btn-ghost-secondary" href="' . htmlescape($cbase) . '">' . __('Reset', 'glpimcp') . '</a>';
}
echo '</div></form>';
echo '<table class="table table-sm table-hover mb-0"><thead><tr><th>' . __('Name') . '</th><th>' . __('Redirection', 'glpimcp') . '</th><th>' . __('Creation date') . '</th><th>' . __('Last use', 'glpimcp') . '</th><th>' . __('Active users', 'glpimcp') . '</th><th></th></tr></thead><tbody>';
$clients = $DB->request(['FROM' => 'glpi_plugin_glpimcp_oauthclients', 'WHERE' => $cwhere, 'ORDER' => 'id DESC', 'LIMIT' => $cpager->per_page, 'START' => $cpager->offset()]);
foreach ($clients as $c) {
    $hosts = array_unique(array_map(fn($u) => parse_url((string) $u, PHP_URL_HOST), json_decode((string) $c['redirect_uris'], true) ?: []));
    $nb = countElementsInTable('glpi_plugin_glpimcp_tokens', ['oauthclients_id' => $c['id'], 'is_active' => 1]);
    echo '<tr><td>' . htmlescape($c['name']) . ($c['is_active'] ? '' : ' <span class="badge bg-red-lt">' . __('Disabled', 'glpimcp') . '</span>') . '</td>';
    echo '<td>' . htmlescape(implode(', ', $hosts)) . '</td><td>' . Html::convDateTime($c['date_creation']) . '</td>';
    echo '<td>' . ($c['last_use'] ? Html::convDateTime($c['last_use']) : '—') . '</td><td>' . (int) $nb . '</td><td>';
    echo '<form method="post" action="" class="d-inline">' . \GlpiPlugin\Glpimcp\Compat::csrfField() . Html::hidden('id', ['value' => $c['id']]) . Html::hidden('is_active', ['value' => $c['is_active'] ? 0 : 1]);
    echo '<button type="submit" name="client_toggle" class="btn btn-sm ' . ($c['is_active'] ? 'btn-outline-danger">' . __('Disable and cut access', 'glpimcp') : 'btn-outline-success">' . __('Enable', 'glpimcp')) . '</button></form>';
    echo ' <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#glpimcp_policy_' . (int) $c['id'] . '">' . __('Company policy', 'glpimcp') . '</button></td></tr>';
    // Politique « client géré par l'entreprise »
    echo '<tr class="collapse' . ($c['managed'] ? ' show' : '') . '" id="glpimcp_policy_' . (int) $c['id'] . '"><td colspan="6" class="bg-light">';
    echo '<form method="post" action="" class="row g-2 align-items-end p-2">' . \GlpiPlugin\Glpimcp\Compat::csrfField() . Html::hidden('id', ['value' => $c['id']]);
    echo '<div class="col-md-3"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="managed" value="1" id="m' . (int) $c['id'] . '"' . ($c['managed'] ? ' checked' : '') . '><label class="form-check-label" for="m' . (int) $c['id'] . '"><strong>' . __('Managed by the company', 'glpimcp') . '</strong></label></div>';
    echo '<div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="skip_consent" value="1" id="s' . (int) $c['id'] . '"' . ($c['skip_consent'] ? ' checked' : '') . '><label class="form-check-label" for="s' . (int) $c['id'] . '">' . __('No consent page (access granted after GLPI / SSO login)', 'glpimcp') . '</label></div></div>';
    echo '<div class="col-md-2"><label class="form-label">' . __('Imposed profile', 'glpimcp') . '</label><select name="forced_profiles_id" class="form-select form-select-sm"><option value="0">—</option>';
    foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_profiles', 'ORDER' => 'name']) as $p) {
        echo '<option value="' . (int) $p['id'] . '"' . ((int) $c['forced_profiles_id'] === (int) $p['id'] ? ' selected' : '') . '>' . htmlescape($p['name']) . '</option>';
    }
    echo '</select></div>';
    echo '<div class="col-md-1"><label class="form-label">' . __('Days', 'glpimcp') . '</label><input type="number" min="0" max="365" name="token_days" class="form-control form-control-sm" value="' . (int) $c['token_days'] . '"></div>';
    echo '<div class="col-md-2"><label class="form-label">' . __('Allowed IPs (CIDR)', 'glpimcp') . '</label><input type="text" name="allowed_ips" class="form-control form-control-sm" value="' . htmlescape((string) $c['allowed_ips']) . '"></div>';
    foreach (['rl_requests_per_minute' => __('Req./min', 'glpimcp'), 'rl_writes_per_hour' => __('Changes/h per account', 'glpimcp'), 'rl_tickets_per_hour' => __('Tickets/h per account', 'glpimcp'), 'rl_client_writes_per_hour' => __('Changes/h whole client', 'glpimcp')] as $k => $label) {
        echo '<div class="col-md-1"><label class="form-label small">' . $label . '</label><input type="number" min="0" name="' . $k . '" class="form-control form-control-sm" placeholder="' . __('default', 'glpimcp') . '" value="' . ($c[$k] === null ? '' : (int) $c[$k]) . '"></div>';
    }
    echo '<div class="col-md-1"><button type="submit" name="client_policy" class="btn btn-sm btn-primary">' . _sx('button', 'Save') . '</button></div>';
    echo '</form><small class="text-muted px-2">' . __('Managed: only accounts having the imposed profile can connect, always with that profile. Never more rights than the account has.', 'glpimcp') . '</small></td></tr>';
}
if (count($clients) === 0) {
    echo '<tr><td colspan="6" class="text-muted p-3">' . ($cwhere ? __('No result.', 'glpimcp') : __('No AI client connected through OAuth yet.', 'glpimcp')) . '</td></tr>';
}
echo '</tbody></table>' . $cpager->render() . '</div></div>';
}

if ($tab === 'journal') {
// --- Journal ------------------------------------------------------------------
echo '<div class="card"><div class="card-header"><h3 class="card-title">' . __('AI assistant activity (changes and reads)', 'glpimcp') . '</h3></div><div class="card-body p-0">';
\GlpiPlugin\Glpimcp\LogView::renderJournal($CFG_GLPI['root_doc'] . '/plugins/glpimcp/front/config.form.php?tab=journal');
echo '</div></div>';
}

echo '</div>';
Html::footer();
