<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';
require_once APP_PATH . '/core/temp_ui.php';
require_once APP_PATH . '/core/stock_ui.php';

if (is_post()) {
    Csrf::require();
    $id = (int)($_POST['reading_id'] ?? 0);
    $in = ['request_id' => input_str('request_id', 64) ?: new_request_id(), 'reading_id' => $id, 'temperature' => input_str('temperature', 12), 'humidity' => input_str('humidity', 12), 'reason' => input_str('reason', 500)];
    try {
        $res = Idempotency::run($in['request_id'], 'admin.temp.correct', $in, 'ADMIN', (int)$ADMIN['id'], fn() => TempService::correct($id, $in, ['admin_id' => (int)$ADMIN['id']]));
        Flash::add($res['replay'] ? 'info' : 'success', $res['replay'] ? 'Koreksi ini sudah dicatat sebelumnya.' : 'Koreksi dicatat. Nilai OCR asli tetap tersimpan; status dinilai ulang.');
    } catch (Throwable $e) { foreach (stock_error_list($e) as $m) { Flash::add('error', $m); } }
    redirect(self_path());
}
$todo = Database::fetchAll("SELECT r.id, r.device_code, r.measured_at, r.ocr_temperature, r.ocr_humidity, r.final_temperature, r.final_humidity, r.temp_status, r.humidity_status, r.correction_note
    FROM temp_readings r WHERE r.temp_status = 'PERLU_KOREKSI' OR r.humidity_status = 'PERLU_KOREKSI' ORDER BY r.measured_at DESC LIMIT 100");
$hist = Database::fetchAll('SELECT c.created_at, c.old_temperature, c.old_humidity, c.new_temperature, c.new_humidity, c.reason, r.device_code, r.measured_at, r.ocr_temperature, r.ocr_humidity,
    COALESCE(a.full_name, au.full_name) AS who FROM temp_reading_corrections c JOIN temp_readings r ON r.id = c.reading_id LEFT JOIN admins a ON a.id = c.admin_id LEFT JOIN api_users au ON au.id = c.api_user_id ORDER BY c.id DESC LIMIT 100');

render_page('Data OCR & Koreksi Manual', 't-koreksi', function () use ($todo, $hist) { ?>
  <section class="card"><h2 class="card-title">Menunggu koreksi (<?= e((string)count($todo)) ?>)</h2>
        <?php if (!$todo): ?><div class="empty">Tidak ada pembacaan yang perlu dikoreksi.</div><?php else: ?>
        <div class="table-wrap"><table class="table table-input"><thead><tr><th>Waktu ukur</th><th>Alat</th><th>OCR asli</th><th>Nilai saat ini</th><th>Koreksi</th></tr></thead><tbody>
        <?php foreach ($todo as $r): ?><tr><td class="nowrap"><?= e(fmt_datetime($r['measured_at'])) ?></td><td><strong><?= e($r['device_code']) ?></strong></td>
            <td class="nowrap"><?= temp_val($r['ocr_temperature'], '°C') ?> / <?= temp_val($r['ocr_humidity'], '%') ?></td>
            <td class="nowrap"><?= temp_val($r['final_temperature'], '°C') ?> <?= temp_badge($r['temp_status']) ?><br><?= temp_val($r['final_humidity'], '%') ?> <?= temp_badge($r['humidity_status']) ?></td>
            <td><form method="post" class="inline-form" data-confirm="Simpan koreksi ini?"><?= Csrf::field() ?><input type="hidden" name="reading_id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="request_id" value="<?= e(new_request_id()) ?>">
                <input type="text" inputmode="decimal" name="temperature" placeholder="suhu °C" size="7"><input type="text" inputmode="decimal" name="humidity" placeholder="RH %" size="7">
                <input type="text" name="reason" placeholder="alasan koreksi" required minlength="3" maxlength="500" size="22"><button class="btn btn-primary btn-sm" type="submit">Koreksi</button></form></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
    <section class="card"><h2 class="card-title">Riwayat koreksi manual</h2>
        <?php if (!$hist): ?><div class="empty">Belum ada koreksi manual.</div><?php else: ?>
        <div class="table-wrap"><table class="table"><thead><tr><th>Dikoreksi</th><th>Alat / waktu ukur</th><th>OCR asli</th><th>Sebelum</th><th>Sesudah</th><th>Alasan</th><th>Oleh</th></tr></thead><tbody>
        <?php foreach ($hist as $h): ?><tr><td class="nowrap"><?= e(fmt_datetime($h['created_at'])) ?></td><td><strong><?= e($h['device_code']) ?></strong><br><small class="muted"><?= e(fmt_datetime($h['measured_at'])) ?></small></td>
            <td class="nowrap"><?= temp_val($h['ocr_temperature'], '°C') ?> / <?= temp_val($h['ocr_humidity'], '%') ?></td><td class="nowrap"><?= temp_val($h['old_temperature'], '°C') ?> / <?= temp_val($h['old_humidity'], '%') ?></td>
            <td class="nowrap"><?= temp_val($h['new_temperature'], '°C') ?> / <?= temp_val($h['new_humidity'], '%') ?></td><td><?= e($h['reason']) ?></td><td><?= e($h['who'] ?: '-') ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section><?php
});
