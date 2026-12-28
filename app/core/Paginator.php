<?php
declare(strict_types=1);

final class Paginator
{
    public int $page;
    public int $perPage;
    public int $total;
    public int $pages;

    public function __construct(int $total, int $perPage = 25, ?int $page = null)
    {
        $this->total   = max(0, $total);
        $this->perPage = max(1, $perPage);
        $this->pages   = max(1, (int)ceil($this->total / $this->perPage));
        $req = $page ?? (int)($_GET['page'] ?? 1);
        $this->page = min(max(1, $req), $this->pages);
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }

    public function links(): string
    {
        if ($this->pages <= 1) {
            return '';
        }
        $q = $_GET;
        $mk = function (int $p, string $label, bool $active = false, bool $disabled = false) use ($q) {
            if ($disabled) {
                return '<span class="pg disabled">' . $label . '</span>';
            }
            $q['page'] = $p;
            return '<a class="pg' . ($active ? ' active' : '') . '" href="?' . e(http_build_query($q)) . '">' . $label . '</a>';
        };
        $out = $mk($this->page - 1, '&laquo;', false, $this->page <= 1);
        $start = max(1, $this->page - 2);
        $end   = min($this->pages, $this->page + 2);
        if ($start > 1) {
            $out .= $mk(1, '1');
            if ($start > 2) {
                $out .= '<span class="pg disabled">&hellip;</span>';
            }
        }
        for ($i = $start; $i <= $end; $i++) {
            $out .= $mk($i, (string)$i, $i === $this->page);
        }
        if ($end < $this->pages) {
            if ($end < $this->pages - 1) {
                $out .= '<span class="pg disabled">&hellip;</span>';
            }
            $out .= $mk($this->pages, (string)$this->pages);
        }
        $out .= $mk($this->page + 1, '&raquo;', false, $this->page >= $this->pages);
        return '<nav class="pagination" aria-label="Halaman">' . $out . '</nav>';
    }
}
