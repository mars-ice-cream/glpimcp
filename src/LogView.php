<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpimcp;

use GlpiPlugin\Glpimcp\Mcp\AuditLog;
use Html;

/**
 * Affichage du journal des actions IA dans l'interface GLPI.
 */
final class LogView
{
    public const STATUS_BADGES = [
        'exécuté' => 'bg-green-lt',
        'échec'   => 'bg-red-lt',
        'refusé'  => 'bg-orange-lt',
        'annulé'  => 'bg-secondary-lt',
        'lu'      => 'bg-azure-lt',
    ];

    /** Statut enregistré (clé française stable) → libellé dans la langue de l'utilisateur */
    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'exécuté'  => __('executed', 'glpimcp'),
            'échec'    => __('failed', 'glpimcp'),
            'refusé'   => __('refused', 'glpimcp'),
            'annulé'   => __('cancelled', 'glpimcp'),
            'approuvé' => __('approved', 'glpimcp'),
            'suspendu' => __('suspended', 'glpimcp'),
            'lu'       => __('read', 'glpimcp'),
            default    => $status,
        };
    }

    public static function url(int $id): string
    {
        global $CFG_GLPI;
        return $CFG_GLPI['root_doc'] . '/plugins/glpimcp/front/log.form.php?id=' . $id;
    }

    /**
     * Journal complet de l'administration : recherche (texte, utilisateur), filtres (type, statut, période) et pagination.
     */
    public static function renderJournal(string $base): void
    {
        global $DB;

        $where = [];
        $q = trim((string) ($_GET['q'] ?? ''));
        if ($q !== '') {
            $like = ['LIKE', '%' . $q . '%'];
            $or = [['summary' => $like], ['tool' => $like], ['client' => $like]];
            if (ctype_digit($q)) {
                $or[] = ['id' => (int) $q];
            }
            $uids = [];
            foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_users', 'WHERE' => ['OR' => [['name' => $like], ['realname' => $like], ['firstname' => $like]]], 'LIMIT' => 500]) as $u) {
                $uids[] = (int) $u['id'];
            }
            if ($uids) {
                $or[] = ['users_id' => $uids];
            }
            $where[] = ['OR' => $or];
        }
        $kind = (string) ($_GET['kind'] ?? '');
        if (in_array($kind, [AuditLog::KIND_CHANGE, AuditLog::KIND_READ], true)) {
            $where['kind'] = $kind;
        }
        $status = (string) ($_GET['status'] ?? '');
        if (isset(self::STATUS_BADGES[$status]) || in_array($status, ['approuvé', 'suspendu'], true)) {
            $where['status'] = $status;
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            $d = (string) ($_GET[$k] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                $where[] = ['date_creation' => [$op, $d . ($k === 'from' ? ' 00:00:00' : ' 23:59:59')]];
            }
        }
        $total = (int) $DB->request(['COUNT' => 'cpt', 'FROM' => AuditLog::TABLE, 'WHERE' => $where])->current()['cpt'];
        $pager = \GlpiPlugin\Glpimcp\Pager::fromRequest($base, ['q', 'kind', 'status', 'from', 'to'], $total);

        // Formulaire de recherche (GET)
        echo '<form method="get" action="' . htmlescape(strtok($base, '?')) . '" class="row g-2 align-items-end p-3 border-bottom">' . \GlpiPlugin\Glpimcp\Pager::hiddenFromBase($base);
        echo '<div class="col-md-4"><label class="form-label">' . __('Search', 'glpimcp') . '</label><input type="search" name="q" class="form-control form-control-sm" value="'
            . htmlescape($q) . '" placeholder="' . htmlescape(__('Text, tool, assistant, user or #', 'glpimcp')) . '"></div>';
        echo '<div class="col-md-2"><label class="form-label">' . __('Type', 'glpimcp') . '</label><select name="kind" class="form-select form-select-sm">';
        foreach (['' => __('All', 'glpimcp'), AuditLog::KIND_CHANGE => __('Changes', 'glpimcp'), AuditLog::KIND_READ => __('Reads', 'glpimcp')] as $v => $label) {
            echo '<option value="' . htmlescape($v) . '"' . ($kind === $v ? ' selected' : '') . '>' . htmlescape($label) . '</option>';
        }
        echo '</select></div><div class="col-md-2"><label class="form-label">' . __('Status') . '</label><select name="status" class="form-select form-select-sm"><option value="">' . __('All', 'glpimcp') . '</option>';
        foreach (['exécuté', 'lu', 'refusé', 'échec', 'annulé', 'approuvé', 'suspendu'] as $st) {
            echo '<option value="' . htmlescape($st) . '"' . ($status === $st ? ' selected' : '') . '>' . htmlescape(self::statusLabel($st)) . '</option>';
        }
        echo '</select></div>';
        foreach (['from' => __('From', 'glpimcp'), 'to' => __('To', 'glpimcp')] as $k => $label) {
            echo '<div class="col-md-1"><label class="form-label">' . $label . '</label><input type="date" name="' . $k . '" class="form-control form-control-sm" value="' . htmlescape((string) ($_GET[$k] ?? '')) . '"></div>';
        }
        echo '<div class="col-md-2"><button type="submit" class="btn btn-sm btn-primary"><i class="ti ti-search me-1"></i>' . __('Search', 'glpimcp') . '</button>';
        if ($pager->params) {
            echo ' <a class="btn btn-sm btn-ghost-secondary" href="' . htmlescape($base) . '">' . __('Reset', 'glpimcp') . '</a>';
        }
        echo '</div></form>';

        self::renderTable($where, $pager->per_page, true, $pager->offset());
        echo $pager->render();
    }

    public static function renderTable(array $where, int $limit = 200, bool $show_user = true, int $offset = 0): void
    {
        global $DB;

        echo '<table class="table table-sm table-hover mb-0"><thead><tr>';
        echo '<th>#</th><th>' . __('Date') . '</th>';
        if ($show_user) {
            echo '<th>' . \User::getTypeName(1) . '</th>';
        }
        echo '<th>' . __('Assistant', 'glpimcp') . '</th><th>' . __('Tool', 'glpimcp') . '</th><th>' . __('Status') . '</th><th>' . __('Summary', 'glpimcp') . '</th><th></th>';
        echo '</tr></thead><tbody>';

        $rows = $DB->request(['FROM' => AuditLog::TABLE, 'WHERE' => $where, 'ORDER' => 'id DESC', 'LIMIT' => $limit, 'START' => $offset]);
        foreach ($rows as $log) {
            $badge = self::STATUS_BADGES[$log['status']] ?? 'bg-secondary-lt';
            $undo  = json_decode((string) ($log['undo'] ?? ''), true) ?: [];
            echo '<tr>';
            echo '<td><a href="' . htmlescape(self::url((int) $log['id'])) . '">' . (int) $log['id'] . '</a></td>';
            echo '<td>' . Html::convDateTime($log['date_creation']) . '</td>';
            if ($show_user) {
                echo '<td>' . htmlescape(getUserName($log['users_id'])) . '</td>';
            }
            echo '<td>' . htmlescape($log['client'] ?: '—') . '</td>';
            echo '<td><code>' . htmlescape($log['tool']) . '</code>' . (($log['kind'] ?? '') === AuditLog::KIND_READ ? ' <i class="ti ti-eye text-muted" title="' . htmlescape(__('Read', 'glpimcp')) . '"></i>' : '') . '</td>';
            echo '<td><span class="badge ' . $badge . '">' . htmlescape(self::statusLabel((string) $log['status'])) . '</span>';
            if ((int) $log['rolled_back_by']) {
                echo ' <span class="badge bg-purple-lt">' . sprintf(__('undone (#%d)', 'glpimcp'), (int) $log['rolled_back_by']) . '</span>';
            }
            if ((int) $log['rollback_of']) {
                echo ' <span class="badge bg-purple-lt">' . sprintf(__('undo of #%d', 'glpimcp'), (int) $log['rollback_of']) . '</span>';
            }
            echo '</td>';
            echo '<td>' . htmlescape($log['summary']) . '</td>';
            echo '<td class="text-end text-nowrap">';
            if (!empty($log['backup'])) {
                echo '<a class="btn btn-sm btn-ghost-primary" href="' . htmlescape(Backup::url((int) $log['id'])) . '" title="' . htmlescape(__('Backup of what was deleted', 'glpimcp')) . '"><i class="ti ti-file-download"></i></a> ';
            }
            if ($log['status'] === 'exécuté' && $undo !== [] && !(int) $log['rolled_back_by']) {
                echo '<a class="btn btn-sm btn-outline-warning" href="' . htmlescape(self::url((int) $log['id'])) . '"><i class="ti ti-arrow-back-up me-1"></i>' . __('Undo…', 'glpimcp') . '</a>';
            } else {
                echo '<a class="btn btn-sm btn-ghost-secondary" href="' . htmlescape(self::url((int) $log['id'])) . '">' . __('Details', 'glpimcp') . '</a>';
            }
            echo '</td></tr>';
        }
        if (count($rows) === 0) {
            echo '<tr><td colspan="8" class="text-muted p-3">' . ($where ? __('No result.', 'glpimcp') : __('No AI action yet.', 'glpimcp')) . '</td></tr>';
        }
        echo '</tbody></table>';
    }
}
