<?php
declare(strict_types=1);
require_once __DIR__ . '/stock_ui.php';   // html_select(), opts_warehouses(), dll. dipakai halaman suhu
/** Helper tampilan monitoring suhu. */
/** Normalisasi rentang tanggal filter suhu agar tanggal terbalik/rentang ekstrem tidak menghasilkan query tak terkendali. */
function temp_date_range(string $fromInput, string $toInput, string $defaultFrom, string $defaultTo, int $maxDays = 366): array
{
    $from = valid_date($fromInput) ?: $defaultFrom;
    $to = valid_date($toInput) ?: $defaultTo;
    if ($from > $to) { [$from, $to] = [$to, $from]; }
    $span = (int)((strtotime($to) - strtotime($from)) / 86400);
    if ($span > $maxDays) { $from = date('Y-m-d', strtotime($to . ' -' . $maxDays . ' days')); }
    return [$from, $to];
}


function temp_badge(?string $s): string
{
    $m = ['AMAN' => 'badge-aman', 'WASPADA' => 'badge-waspada', 'BAHAYA' => 'badge-bahaya', 'PERLU_KOREKSI' => 'badge-koreksi',
          'BELUM_DIPERIKSA' => 'badge-gray', 'SUDAH_DIPERIKSA' => 'badge-aman', 'TERLAMBAT' => 'badge-waspada', 'TERLEWAT' => 'badge-bahaya'];
    $label = str_replace('_', ' ', (string)$s);
    return $s === null ? '<span class="muted">-</span>' : '<span class="badge ' . e($m[$s] ?? 'badge-gray') . '">' . e($label) . '</span>';
}

function opts_devices(bool $activeOnly = false): array
{
    return array_column(Database::fetchAll("SELECT id, CONCAT(code, ' — ', name) AS label FROM temp_devices" . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY code'), 'label', 'id');
}

function temp_val($v, string $unit): string
{
    return $v === null ? '<span class="muted">?</span>' : e(rtrim(rtrim(number_format((float)$v, 2, ',', '.'), '0'), ',')) . ' ' . e($unit);
}

// ---------------------------------------------------------------------------------------------------------------------
// Pemilih periode & strip tanggal (1..akhir bulan) untuk halaman suhu harian, laporan harian, dan riwayat bulanan.
// ---------------------------------------------------------------------------------------------------------------------

/**
 * Baca tahun/bulan/tanggal dari query string.
 * - ?date=YYYY-MM-DD  : tanggal dipilih; tahun & bulan mengikuti tanggal itu.
 * - ?date=all         : seluruh bulan.
 * - tanpa date        : hari ini bila bulan/tahun yang dipilih = bulan berjalan, selain itu seluruh bulan.
 * @return array{0:int,1:int,2:string} [tahun, bulan, tanggal 'Y-m-d' atau '' (= seluruh bulan)]
 */
function temp_resolve_period(): array
{
    $reqDay = input_str('date', 10, 'get');
    $year = (int)($_GET['year'] ?? 0);
    $month = (int)($_GET['month'] ?? 0);
    $day = '';
    $picked = $reqDay === 'all' ? '' : valid_date($reqDay);
    if ($picked !== '') {
        $day = $picked;
        $year = (int)substr($picked, 0, 4);
        $month = (int)substr($picked, 5, 2);
    }
    if ($year < 2000 || $year > 2100) { $year = (int)date('Y'); }
    if ($month < 1 || $month > 12) { $month = (int)date('n'); }
    if ($reqDay === '' && $year === (int)date('Y') && $month === (int)date('n')) {
        $day = date('Y-m-d');
    }
    return [$year, $month, $day];
}

function temp_month_options(): array
{
    $o = [];
    for ($i = 1; $i <= 12; $i++) { $o[$i] = month_name($i); }
    return $o;
}

function temp_year_options(): array
{
    $y = range((int)date('Y'), max(2020, (int)date('Y') - 5));
    return array_combine($y, $y);
}

/**
 * Strip tombol tanggal 1..akhir bulan. Tanggal setelah hari ini dinonaktifkan.
 * @param array<string,array{n:int,sev:int}> $marks 'Y-m-d' => jumlah pengukuran & tingkat terburuk (3 BAHAYA, 2 WASPADA, 1 PERLU_KOREKSI, 0 aman)
 * @param string $page nama parameter query tambahan yang harus direset saat pindah tanggal
 */
function temp_day_strip(int $year, int $month, string $selected, array $marks = [], bool $withAll = true, string $legend = 'temp'): string
{
    $n = (int)date('t', mktime(0, 0, 0, $month, 1, $year));
    $today = date('Y-m-d');
    $dow = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
    $sevClass = [3 => 'sev-bahaya', 2 => 'sev-waspada', 1 => 'sev-koreksi', 0 => 'sev-aman'];
    $out = '<nav class="stock-day-strip temp-day-strip" aria-label="Pilih tanggal">';
    for ($d = 1; $d <= $n; $d++) {
        $v = sprintf('%04d-%02d-%02d', $year, $month, $d);
        $q = $_GET;
        unset($q['page']);
        $q['date'] = $v; $q['year'] = $year; $q['month'] = $month;
        $m = $marks[$v] ?? null;
        $cls = 'stock-day-tab' . ($selected === $v ? ' active' : '') . ($v > $today ? ' future' : '') . ($v === $today ? ' is-today' : '');
        $unit = $legend === 'temp' ? 'pengukuran' : 'baris stok';
        $title = fmt_date($v) . ($m ? ' — ' . $m['n'] . ' ' . $unit : ($v <= $today ? ' — belum ada data' : ''));
        $out .= '<a class="' . $cls . '" href="' . e(self_path() . '?' . http_build_query($q)) . '" title="' . e($title) . '"' . ($v > $today ? ' aria-disabled="true" tabindex="-1"' : '') . '>'
              . '<b>' . $d . '</b><small>' . $dow[(int)date('w', strtotime($v))] . '</small>'
              . ($m ? '<i class="day-dot ' . $sevClass[$m['sev']] . '"></i>' : '') . '</a>';
    }
    if ($withAll) {
        $q = $_GET;
        unset($q['page']);
        $q['date'] = 'all'; $q['year'] = $year; $q['month'] = $month;
        $out .= '<a class="stock-day-tab all-days' . ($selected === '' ? ' active' : '') . '" href="' . e(self_path() . '?' . http_build_query($q)) . '"><b>Semua</b><small>' . e(month_name($month, true)) . '</small></a>';
    }
    if ($legend === 'stock') {
        return $out . '</nav><p class="day-legend no-print"><i class="day-dot sev-aman"></i> ada pergerakan stok pada tanggal itu &middot; tanpa titik = tidak ada pergerakan</p>';
    }
    return $out . '</nav><p class="day-legend no-print"><i class="day-dot sev-aman"></i> aman <i class="day-dot sev-waspada"></i> waspada <i class="day-dot sev-bahaya"></i> bahaya <i class="day-dot sev-koreksi"></i> perlu koreksi &middot; tanpa titik = belum ada pengukuran</p>';
}

/** Ekspresi SQL tingkat terburuk satu pembacaan: 3 BAHAYA, 2 WASPADA, 1 PERLU_KOREKSI, 0 aman. */
function temp_sev_sql(string $alias = 'r'): string
{
    return "(CASE WHEN {$alias}.temp_status = 'BAHAYA' OR {$alias}.humidity_status = 'BAHAYA' THEN 3
                  WHEN {$alias}.temp_status = 'WASPADA' OR {$alias}.humidity_status = 'WASPADA' THEN 2
                  WHEN {$alias}.temp_status = 'PERLU_KOREKSI' OR {$alias}.humidity_status = 'PERLU_KOREKSI' THEN 1 ELSE 0 END)";
}

function temp_sev_label(int $sev): string
{
    return [3 => 'BAHAYA', 2 => 'WASPADA', 1 => 'PERLU_KOREKSI', 0 => 'AMAN'][$sev] ?? 'AMAN';
}

/** Angka desimal dari DB untuk tampilan (koma Indonesia, 1-2 desimal). */
function temp_num($v, int $dec = 1): string
{
    return $v === null || $v === '' ? '-' : number_format((float)$v, $dec, ',', '.');
}
