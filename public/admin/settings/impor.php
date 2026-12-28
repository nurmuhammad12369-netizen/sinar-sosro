<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';
require_once APP_PATH . '/core/stock_ui.php';

/** Templat CSV. Dibuka di Excel; simpan kembali sebagai "CSV (pemisah koma/titik koma)". */
const IMPORT_TEMPLATES = [
    'bahan' => ['file' => 'templat_impor_bahan.csv', 'head' => ['kode', 'nama', 'kategori', 'satuan', 'jenis_wadah', 'kapasitas_wadah', 'min_stok', 'maks_stok', 'gudang_utama'],
                'example' => ['KARTON-600', 'Karton 600 ml', 'BAHAN_BAKU', 'PCS', 'PALLET', '1000', '5000', '20000', 'G1']],
    'saldo_awal' => ['file' => 'templat_impor_saldo_awal.csv', 'head' => ['kode_bahan', 'supplier', 'gudang', 'lokasi', 'mutu', 'jumlah', 'kapasitas_wadah', 'isi_per_wadah', 'catatan_kemasan'],
                'example' => ['KARTON-600', 'SUP1', 'G1', '', 'LAYAK', '2750', '', '1000,1000,750', '']],
];
const IMPORT_MAX_ROWS = 2000;

$tpl = (string)($_GET['template'] ?? '');
if (isset(IMPORT_TEMPLATES[$tpl])) {
    $t = IMPORT_TEMPLATES[$tpl];
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $t['file'] . '"');
    echo "\xEF\xBB\xBF" . implode(';', $t['head']) . "\r\n" . implode(';', $t['example']) . "\r\n";
    exit;
}

/** @return array{0:string[],1:array<int,array<string,string>>}|string  [header, rows] atau pesan galat */
function import_parse_csv(string $path)
{
    $raw = (string)file_get_contents($path);
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
    if (!mb_check_encoding($raw, 'UTF-8')) { $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252'); }
    $first = (string)strtok($raw, "\n");
    $delim = substr_count($first, ';') >= substr_count($first, ',') ? ';' : ',';
    $fh = fopen('php://temp', 'r+'); fwrite($fh, $raw); rewind($fh);
    $head = fgetcsv($fh, 0, $delim, '"', '');
    if (!$head) { return 'File kosong.'; }
    $head = array_map(fn($h) => strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '_', (string)$h), '_')), $head);
    $rows = []; $line = 1;
    while (($r = fgetcsv($fh, 0, $delim, '"', '')) !== false) {
        $line++;
        if (count($r) === 1 && trim((string)$r[0]) === '') { continue; }
        if (count($rows) >= IMPORT_MAX_ROWS) { return 'Maksimal ' . IMPORT_MAX_ROWS . ' baris per impor. Pecah file menjadi beberapa bagian.'; }
        $row = ['_line' => (string)$line];
        foreach ($head as $i => $h) { $row[$h] = trim((string)($r[$i] ?? '')); }
        $rows[] = $row;
    }
    fclose($fh);
    return [$head, $rows];
}

function import_lookup(string $sql, array $p = []): ?int
{
    $v = Database::fetchValue($sql, $p);
    return $v === null || $v === false ? null : (int)$v;
}

/** Validasi baris bahan. @return array{0:array,1:string[]} [baris siap simpan, galat] */
function import_check_bahan(array $rows): array
{
    $ok = []; $err = []; $seen = [];
    foreach ($rows as $r) {
        $n = 'Baris ' . $r['_line'] . ': '; $e0 = count($err);
        $code = strtoupper($r['kode'] ?? '');
        if ($code === '' || mb_strlen($code) > 40 || !preg_match('/^[A-Z0-9][A-Z0-9_\-]*$/', $code)) { $err[] = $n . 'kode bahan wajib; hanya huruf, angka, "-" dan "_".'; }
        elseif (isset($seen[$code])) { $err[] = $n . 'kode ' . $code . ' dobel di dalam file.'; }
        elseif (Database::fetchValue('SELECT id FROM materials WHERE code = ?', [$code])) { $err[] = $n . 'kode ' . $code . ' sudah ada di Master Bahan.'; }
        $seen[$code] = true;
        $name = $r['nama'] ?? '';
        if ($name === '' || mb_strlen($name) > 150) { $err[] = $n . 'nama bahan wajib (maks. 150 karakter).'; }
        $cat = import_lookup('SELECT id FROM material_categories WHERE UPPER(code) = UPPER(?) OR UPPER(name) = UPPER(?) LIMIT 1', [$r['kategori'] ?? '', $r['kategori'] ?? '']);
        if ($cat === null) { $err[] = $n . 'kategori "' . ($r['kategori'] ?? '') . '" tidak dikenal (pakai kode atau nama kategori di sistem).'; }
        $unit = Database::fetchOne('SELECT id, code, decimals FROM units WHERE UPPER(code) = UPPER(?)', [$r['satuan'] ?? '']);
        if (!$unit) { $err[] = $n . 'satuan "' . ($r['satuan'] ?? '') . '" tidak dikenal.'; }
        $ct = null;
        if (($r['jenis_wadah'] ?? '') !== '') {
            $ct = import_lookup('SELECT id FROM container_types WHERE UPPER(code) = UPPER(?)', [$r['jenis_wadah']]);
            if ($ct === null) { $err[] = $n . 'jenis wadah "' . $r['jenis_wadah'] . '" tidak dikenal.'; }
        }
        $wh = null;
        if (($r['gudang_utama'] ?? '') !== '') {
            $wh = import_lookup('SELECT id FROM warehouses WHERE UPPER(code) = UPPER(?)', [$r['gudang_utama']]);
            if ($wh === null) { $err[] = $n . 'gudang utama "' . $r['gudang_utama'] . '" tidak dikenal.'; }
        }
        $dec = (int)($unit['decimals'] ?? 0); $num = [];
        foreach (['kapasitas_wadah' => 'kapasitas wadah', 'min_stok' => 'min. stok', 'maks_stok' => 'maks. stok'] as $k => $lbl) {
            $v = $r[$k] ?? '';
            if ($v === '') { $num[$k] = null; continue; }
            $d = parse_decimal($v);
            if ($d === null || (float)$d < 0) { $err[] = $n . $lbl . ' bukan angka valid.'; $num[$k] = null; continue; }
            if (decimals_of($d) > $dec) { $err[] = $n . $lbl . ': satuan ' . ($unit['code'] ?? '') . ' hanya mengizinkan ' . $dec . ' angka di belakang koma.'; }
            $num[$k] = $d;
        }
        if ($num['kapasitas_wadah'] !== null && (float)$num['kapasitas_wadah'] <= 0) { $err[] = $n . 'kapasitas wadah harus lebih besar dari 0.'; }
        if ($num['min_stok'] !== null && $num['maks_stok'] !== null && (float)$num['maks_stok'] < (float)$num['min_stok']) { $err[] = $n . 'maks. stok lebih kecil dari min. stok.'; }
        if (count($err) === $e0) {
            $ok[] = ['code' => $code, 'name' => $name, 'category_id' => $cat, 'warehouse_id' => $wh, 'unit_id' => (int)$unit['id'], 'ctype' => $ct,
                     'cap' => $num['kapasitas_wadah'], 'min' => $num['min_stok'], 'max' => $num['maks_stok']];
        }
    }
    return [$ok, $err];
}

/** Validasi baris saldo awal (ID diselesaikan dari kode). */
function import_check_opening(array $rows): array
{
    $ok = []; $err = [];
    foreach ($rows as $r) {
        $n = 'Baris ' . $r['_line'] . ': '; $e0 = count($err);
        $mid = import_lookup('SELECT id FROM materials WHERE UPPER(code) = UPPER(?)', [$r['kode_bahan'] ?? '']);
        if ($mid === null) { $err[] = $n . 'kode bahan "' . ($r['kode_bahan'] ?? '') . '" tidak ada di Master Bahan.'; }
        $sup = null;
        if (($r['supplier'] ?? '') !== '') {
            $sup = import_lookup('SELECT id FROM suppliers WHERE UPPER(code) = UPPER(?) OR UPPER(name) = UPPER(?) LIMIT 1', [$r['supplier'], $r['supplier']]);
            if ($sup === null) { $err[] = $n . 'supplier "' . $r['supplier'] . '" tidak dikenal (pakai kode atau nama persis).'; }
        }
        $wh = import_lookup('SELECT id FROM warehouses WHERE UPPER(code) = UPPER(?)', [$r['gudang'] ?? '']);
        if ($wh === null) { $err[] = $n . 'gudang "' . ($r['gudang'] ?? '') . '" tidak dikenal.'; }
        $loc = null;
        if (($r['lokasi'] ?? '') !== '' && $wh !== null) {
            $loc = import_lookup('SELECT id FROM locations WHERE warehouse_id = ? AND UPPER(code) = UPPER(?)', [$wh, $r['lokasi']]);
            if ($loc === null) { $err[] = $n . 'lokasi "' . $r['lokasi'] . '" tidak ada di gudang ' . $r['gudang'] . '.'; }
        }
        $q = strtoupper($r['mutu'] ?? '') ?: 'LAYAK';
        if (!in_array($q, ['LAYAK', 'RUSAK'], true)) { $err[] = $n . 'mutu harus LAYAK atau RUSAK.'; }
        $qty = parse_decimal($r['jumlah'] ?? '');
        if ($qty === null || (float)$qty <= 0) { $err[] = $n . 'jumlah harus angka lebih besar dari 0.'; }
        $cap = ($r['kapasitas_wadah'] ?? '') === '' ? null : parse_decimal($r['kapasitas_wadah']);
        if (($r['kapasitas_wadah'] ?? '') !== '' && $cap === null) { $err[] = $n . 'kapasitas wadah bukan angka valid.'; }
        if (count($err) === $e0) {
            $ok[] = ['material_id' => $mid, 'supplier_id' => $sup, 'warehouse_id' => $wh, 'location_id' => $loc, 'quality' => $q, 'qty' => $qty,
                     'container_capacity' => $cap, 'container_manual' => ($r['isi_per_wadah'] ?? '') ?: null, 'packaging_note' => ($r['catatan_kemasan'] ?? '') ?: null, '_line' => $r['_line']];
        }
    }
    return [$ok, $err];
}

$type = in_array($_POST['type'] ?? '', ['bahan', 'saldo_awal'], true) ? (string)$_POST['type'] : 'bahan';
$errors = []; $summary = null; $staged = $_SESSION['import_stage'] ?? null;
if (is_post()) {
    Csrf::require();
    $act = (string)($_POST['action'] ?? '');
    if ($act === 'check') {
        unset($_SESSION['import_stage']);
        $f = $_FILES['csv'] ?? null;
        if (!$f || ($f['error'] ?? 4) !== UPLOAD_ERR_OK) { $errors[] = 'Pilih berkas CSV terlebih dahulu.'; }
        elseif ((int)$f['size'] > 1048576) { $errors[] = 'Ukuran berkas maksimal 1 MB.'; }
        elseif (strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION)) !== 'csv') { $errors[] = 'Berkas harus berekstensi .csv (di Excel: Simpan Sebagai → CSV).'; }
        else {
            $p = import_parse_csv((string)$f['tmp_name']);
            if (is_string($p)) { $errors[] = $p; }
            else {
                [$head, $rows] = $p;
                $need = array_slice(IMPORT_TEMPLATES[$type]['head'], 0, $type === 'bahan' ? 4 : 3);
                $missing = array_diff($need, $head);
                if ($missing) { $errors[] = 'Kolom wajib tidak ditemukan: ' . implode(', ', $missing) . '. Gunakan templat yang disediakan.'; }
                elseif (!$rows) { $errors[] = 'Tidak ada baris data di berkas.'; }
                else {
                    $eff = valid_date(input_str('effective_date', 10)) ?: date('Y-m-d');
                    if ($type === 'bahan') { [$ok, $errors] = import_check_bahan($rows); }
                    else {
                        [$ok, $errors] = import_check_opening($rows);
                        if (!$errors) {   // pratinjau sungguhan (rollback) per kelompok 200 baris
                            foreach (array_chunk($ok, 200) as $ci => $chunk) {
                                try {
                                    StockService::dryRun(fn() => StockService::postOpening(['request_id' => new_request_id(), 'effective_date' => $eff, 'notes' => 'Impor CSV (pratinjau)', 'items' => $chunk], ['admin_id' => (int)$ADMIN['id']]));
                                } catch (Throwable $e) {
                                    foreach (stock_error_list($e) as $m) { $errors[] = 'Kelompok ' . ($ci + 1) . ' (baris file ' . $chunk[0]['_line'] . '–' . end($chunk)['_line'] . '): ' . $m . ' [nomor "Baris n" = urutan di kelompok ini]'; }
                                }
                            }
                        }
                    }
                    if (!$errors) { $_SESSION['import_stage'] = ['type' => $type, 'rows' => $ok, 'eff' => $eff, 'name' => (string)$f['name']]; $staged = $_SESSION['import_stage']; $summary = count($ok); }
                }
            }
        }
    } elseif ($act === 'commit' && is_array($staged) && hash_equals((string)($staged['type'] ?? ''), (string)($_POST['type'] ?? ''))) {
        try {
            if ($staged['type'] === 'bahan') {
                Database::transaction(function () use ($staged) {
                    foreach ($staged['rows'] as $r) {
                        $id = Database::insert('INSERT INTO materials (code, name, category_id, primary_warehouse_id, unit_id, container_type_id, container_capacity, min_stock, max_stock, qr_code, is_active)
                            VALUES (?,?,?,?,?,?,?,?,?,?,1)', [$r['code'], $r['name'], $r['category_id'], $r['warehouse_id'], $r['unit_id'], $r['ctype'], $r['cap'], $r['min'], $r['max'], 'MAT-' . $r['code']]);
                        Audit::log('MASTER_CREATE', 'materials', (int)$id, 'Impor CSV: bahan ' . $r['code']);
                    }
                });
                Flash::add('success', count($staged['rows']) . ' bahan berhasil diimpor.');
            } else {
                $docs = [];
                foreach (array_chunk($staged['rows'], 200) as $chunk) {
                    $res = StockService::postOpening(['request_id' => new_request_id(), 'effective_date' => $staged['eff'], 'notes' => 'Impor CSV: ' . $staged['name'], 'items' => $chunk], ['admin_id' => (int)$ADMIN['id']]);
                    $docs[] = $res['doc_no'];
                }
                Flash::add('success', count($staged['rows']) . ' baris saldo awal berhasil diposting: ' . implode(', ', $docs) . '.');
            }
            unset($_SESSION['import_stage']);
            redirect(self_path());
        } catch (Throwable $e) { $errors = stock_error_list($e); }
    } elseif ($act === 'cancel') { unset($_SESSION['import_stage']); redirect(self_path()); }
}
$staged = $_SESSION['import_stage'] ?? null;

render_page('Impor Data (CSV)', 'impor', function () use ($errors, $staged, $type) { ?>
    <div class="alert alert-info">Impor dari <strong>CSV</strong> (di Excel: <em>Simpan Sebagai → CSV</em>). Semua baris diperiksa lebih dulu; bila ada satu saja yang salah, <strong>tidak ada yang disimpan</strong>.
        Saldo awal diperiksa dengan pratinjau sungguhan (dibatalkan otomatis) sebelum diposting.</div>
    <?php if ($errors): ?><div class="alert alert-error"><strong>Perlu diperbaiki (<?= count($errors) ?>):</strong><ul><?php foreach (array_slice($errors, 0, 60) as $m): ?><li><?= e($m) ?></li><?php endforeach; ?></ul><?php if (count($errors) > 60): ?><p>…dan <?= count($errors) - 60 ?> lainnya.</p><?php endif; ?></div><?php endif; ?>
    <?php if ($staged): ?>
    <section class="card"><h2 class="card-title">Siap diimpor</h2>
        <p><strong><?= count($staged['rows']) ?></strong> baris <?= $staged['type'] === 'bahan' ? 'Master Bahan' : 'Saldo Awal (tanggal efektif ' . e(fmt_date($staged['eff'])) . ')' ?> dari berkas <code><?= e($staged['name']) ?></code> lolos pemeriksaan.</p>
        <form method="post" class="inline"><?= Csrf::field() ?><input type="hidden" name="type" value="<?= e($staged['type']) ?>"><button class="btn btn-primary" name="action" value="commit" type="submit">Simpan / Posting sekarang</button>
            <button class="btn btn-ghost" name="action" value="cancel" type="submit">Batal</button></form></section>
    <?php endif; ?>
    <section class="card"><h2 class="card-title">Periksa berkas CSV</h2>
        <form method="post" enctype="multipart/form-data" class="filters filters-wide"><?= Csrf::field() ?>
            <label class="field"><span>Jenis data</span><?= html_select('type', ['bahan' => 'Master Bahan', 'saldo_awal' => 'Saldo Awal (stok pembuka)'], $type) ?></label>
            <label class="field"><span>Tanggal efektif (khusus saldo awal)</span><input type="date" name="effective_date" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>"></label>
            <label class="field"><span>Berkas CSV (maks. 1 MB, <?= IMPORT_MAX_ROWS ?> baris)</span><input type="file" name="csv" accept=".csv,text/csv" required></label>
            <div class="filters-actions"><button class="btn btn-primary" name="action" value="check" type="submit">Periksa berkas</button></div></form>
        <p class="hint">Unduh templat: <a href="?template=bahan">Master Bahan</a> · <a href="?template=saldo_awal">Saldo Awal</a>. Kolom <code>isi_per_wadah</code> berisi daftar isi tiap wadah dipisah koma, mis. <code>1000,1000,750</code> (jumlahnya harus sama dengan kolom jumlah);
            kosongkan bila mengikuti kapasitas standar bahan. Supplier, gudang, lokasi, kategori, satuan, dan jenis wadah ditulis dengan kodenya.</p></section>
<?php });
