<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/middleware/admin_guard.php';

// ---- Filter ----
$q      = input_str('q', 100, 'get');
$action = input_str('action', 60, 'get');
$from   = valid_date(input_str('from', 10, 'get'));
$to     = valid_date(input_str('to', 10, 'get'));
$sortMap = ['waktu' => 'id', 'pelaku' => 'actor_label', 'aksi' => 'action'];
$sort    = array_key_exists($_GET['sort'] ?? '', $sortMap) ? (string)$_GET['sort'] : 'waktu';
$dir     = (($_GET['dir'] ?? 'desc') === 'asc') ? 'ASC' : 'DESC';

$where = ['1=1'];
$params = [];
if ($q !== '') {
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $where[] = '(description LIKE ? OR actor_label LIKE ? OR entity_type LIKE ?)';
    array_push($params, $like, $like, $like);
}
if ($action !== '') {
    $where[] = 'action = ?';
    $params[] = $action;
}
if ($from !== '') {
    $where[] = 'created_at >= ?';
    $params[] = $from . ' 00:00:00';
}
if ($to !== '') {
    $where[] = 'created_at < DATE_ADD(?, INTERVAL 1 DAY)';
    $params[] = $to;
}
$whereSql = implode(' AND ', $where);

$total = (int)Database::fetchValue("SELECT COUNT(*) FROM audit_logs WHERE $whereSql", $params);
$pager = new Paginator($total, 25);
$orderCol = $sortMap[$sort];   // dari whitelist, aman untuk interpolasi
$rows = Database::fetchAll(
    "SELECT id, created_at, actor_type, actor_label, action, entity_type, entity_id, description, old_values, new_values, ip_address
     FROM audit_logs WHERE $whereSql ORDER BY $orderCol $dir, id DESC LIMIT " . (int)$pager->perPage . ' OFFSET ' . (int)$pager->offset(),
    $params
);
$actions = array_column(Database::fetchAll('SELECT DISTINCT action FROM audit_logs ORDER BY action'), 'action');

function sort_link(string $key, string $label, string $curSort, string $curDir): string
{
    $q = $_GET;
    $q['sort'] = $key;
    $q['dir']  = ($curSort === $key && $curDir === 'ASC') ? 'desc' : 'asc';
    unset($q['page']);
    $arrow = $curSort === $key ? ($curDir === 'ASC' ? ' ▲' : ' ▼') : '';
    return '<a class="th-sort" href="?' . e(http_build_query($q)) . '">' . e($label) . $arrow . '</a>';
}

$pageTitle  = 'Audit Log';
$activeMenu = 'audit-log';
require APP_PATH . '/views/header.php';
?>
<section class="card">
    <form method="get" class="filters">
        <label class="field"><span>Cari</span><input type="search" name="q" value="<?= e($q) ?>" placeholder="Keterangan, pelaku, entitas"></label>
        <label class="field"><span>Aksi</span>
            <select name="action"><option value="">Semua</option>
                <?php foreach ($actions as $a): ?><option value="<?= e($a) ?>"<?= $a === $action ? ' selected' : '' ?>><?= e($a) ?></option><?php endforeach; ?>
            </select></label>
        <label class="field"><span>Dari</span><input type="date" name="from" value="<?= e($from) ?>"></label>
        <label class="field"><span>Sampai</span><input type="date" name="to" value="<?= e($to) ?>"></label>
        <div class="filters-actions">
            <button class="btn btn-primary" type="submit">Terapkan</button>
            <a class="btn btn-ghost" href="<?= e(url('admin/audit-log.php')) ?>">Reset</a>
        </div>
    </form>

    <?php if (!$rows): ?>
        <div class="empty"><?= ($q !== '' || $action !== '' || $from !== '' || $to !== '') ? 'Tidak ada catatan yang cocok dengan filter.' : 'Belum ada catatan audit.' ?></div>
    <?php else: ?>
        <div class="table-wrap"><table class="table">
            <thead><tr>
                <th><?= sort_link('waktu', 'Waktu', $sort, $dir) ?></th>
                <th><?= sort_link('pelaku', 'Pelaku', $sort, $dir) ?></th>
                <th><?= sort_link('aksi', 'Aksi', $sort, $dir) ?></th>
                <th>Referensi</th><th>Keterangan</th><th>IP</th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td class="nowrap"><?= e(fmt_datetime($r['created_at'])) ?></td>
                    <td><?= e($r['actor_label'] ?: $r['actor_type']) ?> <small class="muted">(<?= e($r['actor_type']) ?>)</small></td>
                    <td><span class="badge badge-gray"><?= e($r['action']) ?></span></td>
                    <td class="nowrap"><?= $r['entity_type'] ? e($r['entity_type'] . ($r['entity_id'] !== null ? ' #' . $r['entity_id'] : '')) : '-' ?></td>
                    <td>
                        <?= e($r['description'] ?? '') ?>
                        <?php if ($r['old_values'] !== null || $r['new_values'] !== null): ?>
                            <details class="detail"><summary>Rincian</summary>
                                <?php if ($r['old_values'] !== null): ?><div><strong>Sebelum:</strong> <code><?= e($r['old_values']) ?></code></div><?php endif; ?>
                                <?php if ($r['new_values'] !== null): ?><div><strong>Sesudah:</strong> <code><?= e($r['new_values']) ?></code></div><?php endif; ?>
                            </details>
                        <?php endif; ?>
                    </td>
                    <td class="nowrap"><?= e($r['ip_address'] ?? '-') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table></div>
        <div class="table-foot">
            <span class="muted"><?= e(fmt_number($total)) ?> catatan &middot; halaman <?= e((string)$pager->page) ?> dari <?= e((string)$pager->pages) ?></span>
            <?= $pager->links() ?>
        </div>
    <?php endif; ?>
</section>
<?php require APP_PATH . '/views/footer.php'; ?>
