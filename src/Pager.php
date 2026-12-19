<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpimcp;

/**
 * Recherche et pagination des listes de l'administration (journal, clients IA).
 * Tout passe par l'URL (GET) : chaque page est un lien, partageable et compatible avec le bouton « précédent ».
 */
final class Pager
{
    public const SIZES = [25, 50, 100, 200];

    /** @param array<string, scalar> $params */
    public function __construct(public string $base, public array $params, public int $total, public int $per_page, public int $page)
    {
        $this->page = max(1, min($page, $this->pages()));
    }

    public static function fromRequest(string $base, array $keys, int $total, int $default_size = 50): self
    {
        $params = [];
        foreach ($keys as $k) {
            $v = trim((string) ($_GET[$k] ?? ''));
            if ($v !== '') {
                $params[$k] = mb_substr($v, 0, 200);
            }
        }
        $size = (int) ($_GET['n'] ?? $default_size);
        $size = in_array($size, self::SIZES, true) ? $size : $default_size;
        return new self($base, $params, $total, $size, (int) ($_GET['p'] ?? 1));
    }

    public function pages(): int
    {
        return max(1, (int) ceil($this->total / max(1, $this->per_page)));
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->per_page;
    }

    public function url(array $override = []): string
    {
        $q = array_filter($override + $this->params + ['n' => $this->per_page], fn($v) => $v !== '' && $v !== null);
        if (($q['n'] ?? 0) == 50) {
            unset($q['n']);
        }
        if (($q['p'] ?? 1) == 1) {
            unset($q['p']);
        }
        return $this->base . ($q ? (str_contains($this->base, '?') ? '&' : '?') . http_build_query($q) : '');
    }

    /** « 51–100 sur 1 234 » + liens de pages + taille de page */
    public function render(): string
    {
        $from = $this->total === 0 ? 0 : $this->offset() + 1;
        $to = min($this->total, $this->offset() + $this->per_page);
        $html = '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 px-3 py-2 border-top">';
        $html .= '<small class="text-muted">' . htmlescape(sprintf(__('%1$d–%2$d of %3$d', 'glpimcp'), $from, $to, $this->total)) . '</small>';
        if ($this->pages() > 1) {
            $html .= '<ul class="pagination pagination-sm m-0">';
            $link = fn(int $p, string $label, bool $active = false, bool $disabled = false) => '<li class="page-item' . ($active ? ' active' : '') . ($disabled ? ' disabled' : '')
                . '"><a class="page-link" href="' . htmlescape($this->url(['p' => $p])) . '">' . $label . '</a></li>';
            $html .= $link(max(1, $this->page - 1), '‹', false, $this->page === 1);
            $shown = array_unique(array_filter([1, $this->page - 2, $this->page - 1, $this->page, $this->page + 1, $this->page + 2, $this->pages()], fn($p) => $p >= 1 && $p <= $this->pages()));
            sort($shown);
            $prev = 0;
            foreach ($shown as $p) {
                if ($p - $prev > 1) {
                    $html .= '<li class="page-item disabled"><span class="page-link">…</span></li>';
                }
                $html .= $link($p, (string) $p, $p === $this->page);
                $prev = $p;
            }
            $html .= $link(min($this->pages(), $this->page + 1), '›', false, $this->page === $this->pages());
            $html .= '</ul>';
        }
        $html .= '<div class="btn-group btn-group-sm">';
        foreach (self::SIZES as $size) {
            $html .= '<a class="btn ' . ($size === $this->per_page ? 'btn-secondary' : 'btn-outline-secondary') . '" href="' . htmlescape($this->url(['n' => $size, 'p' => 1])) . '">' . $size . '</a>';
        }
        $html .= '</div></div>';
        return $html;
    }

    /** Champ caché pour chaque paramètre fixe de l'URL de base (ex. tab=journal) */
    public static function hiddenFromBase(string $base): string
    {
        parse_str((string) parse_url($base, PHP_URL_QUERY), $fixed);
        $html = '';
        foreach ($fixed as $k => $v) {
            $html .= '<input type="hidden" name="' . htmlescape((string) $k) . '" value="' . htmlescape((string) $v) . '">';
        }
        return $html;
    }
}
