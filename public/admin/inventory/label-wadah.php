<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';

$ids = [];
foreach (explode(',', (string)($_GET['ids'] ?? '')) as $v) { $id = (int)$v; if ($id > 0) $ids[$id] = $id; }
$ids = array_slice(array_values($ids), 0, 500);
if (!$ids) { Flash::add('error', 'Pilih unit wadah yang akan dicetak.'); redirect('admin/inventory/penerimaan.php'); }
$in = implode(',', array_fill(0, count($ids), '?'));
$rows = Database::fetchAll("SELECT su.*, m.code AS material_code, m.name AS material_name, un.code AS unit_code,
        ct.name AS container_name, ct.code AS container_code, s.name AS supplier_name,
        w.code AS warehouse_code, l.code AS location_code, r.receipt_no, r.do_no, r.sj_no, r.received_at
    FROM stock_units su JOIN materials m ON m.id=su.material_id JOIN units un ON un.id=m.unit_id
    JOIN container_types ct ON ct.id=su.container_type_id JOIN stock_balances b ON b.id=su.balance_id
    LEFT JOIN suppliers s ON s.id=b.supplier_id JOIN warehouses w ON w.id=b.warehouse_id
    LEFT JOIN locations l ON l.id=b.location_id
    LEFT JOIN receipts r ON su.source_type='RECEIPT' AND r.id=su.source_id
    WHERE su.id IN ($in) ORDER BY su.id", $ids);
render_page('Label QR Unit Wadah', 'penerimaan', function () use ($rows) { ?>
<div class="toolbar no-print label-toolbar">
  <button class="btn btn-primary" type="button" data-print>Cetak <?= count($rows) ?> label</button>
  <a class="btn btn-ghost" href="<?= e(url('admin/inventory/penerimaan.php')) ?>">Kembali</a>
  <label>Ukuran label
    <select id="labelSize">
      <option value="100x60">100 × 60 mm</option>
      <option value="90x55">90 × 55 mm</option>
      <option value="80x50">80 × 50 mm</option>
      <option value="70x40">70 × 40 mm</option>
    </select></label>
  <label>Kertas
    <select id="labelPaper">
      <option value="A4">A4 — banyak label per halaman</option>
      <option value="A4L">A4 mendatar — banyak label per halaman</option>
      <option value="A3">A3 — banyak label per halaman</option>
      <option value="A3L">A3 mendatar — banyak label per halaman</option>
      <option value="A5">A5 — banyak label per halaman</option>
      <option value="A5L">A5 mendatar — banyak label per halaman</option>
      <option value="F4">F4 / Folio — banyak label per halaman</option>
      <option value="Letter">Letter — banyak label per halaman</option>
      <option value="Legal">Legal — banyak label per halaman</option>
      <option value="roll">Printer label — 1 label per halaman</option>
    </select></label>
  <span class="hint" id="labelFit"></span>
</div>
<?php if (!$rows): ?><div class="empty">Unit wadah tidak ditemukan.</div><?php else: ?>
<section class="unit-label-sheet" id="labelSheet">
<?php foreach ($rows as $r): ?>
<article class="unit-label">
  <div class="ul-head"><img class="ul-logo" src="<?= e(asset('img/sosro-logo-bulat.png')) ?>" alt="Logo Sosro"><strong>PT. SINAR SOSRO GUNUNG SLAMAT</strong><span><?= e($r['container_name']) ?></span></div>
  <div class="ul-body"><div class="ul-qr" data-qr="<?= e($r['qr_code']) ?>"></div><div class="ul-fields">
    <div><b>Kode Bahan</b><strong><?= e($r['material_code']) ?></strong></div>
    <div><b>Keterangan</b><span><?= e($r['material_name']) ?></span></div>
    <div><b>ID Wadah</b><strong><?= e($r['qr_code']) ?></strong></div>
    <div><b>Nomor Pallet</b><span><?= e($r['label'] ?: '-') ?></span></div>
    <div><b>Isi Aktual</b><span><?= e(fmt_number($r['qty_remaining'])) ?> <?= e($r['unit_code']) ?></span></div>
    <div><b>Supplier/PT</b><span><?= e($r['supplier_name'] ?: 'Tidak diketahui') ?></span></div>
    <div><b>Gudang / Lokasi</b><span><?= e($r['warehouse_code'] . ' / ' . ($r['location_code'] ?: '-')) ?></span></div>
    <div><b>Batch</b><span><?= e($r['batch_no'] ?: '-') ?></span></div>
  </div></div>
  <div class="ul-foot"><span>Status: <?= e($r['status']) ?></span><span>Scan QR untuk lookup unit wadah</span></div>
</article>
<?php endforeach; ?></section><?php endif; ?>
<style id="labelPrintRule">@page{size:A4 portrait;margin:8mm}</style>
<style>
/* Ukuran label dikendalikan variabel --lw/--lh; semua isi memakai satuan em agar ikut skala. */
.unit-label-sheet{--lw:100mm;--lh:60mm;display:flex;flex-wrap:wrap;gap:3mm;align-items:flex-start}
.unit-label{box-sizing:border-box;width:var(--lw);height:var(--lh);font-size:calc(var(--lw) * 0.03);background:#fff;color:#000;border:1px solid #000;padding:.7em;font-family:Arial,Helvetica,sans-serif;overflow:hidden;break-inside:avoid;page-break-inside:avoid;display:flex;flex-direction:column;justify-content:space-between}
.ul-head{display:flex;align-items:center;gap:.6em;border-bottom:1px solid #000;padding-bottom:.4em;font-size:.92em;line-height:1.15}
.ul-head strong{flex:1;font-size:.95em}.ul-head span{font-weight:700;border:1px solid #000;border-radius:.3em;padding:0 .5em;white-space:nowrap}
.ul-logo{width:2.6em;height:2.6em;object-fit:contain;flex:none}
.ul-body{display:grid;grid-template-columns:8.8em 1fr;gap:.8em;padding:.5em 0;flex:1;min-height:0}
.ul-qr{width:8.8em;height:8.8em;align-self:start}.ul-qr svg{width:100%;height:100%;display:block}
.ul-fields{display:grid;gap:.18em;font-size:.74em;align-content:start;min-width:0}
.ul-fields>div{display:grid;grid-template-columns:7.2em 1fr;gap:.4em;border-bottom:1px dotted #777;padding-bottom:.12em;line-height:1.2}
.ul-fields b{font-weight:600}.ul-fields strong{overflow-wrap:anywhere}.ul-fields span{overflow-wrap:anywhere}
.ul-foot{border-top:1px solid #000;padding-top:.3em;display:flex;justify-content:space-between;gap:.5em;font-size:.62em}
.label-toolbar{display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:14px}
.label-toolbar label{display:flex;gap:6px;align-items:center;font-weight:600;font-size:.88rem}
.label-toolbar select{width:auto}
@media print{
  body{background:#fff!important}
  .no-print,.label-toolbar,header,nav,aside,.sidebar,.topbar,.page-header,.footer,.flash,.alert{display:none!important}
  .app,.main,.content,.layout{display:block!important;margin:0!important;padding:0!important;background:#fff!important;box-shadow:none!important}
  .unit-label-sheet{gap:3mm}
  .unit-label{border:.25mm solid #000;-webkit-print-color-adjust:exact;print-color-adjust:exact}
  .unit-label-sheet.mode-roll{display:block}
  .unit-label-sheet.mode-roll .unit-label{page-break-after:always;break-after:page}
  .unit-label-sheet.mode-roll .unit-label:last-child{page-break-after:auto;break-after:auto}
}
</style>
<?php }, ['vendor/qrcode/qrcode.js', 'js/qr-label.js']);
