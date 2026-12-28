<?php
declare(strict_types=1);
/**
 * Preflight migrasi read-only. Tidak menjalankan ALTER/UPDATE/INSERT.
 * Jalankan: C:\\xampp\\php\\php.exe scripts\\migration_preflight.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
foreach (['pdo_mysql', 'json'] as $ext) {
    if (!extension_loaded($ext)) { fwrite(STDERR, "[GAGAL] Ekstensi PHP wajib aktif: {$ext}\n"); exit(1); }
}
require_once dirname(__DIR__) . '/app/core/bootstrap.php';

function colExists(PDO $pdo, string $table, string $column): bool {
    $s = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
    $s->execute([$table, $column]); return (int)$s->fetchColumn() > 0;
}
function indexExists(PDO $pdo, string $table, string $index): bool {
    $s = $pdo->prepare('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?');
    $s->execute([$table, $index]); return (int)$s->fetchColumn() > 0;
}
function constraintExists(PDO $pdo, string $table, string $constraint): bool {
    $s = $pdo->prepare('SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = ? AND constraint_name = ?');
    $s->execute([$table, $constraint]); return (int)$s->fetchColumn() > 0;
}

try {
    $pdo = Database::pdo();
    $db = (string)Database::fetchValue('SELECT DATABASE()');
    echo "Database aktif: {$db}\nMode: read-only (tidak mengubah data/skema)\n\n";
    $migrations = [
        ['version'=>'2026.10.18.001','file'=>'002_adjustments_actor.sql','parts'=>[
            colExists($pdo,'stock_adjustments','api_user_id'), colExists($pdo,'stock_adjustments','admin_id'),
            (bool)Database::fetchValue("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='stock_units' AND column_name='source_type' AND column_type LIKE '%ADJUSTMENT%'")]],
        ['version'=>'2026.10.19.001','file'=>'003_schedule_assigned_at.sql','parts'=>[colExists($pdo,'temp_schedule_devices','assigned_at')]],
        ['version'=>'2026.10.26.001','file'=>'004_stock_unit_qr.sql','parts'=>[
            colExists($pdo,'stock_units','qr_code'), colExists($pdo,'stock_units','production_line'),
            colExists($pdo,'stock_units','production_shift'), colExists($pdo,'stock_units','formation_code'),
            colExists($pdo,'stock_units','batch_no'), colExists($pdo,'stock_units','production_date'),
            colExists($pdo,'stock_units','coding_start'), colExists($pdo,'stock_units','coding_end'),
            indexExists($pdo,'stock_units','uq_stock_units_qr')]],
        ['version'=>'2026.10.26.002','file'=>'005_material_max_stock.sql','parts'=>[
            colExists($pdo,'materials','max_stock'), constraintExists($pdo,'materials','chk_materials_max'),
            constraintExists($pdo,'materials','chk_materials_stock_range')]],
    ];
    $problems = 0;
    foreach ($migrations as $m) {
        $q = $pdo->prepare('SELECT COUNT(*) FROM schema_migrations WHERE version = ?');
        $q->execute([$m['version']]); $recorded = (int)$q->fetchColumn() === 1;
        $present = count(array_filter($m['parts'])); $total = count($m['parts']);
        if ($recorded && $present === $total) {
            echo "[ OK ] {$m['version']} {$m['file']} — tercatat dan struktur lengkap\n";
        } elseif (!$recorded && $present === 0) {
            echo "[SIAP DITINJAU] {$m['version']} {$m['file']} — belum tercatat, tidak ada perubahan target terdeteksi; cek prasyarat dan backup sebelum menjalankan\n";
        } elseif (!$recorded && $present === $total) {
            echo "[PERINGATAN] {$m['version']} {$m['file']} — struktur sudah lengkap tetapi versi belum tercatat; jangan jalankan ulang, verifikasi manual\n";
            $problems++;
        } else {
            echo "[GAGAL] {$m['version']} {$m['file']} — keadaan parsial/berbeda ({$present}/{$total} bagian); jangan jalankan migrasi otomatis\n";
            $problems++;
        }
    }
    echo "\n" . ($problems ? "Ditemukan {$problems} kondisi yang perlu ditinjau manual. Tidak ada perubahan database." : "Preflight selesai. Tidak ada perubahan database; status 'siap ditinjau' bukan perintah otomatis untuk menjalankan migrasi.") . "\n";
    exit($problems ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, '[GAGAL] Preflight tidak selesai: ' . $e->getMessage() . "\n"); exit(1);
}
