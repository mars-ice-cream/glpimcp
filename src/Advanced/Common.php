<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced;

use GlpiPlugin\Glpimcp\Mcp\ToolException;

/** Petites fonctions partagées par les outils avancés */
final class Common
{
    public const TYPE_LABELS = [
        'Computer' => 'Ordinateur', 'NetworkEquipment' => 'Matériel réseau', 'Printer' => 'Imprimante', 'Monitor' => 'Moniteur',
        'Peripheral' => 'Périphérique', 'Phone' => 'Téléphone', 'Appliance' => 'Applicatif', 'DatabaseInstance' => 'Instance de base de données',
        'Database' => 'Base de données', 'Rack' => 'Baie', 'PDU' => 'PDU', 'Enclosure' => 'Châssis', 'Cluster' => 'Cluster', 'Software' => 'Logiciel',
        'Domain' => 'Domaine', 'Datacenter' => 'Centre de données', 'DCRoom' => 'Salle serveur', 'Ticket' => 'Ticket',
    ];
    public const TYPE_LABELS_PLURAL = [
        'Computer' => 'Ordinateurs', 'NetworkEquipment' => 'Matériels réseau', 'Printer' => 'Imprimantes', 'Monitor' => 'Moniteurs',
        'Peripheral' => 'Périphériques', 'Phone' => 'Téléphones', 'Appliance' => 'Applicatifs', 'DatabaseInstance' => 'Instances de bases de données',
        'Database' => 'Bases de données', 'Rack' => 'Baies', 'PDU' => 'PDU', 'Enclosure' => 'Châssis', 'Cluster' => 'Clusters',
    ];

    public static function typeLabel(string $t, bool $plural = false): string
    {
        return ($plural ? self::TYPE_LABELS_PLURAL : self::TYPE_LABELS)[$t] ?? $t;
    }

    /** Vrai au sens de Python (0, '', [], null, false sont faux ; '0' est vrai) */
    public static function t(mixed $v): bool
    {
        return !($v === null || $v === false || $v === '' || $v === [] || $v === 0 || $v === 0.0);
    }

    /** minuscules, sans accents, ponctuation → espaces */
    public static function norm(mixed $s): string
    {
        $s = mb_strtolower(html_entity_decode((string) ($s ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'UTF-8');
        if (class_exists(\Normalizer::class)) {
            $s = (string) \Normalizer::normalize($s, \Normalizer::FORM_KD);
        }
        $s = (string) preg_replace('/\p{Mn}+/u', '', $s);
        $s = (string) preg_replace('/[^\x00-\x7F]/u', '', $s);
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $s));
    }

    public static function plain(mixed $h): string
    {
        $h = (string) preg_replace('/<(br|\/p)/i', ' <$1', (string) ($h ?? ''));
        $h = html_entity_decode((string) preg_replace('/<[^>]+>/', '', $h), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string) preg_replace('/\s+/u', ' ', $h));
    }

    public static function phpQuote(string $s): string
    {
        return preg_quote($s, '/');
    }

    public static function isDigits(mixed $v): bool
    {
        return is_string($v) && $v !== '' && ctype_digit($v);
    }

    /** Résout un nom en id parmi les éléments VISIBLES de l'utilisateur */
    public static function find(Socle $socle, string $itemtype, mixed $value, array $fields = ['name', 'completename'], ?string $label = null): int
    {
        if (is_int($value) || self::isDigits($value)) {
            return (int) $value;
        }
        $v = trim((string) $value);
        $rows = [];
        foreach ($fields as $f) {
            try {
                $rows = $socle->call('glpi_export', ['itemtype' => $itemtype, 'filters' => [$f => $v], 'limit' => 3, 'fields' => ['name']])['lignes'] ?? [];
            } catch (ToolException) {
                continue;
            }
            if ($rows) {
                break;
            }
        }
        if (count($rows) !== 1) {
            throw new ToolException(sprintf('%s « %s » %s : utilise son id.', $label ?? $itemtype, $v, $rows ? 'ambigu (plusieurs résultats)' : 'introuvable'));
        }
        return (int) $rows[0]['id'];
    }

    public static function findOrNone(Socle $socle, string $itemtype, mixed $value, string $field = 'name'): ?int
    {
        $rows = $socle->call('glpi_export', ['itemtype' => $itemtype, 'filters' => [$field => trim((string) $value)], 'limit' => 2, 'fields' => ['name']])['lignes'] ?? [];
        return $rows ? (int) $rows[0]['id'] : null;
    }

    /** Équivalent de difflib.SequenceMatcher(None, a, b).ratio() (Ratcliff/Obershelp) */
    public static function ratio(string $a, string $b): float
    {
        $la = mb_strlen($a);
        $lb = mb_strlen($b);
        if ($la + $lb === 0) {
            return 1.0;
        }
        $A = mb_str_split($a);
        $B = mb_str_split($b);
        return 2.0 * self::matches($A, 0, $la, $B, 0, $lb) / ($la + $lb);
    }

    private static function matches(array $A, int $alo, int $ahi, array $B, int $blo, int $bhi): int
    {
        if ($alo >= $ahi || $blo >= $bhi) {
            return 0;
        }
        // plus longue sous-chaîne commune (la plus à gauche dans A, puis dans B), comme difflib
        $best_i = $alo;
        $best_j = $blo;
        $best = 0;
        $len = [];
        for ($i = $alo; $i < $ahi; $i++) {
            $new = [];
            for ($j = $blo; $j < $bhi; $j++) {
                if ($A[$i] === $B[$j]) {
                    $k = ($len[$j - 1] ?? 0) + 1;
                    $new[$j] = $k;
                    if ($k > $best) {
                        $best_i = $i - $k + 1;
                        $best_j = $j - $k + 1;
                        $best = $k;
                    }
                }
            }
            $len = $new;
        }
        if ($best === 0) {
            return 0;
        }
        return $best
            + self::matches($A, $alo, $best_i, $B, $blo, $best_j)
            + self::matches($A, $best_i + $best, $ahi, $B, $best_j + $best, $bhi);
    }
}
