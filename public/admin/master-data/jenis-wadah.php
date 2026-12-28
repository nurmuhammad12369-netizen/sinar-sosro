<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';

$rows = Database::fetchAll('SELECT ct.id, ct.code, ct.name,
        (SELECT COUNT(*) FROM materials m WHERE m.container_type_id = ct.id AND m.is_active = 1) AS material_count,
        (SELECT COUNT(*) FROM stock_units su WHERE su.container_type_id = ct.id AND su.status = \'ACTIVE\') AS unit_count
    FROM container_types ct ORDER BY ct.id');

render_page('Master Jenis Wadah', 'm-wadah', function () use ($rows) {
    ?>
    <section class="card">
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Kode</th><th>Nama</th><th>Bahan aktif memakai</th><th>Wadah berisi stok</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <tr><td><code><?= e($r['code']) ?></code></td><td><?= e($r['name']) ?></td>
                    <td><?= e(fmt_number($r['material_count'])) ?></td><td><?= e(fmt_number($r['unit_count'])) ?></td></tr>
            <?php endforeach; ?>
            </tbody></table></div>
    </section>
    <?php
});
