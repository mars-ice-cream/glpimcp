<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced;

use GlpiPlugin\Glpimcp\Mcp\ToolException;

/** Accumule les opérations d'un plan de paramétrage, avec des références internes (ref) */
final class SetupPlan
{
    public array $ops = [];
    private array $refs = [];

    public function __construct(private Socle $socle)
    {
    }

    public function add(string $itemtype, array $spec, array $inp): void
    {
        $op = ['op' => 'add', 'itemtype' => $itemtype, 'input' => $inp];
        if (Common::t($spec['ref'] ?? null)) {
            $op['ref'] = (string) $spec['ref'];
            $this->refs[(string) $spec['ref']] = true;
        }
        $this->ops[] = $op;
    }

    public function ref(mixed $v): int|string
    {
        if (is_int($v) || Common::isDigits($v)) {
            return (int) $v;
        }
        if (is_string($v) && $v !== '') {
            if (!isset($this->refs[$v])) {
                throw new ToolException("Référence « {$v} » inconnue : elle doit être définie plus haut dans le plan (ordre : entités, lieux, groupes, utilisateurs, catégories, calendriers, SLA).");
            }
            return '@ref:' . $v;
        }
        return 0;
    }

    public function profileId(mixed $p): int
    {
        if (is_int($p) || Common::isDigits($p)) {
            return (int) $p;
        }
        $aliases = ['technicien' => 'Technician', 'tech' => 'Technician', 'utilisateur' => 'Self-Service', 'self-service' => 'Self-Service', 'admin' => 'Admin',
            'administrateur' => 'Admin', 'super-admin' => 'Super-Admin', 'superviseur' => 'Supervisor', 'observateur' => 'Observer', 'hotliner' => 'Hotliner'];
        $k = mb_strtolower(trim((string) $p), 'UTF-8');
        return Common::find($this->socle, 'Profile', $aliases[$k] ?? (string) $p, ['name'], 'Profil');
    }
}
