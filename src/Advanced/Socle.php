<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced;

use Glpi\Error\ErrorHandler;
use GlpiPlugin\Glpimcp\Mcp\Context;
use GlpiPlugin\Glpimcp\Mcp\Items;
use GlpiPlugin\Glpimcp\Mcp\Permissions;
use GlpiPlugin\Glpimcp\Mcp\Server;
use GlpiPlugin\Glpimcp\Mcp\Tool;
use GlpiPlugin\Glpimcp\Mcp\ToolException;
use Throwable;

/**
 * Appelle les outils du socle dans le même processus, avec le contexte (utilisateur, profil, jeton) de la requête :
 * mêmes droits, mêmes interrupteurs, même aperçu / confirmation / journal que par le protocole MCP.
 * Les résultats sont normalisés comme s'ils avaient traversé le JSON.
 */
final class Socle
{
    /** @var array<string, Tool>|null */
    private static ?array $registry = null;
    private array $cache = [];

    public function __construct(private Context $ctx)
    {
    }

    private static function find(string $name): ?Tool
    {
        if (self::$registry === null) {
            self::$registry = [];
            foreach (Server::toolClasses() as $class) {
                if (class_exists($class)) {
                    /** @var Tool $t */
                    $t = new $class();
                    self::$registry[$t->name()] = $t;
                }
            }
        }
        return self::$registry[$name] ?? null;
    }

    public function call(string $name, array $args = []): mixed
    {
        $tool = self::find($name);
        if ($tool === null || !$tool->isAvailable($this->ctx) || !Permissions::toolAllowed($name)) {
            throw new ToolException("Socle GLPI : outil « {$name} » indisponible pour ce compte ou retiré par l'administrateur.");
        }
        try {
            $data = $tool->call($args, $this->ctx);
        } catch (ToolException $e) {
            throw $e;
        } catch (Throwable $e) {
            ErrorHandler::logCaughtException($e);
            Items::flushMessages();
            throw new ToolException('Erreur GLPI : ' . $e->getMessage());
        }
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        return json_decode((string) $json, true);
    }

    public function exportAll(string $itemtype, ?array $fields = null, ?array $filters = null, int $max_rows = 50000, bool $include_deleted = false): array
    {
        $key = json_encode(['export', $itemtype, $fields, $filters, $include_deleted]);
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }
        $rows = [];
        $after = -1;
        while (true) {
            $args = ['itemtype' => $itemtype, 'after_id' => $after, 'limit' => 1000];
            if ($fields) {
                $args['fields'] = array_values($fields);
            }
            if ($filters) {
                $args['filters'] = $filters;
            }
            if ($include_deleted) {
                $args['include_deleted'] = true;
            }
            $page = $this->call('glpi_export', $args);
            foreach ($page['lignes'] ?? [] as $r) {
                $rows[] = $r;
            }
            $after = $page['page_suivante_after_id'] ?? null;
            if ($after === null || count($rows) >= $max_rows) {
                break;
            }
        }
        return $this->cache[$key] = $rows;
    }

    /** @return array<string, int> valeur => nombre */
    public function countBy(string $itemtype, string $field, ?array $filters = null): array
    {
        $args = ['itemtype' => $itemtype, 'group_by' => $field];
        if ($filters) {
            $args['filters'] = $filters;
        }
        $out = [];
        foreach ($this->call('glpi_export', $args)['décomptes'] ?? [] as $d) {
            $out[(string) $d['valeur']] = (int) $d['nombre'];
        }
        return $out;
    }

    public function facts(?array $counts = null): array
    {
        $key = 'facts' . json_encode($counts);
        return $this->cache[$key] ??= (array) $this->call('glpi_system_facts', ['counts' => $counts ?? []]);
    }

    public function whoami(): array
    {
        return $this->cache['whoami'] ??= (array) $this->call('glpi_whoami');
    }

    public function apply(string $summary, array $operations, string $client): array
    {
        return (array) $this->call('glpi_apply_operations', ['summary' => $summary, 'operations' => $operations, 'client' => $client]);
    }
}
