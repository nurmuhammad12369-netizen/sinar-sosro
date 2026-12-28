<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';

/**
 * Riwayat login PETUGAS aplikasi (api_users). Tampilan halaman biasa (bukan templat cetak/PDF); admin website tidak ditampilkan.
 * Sumber tetap (tidak dihapus bersama token): audit_logs (login/logout/dikunci) dan login_attempts (percobaan gagal, disimpan 30 hari).
 */
$from = valid_date(input_str('from', 10, 'get')) ?: date('Y-m-d', strtotime('-29 days'));
$to   = valid_date(input_str('to', 10, 'get')) ?: date('Y-m-d');
if ($from > $to) { [$from, $to] = [$to, $from]; }
if ((strtotime($to) - strtotime($from)) / 86400 > 366) { $from = date('Y-m-d', strtotime($to . ' -366 days')); }
$user = (int)($_GET['user_id'] ?? 0);
$ev = input_str('event', 12, 'get');
$evMap = ['LOGIN' => 'Login berhasil', 'LOGOUT' => 'Logout', 'GAGAL' => 'Login gagal', 'DIKUNCI' => 'Akun dikunci'];
if (!isset($evMap[$ev])) { $ev = ''; }
$t0 = $from . ' 00:00:00';

$users = array_column(Database::fetchAll('SELECT id, CONCAT(full_name, \' (\', username, \')\') AS label FROM api_users ORDER BY full_name'), 'label', 'id');
$events = "SELECT al.created_at AS waktu, CASE al.action WHEN 'API_LOGIN' THEN 'LOGIN' WHEN 'API_LOGOUT' THEN 'LOGOUT' ELSE 'DIKUNCI' END AS ev, u.id AS uid, u.full_name AS nama, u.username AS akun, al.ip_address AS ip, al.new_values AS extra, al.description AS ket
    FROM audit_logs al LEFT JOIN api_users u ON u.id = al.entity_id WHERE al.action IN ('API_LOGIN', 'API_LOGOUT', 'API_LOGIN_LOCKED') AND al.entity_type = 'api_users' AND al.entity_id IS NOT NULL
      AND al.created_at >= ? AND al.created_at < DATE_ADD(?, INTERVAL 1 DAY)
    UNION ALL
    SELECT la.attempted_at, 'GAGAL', u.id, u.full_name, SUBSTR(la.email, 5), la.ip_address, NULL, 'Username atau password salah'
    FROM login_attempts la LEFT JOIN api_users u ON u.username = SUBSTR(la.email, 5) WHERE la.email LIKE 'api:%' AND la.success = 0
      AND la.attempted_at >= ? AND la.attempted_at < DATE_ADD(?, INTERVAL 1 DAY)";
$params = [$t0, $to, $t0, $to];
$fw = ['1=1']; $fp = [];
if ($user > 0) { $fw[] = 'uid = ?'; $fp[] = $user; }
if ($ev !== '') { $fw[] = 'ev = ?'; $fp[] = $ev; }
$fws = implode(' AND ', $fw);
$total = (int)Database::fetchValue("SELECT COUNT(*) FROM ($events) e WHERE $fws", array_merge($params, $fp));
$pager = new Paginator($total, 30);
$rows = Database::fetchAll("SELECT * FROM ($events) e WHERE $fws ORDER BY waktu DESC LIMIT " . (int)$pager->perPage . ' OFFSET ' . (int)$pager->offset(), array_merge($params, $fp));

$summary = Database::fetchAll("SELECT u.id, u.full_name AS nama, u.username AS akun, u.is_active, u.last_login_at,
        (SELECT COUNT(*) FROM audit_logs a WHERE a.action = 'API_LOGIN' AND a.entity_type = 'api_users' AND a.entity_id = u.id AND a.created_at >= ? AND a.created_at < DATE_ADD(?, INTERVAL 1 DAY)) AS n_login,
        (SELECT COUNT(*) FROM login_attempts l WHERE l.email = CONCAT('api:', u.username) AND l.success = 0 AND l.attempted_at >= ? AND l.attempted_at < DATE_ADD(?, INTERVAL 1 DAY)) AS n_gagal,
        (SELECT COUNT(*) FROM api_tokens t WHERE t.api_user_id = u.id AND t.revoked_at IS NULL AND t.expires_at > NOW()) AS n_aktif
    FROM api_users u ORDER BY u.full_name", [$t0, $to, $t0, $to]);

$badge = ['LOGIN' => 'badge-aman', 'LOGOUT' => 'badge-gray', 'GAGAL' => 'badge-waspada', 'DIKUNCI' => 'badge-bahaya'];

render_page('Riwayat Login Petugas', 'riwayat-login', function () use ($from, $to, $user, $ev, $evMap, $users, $rows, $total, $pager, $summary, $badge) { ?>
    <section class="card">
        <form method="get" class="filters filters-wide">
            <label class="field"><span>Dari</span><input type="date" name="from" value="<?= e($from) ?>"></label>
            <label class="field"><span>Sampai</span><input type="date" name="to" value="<?= e($to) ?>"></label>
            <label class="field"><span>Petugas</span><?= html_select('user_id', $users, $user, 'Semua') ?></label>
            <label class="field"><span>Kejadian</span><?= html_select('event', $evMap, $ev, 'Semua') ?></label>
            <div class="filters-actions"><button class="btn btn-primary" type="submit">Terapkan</button><a class="btn btn-ghost" href="<?= e(self_path()) ?>">Reset (30 hari)</a></div>
        </form>
    </section>
    <section class="card"><h2 class="card-title">Ringkasan per petugas <small class="muted">(<?= e(fmt_date($from) . ' s/d ' . fmt_date($to)) ?>)</small></h2>
        <div class="table-wrap"><table class="table"><thead><tr><th>Petugas</th><th>Akun</th><th>Status</th><th>Login terakhir</th><th class="num">Login berhasil</th><th class="num">Login gagal</th><th class="num">Sesi aktif</th></tr></thead><tbody>
        <?php foreach ($summary as $s): ?><tr><td><strong><?= e($s['nama']) ?></strong></td><td><?= e($s['akun']) ?></td>
            <td><?= (int)$s['is_active'] ? '<span class="badge badge-aman">Aktif</span>' : '<span class="badge badge-gray">Nonaktif</span>' ?></td>
            <td class="nowrap"><?= $s['last_login_at'] ? e(fmt_datetime($s['last_login_at'])) : '<span class="muted">belum pernah</span>' ?></td>
            <td class="num"><?= e((string)$s['n_login']) ?></td>
            <td class="num"><?= (int)$s['n_gagal'] > 0 ? '<strong class="txt-bad">' . e((string)$s['n_gagal']) . '</strong>' : '0' ?></td>
            <td class="num"><?= e((string)$s['n_aktif']) ?></td></tr><?php endforeach; ?>
        <?php if (!$summary): ?><tr><td colspan="7" class="muted">Belum ada akun petugas.</td></tr><?php endif; ?></tbody></table></div>
    </section>
    <section class="card"><h2 class="card-title">Daftar kejadian login</h2>
        <?php if (!$rows): ?><div class="empty">Tidak ada kejadian login pada filter ini.</div><?php else: ?>
        <div class="table-wrap"><table class="table"><thead><tr><th>Waktu</th><th>Petugas</th><th>Akun</th><th>Kejadian</th><th>Alamat IP</th><th>Perangkat</th><th>Keterangan</th></tr></thead><tbody>
        <?php foreach ($rows as $r): $x = $r['extra'] ? json_decode((string)$r['extra'], true) : null; ?>
            <tr><td class="nowrap"><?= e(fmt_datetime($r['waktu'])) ?></td><td><?= e($r['nama'] ?: '-') ?></td><td><?= e($r['akun'] ?: '-') ?></td>
                <td><span class="badge <?= e($badge[$r['ev']] ?? 'badge-gray') ?>"><?= e($evMap[$r['ev']] ?? $r['ev']) ?></span></td><td class="nowrap"><?= e($r['ip'] ?: '-') ?></td>
                <td><?= e(is_array($x) && !empty($x['perangkat']) ? $x['perangkat'] : '-') ?></td><td><small><?= e($r['ket'] ?? '') ?></small></td></tr><?php endforeach; ?></tbody></table></div>
        <div class="table-foot"><span class="muted"><?= e(fmt_number($total)) ?> kejadian</span><?= $pager->links() ?></div><?php endif; ?>
        <p class="hint">Login gagal hanya disimpan 30 hari. Catatan login/logout berhasil berasal dari audit log. IP yang tercatat adalah alamat jaringan perangkat.</p>
    </section>
<?php });
