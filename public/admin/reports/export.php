<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';

$defs = ReportService::defs();
$key = (string)($_GET['r'] ?? '');
if (!isset($defs[$key])) {
    abort_page(404, 'Laporan tidak dikenal.');
}
$def = $defs[$key];
$f = ReportService::readFilters($_GET);
$res = ReportService::run($key, $f, null, 0);
Audit::log('REPORT_EXPORT', 'report', null, 'Ekspor CSV ' . $def['title'] . ' (' . count($res['rows']) . ' baris)');

$file = 'laporan-' . preg_replace('/[^a-z0-9_]/', '', $key) . '-' . date('Ymd-His') . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $file . '"');
header('Cache-Control: no-store');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");   // BOM UTF-8 agar nama bahan Indonesia terbaca benar di Excel
fputcsv($out, array_map(fn($c) => $c[0], array_values($def['cols'])), ';');
foreach ($res['rows'] as $r) {
    $line = [];
    foreach ($def['cols'] as $ck => $c) { $line[] = ReportService::cell($r[$ck] ?? null, $c[1], true); }
    fputcsv($out, $line, ';');
}
if ($res['total'] > ReportService::MAX_EXPORT) {
    fputcsv($out, ['(Ekspor dibatasi ' . ReportService::MAX_EXPORT . ' baris pertama dari ' . $res['total'] . '; persempit filter)'], ';');
}
fclose($out);
exit;
