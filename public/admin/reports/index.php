<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';
require_once APP_PATH . '/core/stock_ui.php';
require_once APP_PATH . '/core/temp_ui.php';

$defs = ReportService::defs();
$key  = (string)($_GET['r'] ?? '');
if ($key !== '' && !isset($defs[$key])) {
    Flash::add('error', 'Laporan tidak dikenal.');
    redirect(self_path());
}
if ($key === '') {
    render_page('Laporan', 'laporan', function () use ($defs) {
        $groups = [];
        foreach ($defs as $k => $d) { $groups[$d['group']][$k] = $d; }
        ?><div class="alert alert-info">Semua laporan membaca data langsung dari database dan mengikuti filter yang dipilih. Ekspor tersedia sebagai <strong>CSV</strong> (dapat dibuka di Excel, UTF-8) dan
            <strong>Cetak / Simpan PDF</strong> lewat dialog cetak browser.</div>
        <?php foreach ($groups as $g => $items): ?><section class="card"><h2 class="card-title"><?= e($g) ?></h2><div class="report-list">
            <?php foreach ($items as $k => $d): ?><a class="report-link" href="?r=<?= e($k) ?>"><?= e($d['title']) ?></a><?php endforeach; ?></div></section><?php endforeach;
    });
    return;
}

$def  = $defs[$key];
$f    = ReportService::readFilters($_GET);
$printAll = isset($_GET['print']);                 // mode cetak: tanpa halaman, sampai PRINT_MAX baris
const REPORT_PRINT_MAX = 2000;
$page = $printAll ? 1 : max(1, (int)($_GET['page'] ?? 1));
$per  = $printAll ? REPORT_PRINT_MAX : 50;
$res  = ReportService::run($key, $f, $per, ($page - 1) * $per);
$pager = new Paginator($res['total'], $per, $page);
$qs = http_build_query(array_filter(array_merge($_GET, ['r' => $key]), fn($v, $k) => $k !== 'page' && $k !== 'print' && $v !== '', ARRAY_FILTER_USE_BOTH));

render_page($def['title'], 'laporan', function () use ($def, $key, $f, $res, $pager, $qs, $printAll, $page, $per) {
    $L = ReportService::FILTER_LABELS;
    $field = function (string $k) use ($f, $def, $L): string {
        $lab = '<label class="field"><span>' . e($L[$k] ?? $k) . '</span>';
        switch ($k) {
            case 'from': case 'to': case 'asof': return $lab . '<input type="date" name="' . $k . '" value="' . e($f[$k]) . '"></label>';
            case 'material_id': return $lab . html_select($k, opts_materials(false), $f[$k], 'Semua') . '</label>';
            case 'supplier_id': return $lab . html_select($k, opts_suppliers(false), $f[$k], 'Semua') . '</label>';
            case 'warehouse_id': return $lab . html_select($k, opts_warehouses(false), $f[$k], 'Semua') . '</label>';
            case 'category_id': return $lab . html_select($k, array_column(Database::fetchAll('SELECT id, name FROM material_categories ORDER BY id'), 'name', 'id'), $f[$k], 'Semua') . '</label>';
            case 'device_id': return $lab . html_select($k, opts_devices(), $f[$k], 'Semua') . '</label>';
            case 'shift': return $lab . html_select($k, ['1' => 'Shift 1', '2' => 'Shift 2', '3' => 'Shift 3', 'none' => 'Di luar shift'], $f[$k], 'Semua') . '</label>';
            case 'month': return $lab . html_select($k, array_combine(range(1, 12), array_map('month_name', range(1, 12))), $f[$k]) . '</label>';
            case 'year': return $lab . html_select($k, array_combine(range((int)date('Y'), 2020), range((int)date('Y'), 2020)), $f[$k]) . '</label>';
            case 'status': $o = $def['status_opts'] ?? []; return $lab . html_select($k, array_combine($o, $o), $f[$k], 'Semua') . '</label>';
        }
        return '';
    };
    $ncols = count($def['cols']) + 1;                // +1 kolom No
    $land = $ncols > 7;                              // laporan lebar dicetak landscape
    $sizeCls = $ncols >= 15 ? 'rpt-cols-14' : ($ncols >= 10 ? 'rpt-cols-10' : '');
    $needAll = !$printAll && $res['total'] > $per;   // lebih dari satu halaman layar -> cetak lewat mode "semua"
    ?>
    <p class="no-print"><a href="<?= e(self_path()) ?>">&larr; Semua laporan</a></p>
    <section class="card rpt-sheet <?= $land ? 'rpt-sheet-landscape' : 'rpt-sheet-portrait' ?> <?= e($sizeCls) ?>">
        <form method="get" class="filters filters-wide no-print"><input type="hidden" name="r" value="<?= e($key) ?>">
            <?php foreach ($def['filters'] as $k) { echo $field($k); } ?>
            <div class="filters-actions"><button class="btn btn-primary" type="submit">Terapkan</button><a class="btn btn-ghost" href="?r=<?= e($key) ?>">Reset</a>
                <a class="btn btn-ghost" href="<?= e(url('admin/reports/export.php?' . $qs)) ?>">Unduh CSV</a><?php if ($needAll): ?><a class="btn btn-primary" href="<?= e(self_path() . '?' . $qs . '&print=1') ?>">Cetak / Simpan PDF (semua <?= e(fmt_number(min($res['total'], REPORT_PRINT_MAX))) ?> baris)</a><?php else: ?><button type="button" class="btn btn-primary" data-print>Cetak / Simpan PDF</button><?php endif; ?></div></form>
        <?php if ($printAll): ?><div class="alert alert-info no-print">Mode cetak: menampilkan <?= e(fmt_number(count($res['rows']))) ?> dari <?= e(fmt_number($res['total'])) ?> baris<?= $res['total'] > REPORT_PRINT_MAX ? ' (dibatasi ' . e(fmt_number(REPORT_PRINT_MAX)) . ' baris; persempit filter atau pakai Unduh CSV untuk data lengkap)' : '' ?>. Klik <strong>Cetak / Simpan PDF</strong> untuk membuka dialog cetak.
            <button type="button" class="btn btn-primary btn-sm" data-print>Cetak sekarang</button></div><?php endif; ?>
        <?php
        $names = ['material_id' => opts_materials(false), 'supplier_id' => opts_suppliers(false), 'warehouse_id' => opts_warehouses(false), 'device_id' => opts_devices(),
                  'category_id' => array_column(Database::fetchAll('SELECT id, name FROM material_categories ORDER BY id'), 'name', 'id')];
        $meta = []; $periode = null;
        foreach ($def['filters'] as $k) {
            $v = $f[$k] ?? '';
            if ($k === 'from' || $k === 'to') {
                if ($periode === null) { $periode = fmt_date($f['from']) . ' s/d ' . fmt_date($f['to']); $meta[] = ['Periode', $periode]; }
            } elseif ($k === 'asof') { $periode = 'Posisi per ' . fmt_date($f['asof']); $meta[] = ['Posisi per tanggal', fmt_date($f['asof'])];
            } elseif ($k === 'month') { $periode = month_name((int)$f['month']) . ' ' . $f['year']; $meta[] = ['Periode', $periode];
            } elseif ($k === 'year') { if (!in_array('month', $def['filters'], true)) { $periode = 'Tahun ' . $f['year']; $meta[] = ['Tahun', (string)$f['year']]; }
            } elseif (isset($names[$k])) { $meta[] = [$L[$k] ?? $k, $v ? (string)($names[$k][$v] ?? $v) : 'Semua'];
            } elseif ($k === 'shift') { $meta[] = ['Shift', $v === '' ? 'Semua' : ($v === 'none' ? 'Di luar shift' : 'Shift ' . $v)];
            } elseif ($k === 'status') { $meta[] = ['Status', $v === '' ? 'Semua' : str_replace('_', ' ', (string)$v)]; }
        }
        $shown = count($res['rows']);
        $meta[] = ['Jumlah data', fmt_number($res['total']) . ' baris' . ($shown < $res['total'] ? ' (ditampilkan ' . fmt_number($shown) . ')' : '')];
        echo print_letterhead($def['title'], 'Kelompok laporan: ' . $def['group'], $meta);
        ?>
        <?php if (!$res['rows']): ?><div class="empty">Tidak ada data pada filter ini.</div><?php else: ?>
        <div class="table-wrap"><table class="table table-stock rpt-table"><thead><tr><th class="w-no">No</th>
            <?php foreach ($def['cols'] as $c): ?><th><?= e($c[0]) ?></th><?php endforeach; ?></tr></thead><tbody>
        <?php $no = ($page - 1) * $per; foreach ($res['rows'] as $r): $no++; ?><tr><td class="ctr"><?= $no ?></td>
            <?php foreach ($def['cols'] as $ck => $c): $num = in_array($c[1], ['qty', 'milli', 'dec2', 'int'], true); ?><td class="<?= $num ? 'num' : '' ?>"><?= e((string)ReportService::cell($r[$ck] ?? null, $c[1], false)) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div>
        <div class="table-foot"><span class="muted"><?= e(fmt_number($res['total'])) ?> baris<?= $res['total'] > ReportService::MAX_EXPORT ? ' (ekspor dibatasi ' . e(fmt_number(ReportService::MAX_EXPORT)) . ' baris pertama; persempit filter)' : '' ?></span><?= $printAll ? '' : $pager->links() ?></div><?php endif; ?>
        <?php if ($res['rows']): echo print_signatures(['Dibuat oleh', 'Diperiksa oleh', 'Disetujui oleh'], ['Admin / Petugas', 'Supervisor', 'Kepala Gudang']); endif; ?>
        <?= print_footer($def['title']) ?>
    </section><?php
});
