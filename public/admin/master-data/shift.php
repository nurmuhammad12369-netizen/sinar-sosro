<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';

$today = date('Y-m-d');
$hm = fn($t) => substr((string)$t, 0, 5);

// Baris terbaru tiap shift (effective_to NULL) — bisa berupa perubahan terjadwal di masa depan.
$latest = [];
foreach (Database::fetchAll('SELECT * FROM shifts WHERE effective_to IS NULL ORDER BY shift_no') as $r) {
    $latest[(int)$r['shift_no']] = $r;
}

$errors = [];
$form = [];
foreach ([1, 2, 3] as $no) {
    $form[$no] = ['start' => isset($latest[$no]) ? $hm($latest[$no]['start_time']) : '', 'end' => isset($latest[$no]) ? $hm($latest[$no]['end_time']) : ''];
}
$effFrom = $today;

if (is_post()) {
    Csrf::require();
    $effFrom = valid_date(input_str('effective_from', 10));
    foreach ([1, 2, 3] as $no) {
        $form[$no] = ['start' => input_str("start_$no", 5), 'end' => input_str("end_$no", 5)];
    }
    $errors = ShiftService::validateSet($form);
    if ($effFrom === '') {
        $errors[] = 'Tanggal mulai berlaku tidak valid.';
        $effFrom = $today;
    } elseif ($effFrom < $today) {
        $errors[] = 'Tanggal mulai berlaku tidak boleh di masa lalu. Perubahan shift tidak mengubah histori transaksi.';
    }

    $changed = [];
    if (!$errors) {
        foreach ([1, 2, 3] as $no) {
            $cur = $latest[$no] ?? null;
            if (!$cur || $hm($cur['start_time']) !== $form[$no]['start'] || $hm($cur['end_time']) !== $form[$no]['end']) {
                $changed[] = $no;
            }
        }
        if (!$changed) {
            $errors[] = 'Tidak ada perubahan jam shift.';
        }
    }
    if (!$errors) {
        foreach ($changed as $no) {
            if (isset($latest[$no]) && $effFrom < $latest[$no]['effective_from']) {
                $errors[] = "Shift $no: sudah ada pengaturan yang berlaku mulai " . fmt_date($latest[$no]['effective_from'])
                          . '. Pilih tanggal yang sama atau sesudahnya.';
            }
        }
    }
    if (!$errors) {
        try {
            Database::transaction(function () use ($changed, $latest, $form, $effFrom, $hm) {
                $old = [];
                $new = [];
                foreach ($changed as $no) {
                    $cur = $latest[$no] ?? null;
                    if ($cur && $cur['effective_from'] === $effFrom) {
                        $used = (int)Database::fetchValue(
                            'SELECT (SELECT COUNT(*) FROM stock_movements WHERE shift_id = ?)
                                  + (SELECT COUNT(*) FROM issues WHERE shift_id = ?)
                                  + (SELECT COUNT(*) FROM transfers WHERE shift_id = ?)',
                            [$cur['id'], $cur['id'], $cur['id']]
                        );
                        if ($used > 0) {
                            throw new RuntimeException("Shift $no sudah dipakai transaksi pada pengaturan tanggal tersebut. Pilih tanggal mulai berlaku yang lebih baru.");
                        }
                        Database::execute('UPDATE shifts SET start_time = ?, end_time = ? WHERE id = ?',
                            [$form[$no]['start'] . ':00', $form[$no]['end'] . ':00', $cur['id']]);
                    } else {
                        if ($cur) {
                            Database::execute('UPDATE shifts SET effective_to = DATE_SUB(?, INTERVAL 1 DAY) WHERE id = ?', [$effFrom, $cur['id']]);
                        }
                        Database::execute('INSERT INTO shifts (shift_no, name, start_time, end_time, effective_from) VALUES (?,?,?,?,?)',
                            [$no, 'Shift ' . $no, $form[$no]['start'] . ':00', $form[$no]['end'] . ':00', $effFrom]);
                    }
                    $old[$no] = $cur ? ['start' => $hm($cur['start_time']), 'end' => $hm($cur['end_time'])] : null;
                    $new[$no] = ['start' => $form[$no]['start'], 'end' => $form[$no]['end']];
                }
                Audit::log('SHIFT_CHANGED', 'shifts', null, 'Jam shift diubah, berlaku mulai ' . $effFrom, $old, $new);
            });
            Flash::add('success', 'Jam shift disimpan. Berlaku mulai ' . fmt_date($effFrom) . '; histori transaksi tidak berubah.');
            redirect(self_path());
        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
        } catch (PDOException $e) {
            log_error($e, 'db');
            $errors[] = 'Gagal menyimpan jam shift. Hubungi administrator.';
        }
    }
}

// ---- Data tampilan ----
$active  = ShiftService::activeOn($today);
$pending = Database::fetchAll('SELECT * FROM shifts WHERE effective_from > ? ORDER BY effective_from, shift_no', [$today]);
$history = Database::fetchAll('SELECT * FROM shifts ORDER BY shift_no, effective_from DESC LIMIT 30');
$setNow  = [];
foreach ($active as $s) {
    $setNow[(int)$s['shift_no']] = ['start' => $hm($s['start_time']), 'end' => $hm($s['end_time'])];
}
$gaps = $setNow ? ShiftService::uncovered($setNow) : [];
$nowShift = ShiftService::resolve(new DateTime('now'));

render_page('Master Shift', 'm-shift', function () use ($active, $pending, $history, $gaps, $nowShift, $errors, $form, $effFrom, $today, $hm) {
    ?>
  
    <?php if ($gaps): ?>
        <div class="alert alert-info"> Saat ini: <strong><?= $nowShift ? e($nowShift['name']) : 'di luar cakupan shift' ?></strong>, 
        Rentang jam di luar semua shift Transaksi dicatat tanpa shift dan memunculkan notifikasi.</div>
    <?php endif; ?>

    <div class="grid-2">
        <section class="card">
            <h2 class="card-title">Shift berlaku saat ini</h2>
            <?php if (!$active): ?>
                <div class="empty">Belum ada shift berlaku.</div>
            <?php else: ?>
                <div class="table-wrap"><table class="table">
                    <thead><tr><th>Shift</th><th>Mulai</th><th>Selesai</th><th>Berlaku sejak</th></tr></thead><tbody>
                    <?php foreach ($active as $s): $over = $s['start_time'] > $s['end_time']; ?>
                        <tr><td><strong><?= e($s['name']) ?></strong></td><td><?= e($hm($s['start_time'])) ?></td>
                            <td><?= e($hm($s['end_time'])) ?><?= $over ? ' <span class="badge badge-gray">lewat tengah malam</span>' : '' ?></td>
                            <td><?= e(fmt_date($s['effective_from'])) ?></td></tr>
                    <?php endforeach; ?></tbody></table></div>
            <?php endif; ?>
            <?php if ($pending): ?>
                <div class="section-label" style="margin-top:14px">Perubahan terjadwal</div>
                <div class="table-wrap"><table class="table"><thead><tr><th>Shift</th><th>Mulai</th><th>Selesai</th><th>Berlaku sejak</th></tr></thead><tbody>
                <?php foreach ($pending as $s): ?>
                    <tr><td><?= e($s['name']) ?></td><td><?= e($hm($s['start_time'])) ?></td><td><?= e($hm($s['end_time'])) ?></td><td><?= e(fmt_date($s['effective_from'])) ?></td></tr>
                <?php endforeach; ?></tbody></table></div>
            <?php endif; ?>
        </section>

        <section class="card">
            <h2 class="card-title">Ubah jam shift</h2>
            <?php if ($errors): ?>
                <div class="alert alert-error" role="alert"><ul class="plain-list"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>
            <form method="post" autocomplete="off" data-confirm="Simpan perubahan jam shift? Perubahan berlaku mulai tanggal yang dipilih.">
                <?= Csrf::field() ?>
                <div class="shift-grid">
                    <?php foreach ([1, 2, 3] as $no): ?>
                        <div class="shift-name">Shift <?= $no ?></div>
                        <label class="field"><span>Mulai</span><input type="time" name="start_<?= $no ?>" value="<?= e($form[$no]['start']) ?>" required></label>
                        <label class="field"><span>Selesai</span><input type="time" name="end_<?= $no ?>" value="<?= e($form[$no]['end']) ?>" required></label>
                    <?php endforeach; ?>
                </div>
                <label class="field"><span>Berlaku mulai tanggal</span>
                    <input type="date" name="effective_from" value="<?= e($effFrom) ?>" min="<?= e($today) ?>" required>
                    <small class="hint">Hari ini atau sesudahnya. Jam selesai boleh lebih kecil dari jam mulai (melewati tengah malam).</small></label>
                <button type="submit" class="btn btn-primary">Simpan Jam Shift</button>
            </form>
        </section>
    </div>

    <section class="card">
        <h2 class="card-title">Riwayat pengaturan shift</h2>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Shift</th><th>Mulai</th><th>Selesai</th><th>Berlaku sejak</th><th>Berlaku sampai</th></tr></thead><tbody>
            <?php foreach ($history as $s): ?>
                <tr><td><?= e($s['name']) ?></td><td><?= e($hm($s['start_time'])) ?></td><td><?= e($hm($s['end_time'])) ?></td>
                    <td><?= e(fmt_date($s['effective_from'])) ?></td><td><?= $s['effective_to'] ? e(fmt_date($s['effective_to'])) : '<span class="muted">sekarang</span>' ?></td></tr>
            <?php endforeach; ?></tbody></table></div>
    </section>
    <?php
});
