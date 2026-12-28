<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';

/** Id alat yang dipilih: dari POST (saat form dikirim ulang) atau dari database. */
function jadwal_selected_ids(?int $id, bool $posted): array
{
    if ($posted) {
        $raw = $_POST['device_ids'] ?? [];
        return is_array($raw) ? array_values(array_unique(array_map('intval', $raw))) : [];
    }
    if ($id === null) {
        return [];
    }
    return array_map('intval', array_column(Database::fetchAll('SELECT device_id FROM temp_schedule_devices WHERE schedule_id = ?', [$id]), 'device_id'));
}

$int = fn(string $n, string $l, int $min, int $max, int $def, string $hint = '') =>
    ['name' => $n, 'label' => $l, 'type' => 'number', 'required' => true, 'decimals' => 0, 'min' => $min, 'max' => $max, 'default' => $def, 'hint' => $hint];

(new MasterCrud([
    'table' => 'temp_schedules', 'title' => 'Jadwal Monitoring Suhu', 'menu' => 'm-jadwal', 'label' => 'Jadwal',
    'select' => 't.*, (SELECT COUNT(*) FROM temp_schedule_devices sd WHERE sd.schedule_id = t.id) AS device_count',
    'search' => ['t.name'], 'order' => 't.schedule_time ASC',
    'intro' => '<div class="alert alert-info"><strong>Cara kerja:</strong> pemeriksaan dapat diterima mulai <em>N menit sebelum</em> jam jadwal (bila diaktifkan).
        Lewat batas "terlambat" tanpa pemeriksaan, status menjadi TERLAMBAT (masih bisa dipenuhi). Lewat batas "terlewat", status menjadi TERLEWAT dan jadwal ditutup.
        Riwayat keterlambatan tidak terhapus oleh pemeriksaan susulan. Alat yang dipilih adalah alat yang <strong>wajib</strong> diperiksa pada jadwal tersebut.</div>',
    'fields' => [
        ['name' => 'name', 'label' => 'Nama jadwal', 'required' => true, 'max' => 60],
        ['name' => 'schedule_time', 'label' => 'Jam pemeriksaan', 'type' => 'time', 'required' => true, 'unique' => true],
        ['name' => 'early_enabled', 'label' => 'Terima pemeriksaan sebelum jam jadwal', 'type' => 'bool', 'default' => 1],
        $int('early_minutes', 'Toleransi sebelum jadwal (menit)', 0, 120, 10),
        $int('grace_minutes', 'Dianggap TERLAMBAT setelah (menit dari jam jadwal)', 0, 240, 15),
        $int('missed_after_minutes', 'Dianggap TERLEWAT setelah (menit dari jam jadwal)', 1, 480, 60),
        ['name' => 'is_active', 'label' => 'Aktif', 'type' => 'bool', 'default' => 1],
    ],
    'columns' => [
        ['key' => 'name', 'label' => 'Jadwal', 'sort' => 't.name'],
        ['key' => 'schedule_time', 'label' => 'Jam', 'type' => 'time', 'sort' => 't.schedule_time'],
        ['key' => 'early_minutes', 'label' => 'Sebelum', 'html' => fn($r) => (int)$r['early_enabled'] === 1 ? e($r['early_minutes'] . ' mnt') : '<span class="muted">tidak diterima</span>'],
        ['key' => 'grace_minutes', 'label' => 'Terlambat setelah', 'html' => fn($r) => e($r['grace_minutes'] . ' mnt')],
        ['key' => 'missed_after_minutes', 'label' => 'Terlewat setelah', 'html' => fn($r) => e($r['missed_after_minutes'] . ' mnt')],
        ['key' => 'device_count', 'label' => 'Alat wajib', 'sort' => 'device_count'],
    ],
    'hooks' => [
        'validate' => function (array $d, ?int $id, array &$errors): void {
            if ((int)$d['grace_minutes'] > (int)$d['missed_after_minutes']) {
                $errors[] = 'Batas TERLAMBAT tidak boleh lebih besar dari batas TERLEWAT.';
            }
        },
        'extra_form' => function (?int $id, array $vals, bool $posted): string {
            $selected = jadwal_selected_ids($id, $posted);
            $devices = Database::fetchAll('SELECT d.id, d.code, d.name, w.code AS wh FROM temp_devices d JOIN warehouses w ON w.id = d.warehouse_id WHERE d.is_active = 1 ORDER BY w.code, d.code');
            ob_start();
            ?>
            <div class="section-label">Alat yang wajib diperiksa pada jadwal ini</div>
            <?php if (!$devices): ?>
                <div class="alert alert-warning">Belum ada alat suhu aktif. Tambahkan di Master Alat Suhu, lalu pilih di sini.</div>
            <?php else: ?>
                <div class="checklist">
                <?php foreach ($devices as $dv): ?>
                    <label><input type="checkbox" name="device_ids[]" value="<?= (int)$dv['id'] ?>"<?= in_array((int)$dv['id'], $selected, true) ? ' checked' : '' ?>>
                        <span><strong><?= e($dv['code']) ?></strong><br><small class="muted"><?= e($dv['name']) ?> · <?= e($dv['wh']) ?></small></span></label>
                <?php endforeach; ?>
                </div>
            <?php endif;
            return (string)ob_get_clean();
        },
        'after_save' => function (int $id, array $d, bool $isNew): void {
            $old = jadwal_selected_ids($id, false);
            $want = jadwal_selected_ids($id, true);
            if ($want) {
                $in = implode(',', array_fill(0, count($want), '?'));
                $want = array_map('intval', array_column(Database::fetchAll("SELECT id FROM temp_devices WHERE is_active = 1 AND id IN ($in)", $want), 'id'));
            }
            // Selisih saja: alat yang tetap dipilih mempertahankan assigned_at (cegah slot TERLEWAT retroaktif).
            foreach (array_diff($old, $want) as $dev) {
                Database::execute('DELETE FROM temp_schedule_devices WHERE schedule_id = ? AND device_id = ?', [$id, $dev]);
            }
            foreach (array_diff($want, $old) as $dev) {
                Database::execute('INSERT INTO temp_schedule_devices (schedule_id, device_id) VALUES (?, ?)', [$id, $dev]);
            }
            sort($old);
            sort($want);
            if ($old !== $want) {
                Audit::log('MASTER_UPDATE', 'temp_schedule_devices', $id, 'Alat wajib pada jadwal diubah', ['device_ids' => $old], ['device_ids' => $want]);
            }
        },
    ],
]))->handle();
