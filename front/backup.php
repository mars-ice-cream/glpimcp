<?php

/**
 * GLPI MCP — téléchargement de la sauvegarde CSV de ce qu'une action IA a supprimé
 *
 * @license GPL-3.0-or-later
 */

use GlpiPlugin\Glpimcp\Backup;
use GlpiPlugin\Glpimcp\Mcp\AuditLog;

Session::checkLoginUser();

$log = AuditLog::get((int) ($_GET['id'] ?? 0));
$me  = (int) Session::getLoginUserID();
// Même règle que le détail du journal : l'auteur de l'action ou un administrateur
if ($log === null || ((int) $log['users_id'] !== $me && !Session::haveRight('config', UPDATE))) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}
$items = Backup::items($log);
if ($items === []) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . Backup::filename($log) . '"');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo Backup::csv($items);
