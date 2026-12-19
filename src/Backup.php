<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpimcp;

use GlpiPlugin\Glpimcp\Mcp\AuditLog;

/**
 * Sauvegarde de ce qu'une action IA a supprimé (corbeille, suppression définitive, liens retirés),
 * enregistrée avec l'entrée du journal et téléchargeable en CSV (séparateur « ; », UTF-8 avec BOM : s'ouvre
 * directement dans Excel ou LibreOffice).
 */
final class Backup
{
    public const FIXED = ['Type', 'Itemtype', 'ID', 'Nom', 'Action'];

    public static function url(int $log_id): string
    {
        global $CFG_GLPI;
        return rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/') . '/plugins/glpimcp/front/backup.php?id=' . $log_id;
    }

    /** @return array<int, array> éléments sauvegardés d'une entrée de journal */
    public static function items(array $log): array
    {
        $items = json_decode((string) ($log['backup'] ?? ''), true);
        return is_array($items) ? $items : [];
    }

    /** CSV : une ligne par élément supprimé, colonnes fixes puis l'union des champs (id d'abord) */
    public static function csv(array $items): string
    {
        $fields = [];
        foreach ($items as $it) {
            foreach (array_keys((array) ($it['champs'] ?? [])) as $f) {
                $fields[$f] = true;
            }
        }
        unset($fields['id']);
        $fields = array_keys($fields);
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, [...self::FIXED, ...$fields], ';', '"', '');
        foreach ($items as $it) {
            $row = array_map([self::class, 'cell'], [(string) ($it['type'] ?? ''), (string) ($it['itemtype'] ?? ''), (string) ($it['id'] ?? ''), (string) ($it['nom'] ?? ''), (string) ($it['action'] ?? '')]);
            foreach ($fields as $f) {
                $v = $it['champs'][$f] ?? '';
                $row[] = self::cell(is_scalar($v) || $v === null ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE));
            }
            fputcsv($out, $row, ';', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);
        return $csv;
    }

    /** Neutralise les formules (=, +, -, @) pour qu'un tableur ne les exécute pas à l'ouverture */
    private static function cell(string $v): string
    {
        return $v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) && !is_numeric($v) ? "'" . $v : $v;
    }

    public static function filename(array $log): string
    {
        return sprintf('glpimcp-sauvegarde-%d-%s.csv', (int) $log['id'], date('Ymd-His', strtotime((string) $log['date_creation']) ?: time()));
    }
}
