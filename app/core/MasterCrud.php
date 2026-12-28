<?php
declare(strict_types=1);

/**
 * Mesin CRUD generik untuk halaman Master Data (daftar + cari/filter/urut/halaman, form tambah/ubah,
 * aktif/nonaktif). Tidak ada penghapusan: histori transaksi mengacu ke master, jadi master hanya dinonaktifkan.
 * Semua query memakai prepared statement. Semua mutasi dicatat di audit log. Semua POST dilindungi CSRF.
 */
final class MasterCrud
{
    private array $c;
    /** @var array<string,array> opsi select yang sudah di-resolve */
    private array $opts = [];

    public function __construct(array $config)
    {
        $this->c = $config + [
            'alias' => 't', 'from' => null, 'select' => null, 'active_col' => 'is_active',
            'search' => [], 'order' => 't.id', 'columns' => [], 'fields' => [], 'hooks' => [],
            'toolbar' => '', 'intro' => '', 'scripts' => [], 'qr' => null, 'per_page' => 25,
            'label' => 'Data', 'entity' => $config['table'], 'menu' => '',
        ];
        $t = $this->c['table'];
        $a = $this->c['alias'];
        $this->c['from']   = $this->c['from'] ?? ($t . ' ' . $a);
        $this->c['select'] = $this->c['select'] ?? ($a . '.*');
    }

    public function handle(): void
    {
        if (is_post()) {
            Csrf::require();
            $pa = (string)($_POST['action'] ?? '');
            if ($pa === 'toggle') {
                $this->toggle();
                return;
            }
            if ($pa === 'save') {
                $this->save();
                return;
            }
            abort_page(400, 'Permintaan tidak dikenali.');
        }
        if (($_GET['action'] ?? '') === 'new' || isset($_GET['id'])) {
            $id = isset($_GET['id']) ? (int)$_GET['id'] : null;
            $row = null;
            if ($id !== null) {
                $row = $this->find($id);
                if ($row === null) {
                    Flash::add('error', $this->c['label'] . ' tidak ditemukan.');
                    redirect(self_path());
                }
            }
            $this->renderForm($id, $row, null, []);
            return;
        }
        $this->renderList();
    }

    // ------------------------------------------------------------------ data
    private function find(int $id): ?array
    {
        return Database::fetchOne('SELECT * FROM ' . $this->c['table'] . ' WHERE id = ?', [$id]);
    }

    private function options(array $f): array
    {
        $n = $f['name'];
        if (!isset($this->opts[$n])) {
            $o = $f['options'] ?? [];
            $this->opts[$n] = is_callable($o) ? $o() : $o;
        }
        return $this->opts[$n];
    }

    /** Baca & normalisasi input POST. @return array{0:array,1:string[]} [data, errors] */
    private function collect(?int $id, ?array $existing): array
    {
        $d = [];
        $errors = [];
        foreach ($this->c['fields'] as $f) {
            $n    = $f['name'];
            $type = $f['type'] ?? 'text';
            $lbl  = $f['label'] ?? $n;
            if ($id !== null && !empty($f['readonly_on_edit'])) {
                $d[$n] = $existing[$n] ?? null;
                continue;
            }
            $raw = $_POST[$n] ?? '';
            $raw = is_string($raw) ? trim($raw) : '';
            $req = !empty($f['required']);

            if ($type === 'bool') {
                $d[$n] = isset($_POST[$n]) ? 1 : 0;
                continue;
            }
            if ($raw === '') {
                if ($req) {
                    $errors[] = $lbl . ' wajib diisi.';
                }
                $d[$n] = null;
                continue;
            }
            switch ($type) {
                case 'select':
                    $opts = $this->options($f);
                    if (!array_key_exists($raw, $opts) && !array_key_exists((int)$raw, $opts)) {
                        $errors[] = $lbl . ': pilihan tidak valid.';
                        $d[$n] = null;
                    } else {
                        $d[$n] = (int)$raw;
                    }
                    break;
                case 'number':
                    $v = parse_decimal($raw);
                    $dec = (int)($f['decimals'] ?? 0);
                    if ($v === null) {
                        $errors[] = $lbl . ' harus berupa angka.';
                    } elseif (decimals_of($v) > $dec) {
                        $errors[] = $lbl . ' maksimal ' . $dec . ' angka di belakang koma.';
                    } elseif (isset($f['min']) && (float)$v < (float)$f['min']) {
                        $errors[] = $lbl . ' minimal ' . $f['min'] . '.';
                    } elseif (isset($f['max']) && (float)$v > (float)$f['max']) {
                        $errors[] = $lbl . ' maksimal ' . $f['max'] . '.';
                    } elseif (abs((float)$v) >= 1.0e12) {
                        $errors[] = $lbl . ' terlalu besar.';
                    }
                    $d[$n] = $v;
                    break;
                case 'time':
                    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $raw)) {
                        $errors[] = $lbl . ': format jam harus HH:MM.';
                        $d[$n] = null;
                    } else {
                        $d[$n] = $raw . ':00';
                    }
                    break;
                default: // text, textarea
                    $max = (int)($f['max'] ?? 255);
                    if (mb_strlen($raw) > $max) {
                        $errors[] = $lbl . ' maksimal ' . $max . ' karakter.';
                    }
                    $raw = mb_substr($raw, 0, $max);
                    if (!empty($f['upper'])) {
                        $raw = mb_strtoupper($raw);
                    }
                    if (!empty($f['pattern']) && !preg_match($f['pattern'], $raw)) {
                        $errors[] = $lbl . ': ' . ($f['pattern_msg'] ?? 'format tidak valid.');
                    }
                    $d[$n] = $raw;
            }
        }
        // Keunikan kolom bertanda unique.
        if (!$errors) {
            foreach ($this->c['fields'] as $f) {
                if (empty($f['unique']) || ($id !== null && !empty($f['readonly_on_edit']))) {
                    continue;
                }
                $n = $f['name'];
                if ($d[$n] === null) {
                    continue;
                }
                $sql = 'SELECT COUNT(*) FROM ' . $this->c['table'] . ' WHERE ' . $n . ' = ?';
                $p = [$d[$n]];
                if ($id !== null) {
                    $sql .= ' AND id <> ?';
                    $p[] = $id;
                }
                if ((int)Database::fetchValue($sql, $p) > 0) {
                    $errors[] = ($f['label'] ?? $n) . ' "' . ((($f['type'] ?? 'text') === 'time') ? substr((string)$d[$n], 0, 5) : $d[$n]) . '" sudah digunakan.';
                }
            }
        }
        if (!$errors && isset($this->c['hooks']['validate'])) {
            $this->c['hooks']['validate']($d, $id, $errors);
        }
        return [$d, $errors];
    }

    private function save(): void
    {
        $id = (int)($_POST['id'] ?? 0) ?: null;
        $existing = null;
        if ($id !== null) {
            $existing = $this->find($id);
            if ($existing === null) {
                Flash::add('error', $this->c['label'] . ' tidak ditemukan.');
                redirect(self_path());
            }
        }
        [$d, $errors] = $this->collect($id, $existing);
        if ($errors) {
            $this->renderForm($id, $existing, $d, $errors);
            return;
        }

        $table = $this->c['table'];
        $isNew = $id === null;
        try {
            $newId = Database::transaction(function () use ($d, $id, $isNew, $table, $existing) {
                if ($isNew) {
                    $cols = array_keys($d);
                    $vals = array_values($d);
                    if ($this->c['qr']) {
                        $q = $this->c['qr'];
                        $cols[] = $q['column'];
                        $vals[] = $q['prefix'] . $d[$q['source']];
                    }
                    $sql = 'INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
                    $nid = Database::insert($sql, $vals);
                } else {
                    $set = [];
                    $vals = [];
                    foreach ($this->c['fields'] as $f) {
                        if (!empty($f['readonly_on_edit'])) {
                            continue;
                        }
                        $set[] = $f['name'] . ' = ?';
                        $vals[] = $d[$f['name']];
                    }
                    $vals[] = $id;
                    Database::execute('UPDATE ' . $table . ' SET ' . implode(', ', $set) . ' WHERE id = ?', $vals);
                    $nid = $id;
                }
                if (isset($this->c['hooks']['after_save'])) {
                    $this->c['hooks']['after_save']((int)$nid, $d, $isNew);
                }
                $old = null;
                if ($existing !== null) {
                    $old = array_intersect_key($existing, $d);
                }
                Audit::log($isNew ? 'MASTER_CREATE' : 'MASTER_UPDATE', $table, (int)$nid,
                    $this->c['label'] . ($isNew ? ' ditambahkan' : ' diubah') . ': ' . $this->identify($d), $old, $d);
                return (int)$nid;
            });
        } catch (PDOException $e) {
            log_error($e, 'db');
            $msg = ((string)$e->getCode() === '23000')
                ? 'Data bentrok dengan aturan basis data (mis. kode ganda atau data masih dipakai). Periksa isian Anda.'
                : 'Gagal menyimpan data. Hubungi administrator.';
            $this->renderForm($id, $existing, $d, [$msg]);
            return;
        }
        Flash::add('success', $this->c['label'] . ' berhasil ' . ($isNew ? 'ditambahkan.' : 'diperbarui.'));
        redirect(self_path());
    }

    private function identify(array $d): string
    {
        foreach (['code', 'name', 'username'] as $k) {
            if (!empty($d[$k])) {
                return (string)$d[$k] . (($k === 'code' && !empty($d['name'])) ? ' — ' . $d['name'] : '');
            }
        }
        return '';
    }

    private function toggle(): void
    {
        $col = $this->c['active_col'];
        $id = (int)($_POST['id'] ?? 0);
        $row = $col ? $this->find($id) : null;
        if ($row === null) {
            Flash::add('error', $this->c['label'] . ' tidak ditemukan.');
            redirect(self_path());
        }
        $newState = ((int)$row[$col] === 1) ? 0 : 1;
        if ($newState === 0 && isset($this->c['hooks']['can_deactivate'])) {
            $why = $this->c['hooks']['can_deactivate']($id);
            if ($why !== null) {
                Flash::add('error', $why);
                redirect(self_path());
            }
        }
        Database::transaction(function () use ($id, $col, $newState, $row) {
            Database::execute('UPDATE ' . $this->c['table'] . ' SET ' . $col . ' = ? WHERE id = ?', [$newState, $id]);
            Audit::log($newState ? 'MASTER_ACTIVATE' : 'MASTER_DEACTIVATE', $this->c['table'], $id,
                $this->c['label'] . ($newState ? ' diaktifkan: ' : ' dinonaktifkan: ') . $this->identify($row),
                [$col => (int)$row[$col]], [$col => $newState]);
        });
        Flash::add('success', $this->c['label'] . ($newState ? ' diaktifkan.' : ' dinonaktifkan.'));
        redirect(self_path());
    }

    // ------------------------------------------------------------------ tampilan
    private function sortHeader(array $col, string $curKey, string $curDir): string
    {
        if (empty($col['sort'])) {
            return e($col['label']);
        }
        $q = $_GET;
        $q['sort'] = $col['key'];
        $q['dir']  = ($curKey === $col['key'] && $curDir === 'ASC') ? 'desc' : 'asc';
        unset($q['page']);
        $arrow = $curKey === $col['key'] ? ($curDir === 'ASC' ? ' ▲' : ' ▼') : '';
        return '<a class="th-sort" href="?' . e(http_build_query($q)) . '">' . e($col['label']) . $arrow . '</a>';
    }

    private function cell(array $col, array $row): string
    {
        if (isset($col['html'])) {
            return (string)$col['html']($row);   // callable bertanggung jawab meng-escape
        }
        $v = $row[$col['key']] ?? null;
        switch ($col['type'] ?? 'text') {
            case 'qty':
                return e(fmt_qty($v));
            case 'time':
                return e($v === null ? '-' : substr((string)$v, 0, 5));
            case 'bool':
                return ((int)$v === 1) ? '<span class="badge badge-aman">Ya</span>' : '<span class="badge badge-gray">Tidak</span>';
            case 'datetime':
                return e(fmt_datetime($v));
            case 'mono':
                return '<code>' . e($v) . '</code>';
            default:
                return e($v === null || $v === '' ? '-' : $v);
        }
    }

    private function renderList(): void
    {
        $a   = $this->c['alias'];
        $col = $this->c['active_col'];
        $q   = input_str('q', 100, 'get');
        $st  = input_str('status', 10, 'get');

        $where = ['1=1'];
        $params = [];
        if ($q !== '' && $this->c['search']) {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $parts = [];
            foreach ($this->c['search'] as $expr) {
                $parts[] = $expr . ' LIKE ?';
                $params[] = $like;
            }
            $where[] = '(' . implode(' OR ', $parts) . ')';
        }
        if ($col && $st === 'aktif') {
            $where[] = $a . '.' . $col . ' = 1';
        } elseif ($col && $st === 'nonaktif') {
            $where[] = $a . '.' . $col . ' = 0';
        }
        $whereSql = implode(' AND ', $where);

        $sortMap = [];
        foreach ($this->c['columns'] as $cl) {
            if (!empty($cl['sort'])) {
                $sortMap[$cl['key']] = $cl['sort'];
            }
        }
        $sortKey = (string)($_GET['sort'] ?? '');
        $dir = (($_GET['dir'] ?? 'asc') === 'desc') ? 'DESC' : 'ASC';
        if (isset($sortMap[$sortKey])) {
            $order = $sortMap[$sortKey] . ' ' . $dir;
        } else {
            $sortKey = '';
            $order = $this->c['order'];
        }

        $total = (int)Database::fetchValue('SELECT COUNT(*) FROM ' . $this->c['from'] . ' WHERE ' . $whereSql, $params);
        $pager = new Paginator($total, (int)$this->c['per_page']);
        $rows = Database::fetchAll(
            'SELECT ' . $this->c['select'] . ' FROM ' . $this->c['from'] . ' WHERE ' . $whereSql
            . ' ORDER BY ' . $order . ', ' . $a . '.id ASC LIMIT ' . (int)$pager->perPage . ' OFFSET ' . (int)$pager->offset(),
            $params
        );

        $self = $this;
        render_page($this->c['title'], $this->c['menu'], function () use ($self, $rows, $q, $st, $col, $total, $pager, $sortKey, $dir) {
            $c = $self->c;
            echo $c['intro'];
            ?>
            <section class="card">
                <form method="get" class="filters filters-simple">
                    <label class="field"><span>Cari</span><input type="search" name="q" value="<?= e($q) ?>" placeholder="Ketik kode atau nama"></label>
                    <?php if ($col): ?>
                    <label class="field"><span>Status</span>
                        <select name="status">
                            <option value="">Semua</option>
                            <option value="aktif"<?= $st === 'aktif' ? ' selected' : '' ?>>Aktif</option>
                            <option value="nonaktif"<?= $st === 'nonaktif' ? ' selected' : '' ?>>Nonaktif</option>
                        </select></label>
                    <?php endif; ?>
                    <div class="filters-actions">
                        <button class="btn btn-primary" type="submit">Terapkan</button>
                        <a class="btn btn-ghost" href="<?= e(self_path()) ?>">Reset</a>
                        <a class="btn btn-primary" href="?action=new">+ Tambah <?= e($c['label']) ?></a>
                    </div>
                </form>
                <?= $c['toolbar'] ?>
                <?php if (!$rows): ?>
                    <div class="empty"><?= ($q !== '' || $st !== '') ? 'Tidak ada data yang cocok dengan filter.' : 'Belum ada data ' . e(mb_strtolower($c['label'])) . '. Klik "Tambah ' . e($c['label']) . '" untuk memulai.' ?></div>
                <?php else: ?>
                    <div class="table-wrap"><table class="table">
                        <thead><tr>
                            <?php foreach ($c['columns'] as $cl): ?><th><?= $self->sortHeader($cl, $sortKey, $dir) ?></th><?php endforeach; ?>
                            <?php if ($col): ?><th>Status</th><?php endif; ?>
                            <th>Aksi</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($rows as $r): ?>
                            <tr>
                                <?php foreach ($c['columns'] as $cl): ?><td><?= $self->cell($cl, $r) ?></td><?php endforeach; ?>
                                <?php if ($col): ?><td><?= ((int)$r[$col] === 1) ? '<span class="badge badge-aman">Aktif</span>' : '<span class="badge badge-gray">Nonaktif</span>' ?></td><?php endif; ?>
                                <td class="nowrap actions">
                                    <a class="btn btn-ghost btn-sm" href="?id=<?= (int)$r['id'] ?>">Ubah</a>
                                    <?= isset($c['hooks']['row_actions']) ? $c['hooks']['row_actions']($r) : '' ?>
                                    <?php if ($col): ?>
                                    <form method="post" class="inline" data-confirm="<?= e(((int)$r[$col] === 1 ? 'Nonaktifkan ' : 'Aktifkan ') . mb_strtolower($c['label']) . ' ini?') ?>">
                                        <?= Csrf::field() ?>
                                        <input type="hidden" name="action" value="toggle">
                                        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                        <button type="submit" class="btn btn-ghost btn-sm"><?= ((int)$r[$col] === 1) ? 'Nonaktifkan' : 'Aktifkan' ?></button>
                                    </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody></table></div>
                    <div class="table-foot">
                        <span class="muted"><?= e(fmt_number($total)) ?> data &middot; halaman <?= e((string)$pager->page) ?> dari <?= e((string)$pager->pages) ?></span>
                        <?= $pager->links() ?>
                    </div>
                <?php endif; ?>
            </section>
            <?php
        }, $this->c['scripts']);
    }

    /** @param array|null $posted data hasil collect() saat validasi gagal */
    private function renderForm(?int $id, ?array $row, ?array $posted, array $errors): void
    {
        $self = $this;
        $title = ($id === null ? 'Tambah ' : 'Ubah ') . $this->c['label'];
        render_page($title, $this->c['menu'], function () use ($self, $id, $row, $posted, $errors) {
            $c = $self->c;
            $vals = $posted ?? $row ?? [];
            ?>
            <section class="card form-card">
                <?php if ($errors): ?>
                    <div class="alert alert-error" role="alert"><ul class="plain-list">
                        <?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?>
                    </ul></div>
                <?php endif; ?>
                <form method="post" autocomplete="off">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="id" value="<?= (int)($id ?? 0) ?>">
                    <?php foreach ($c['fields'] as $f):
                        $n = $f['name'];
                        $type = $f['type'] ?? 'text';
                        $v = $vals[$n] ?? ($f['default'] ?? null);
                        $ro = ($id !== null && !empty($f['readonly_on_edit']));
                        $req = !empty($f['required']) ? ' required' : '';
                        $lbl = e($f['label'] ?? $n) . (!empty($f['required']) ? ' <em class="req">*</em>' : '');
                        if ($type === 'bool'): ?>
                            <label class="check"><input type="checkbox" name="<?= e($n) ?>" value="1"<?= ($id === null && $posted === null ? ($f['default'] ?? 1) : (int)$v) ? ' checked' : '' ?>> <span><?= e($f['label'] ?? $n) ?></span></label>
                            <?php continue; ?>
                        <?php endif; ?>
                        <label class="field"><span><?= $lbl ?></span>
                        <?php if ($type === 'select'): ?>
                            <select name="<?= e($n) ?>"<?= $req ?>>
                                <option value=""><?= e($f['empty_label'] ?? (!empty($f['required']) ? '— pilih —' : '— tidak ada —')) ?></option>
                                <?php foreach ($self->options($f) as $ov => $ol): ?>
                                    <option value="<?= e($ov) ?>"<?= ((string)$v === (string)$ov) ? ' selected' : '' ?>><?= e($ol) ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php elseif ($type === 'textarea'): ?>
                            <textarea name="<?= e($n) ?>" rows="3" maxlength="<?= (int)($f['max'] ?? 500) ?>"<?= $req ?>><?= e($v) ?></textarea>
                        <?php elseif ($type === 'number'): ?>
                            <input type="text" inputmode="decimal" name="<?= e($n) ?>" value="<?= e(dec_input($v)) ?>"<?= $req ?> maxlength="24">
                        <?php elseif ($type === 'time'): ?>
                            <input type="time" name="<?= e($n) ?>" value="<?= e($v === null ? '' : substr((string)$v, 0, 5)) ?>"<?= $req ?>>
                        <?php else: ?>
                            <input type="text" name="<?= e($n) ?>" value="<?= e($v) ?>" maxlength="<?= (int)($f['max'] ?? 255) ?>"<?= $req ?><?= $ro ? ' readonly' : '' ?><?= !empty($f['upper']) ? ' style="text-transform:uppercase"' : '' ?>>
                        <?php endif; ?>
                        <?php if (!empty($f['hint'])): ?><small class="hint"><?= e($f['hint']) ?></small><?php endif; ?>
                        </label>
                    <?php endforeach; ?>
                    <?= isset($c['hooks']['extra_form']) ? $c['hooks']['extra_form']($id, $vals, $posted !== null) : '' ?>
                    <?php if ($id !== null && $c['qr'] && !empty($row[$c['qr']['column']])): ?>
                        <div class="qr-preview">
                            <div class="qr-box qr-box-lg" data-qr="<?= e($row[$c['qr']['column']]) ?>"></div>
                            <div><strong>QR Code</strong><br><code><?= e($row[$c['qr']['column']]) ?></code><br>
                            <small class="hint">Identitas QR tidak berubah selama kode tetap sama.</small></div>
                        </div>
                    <?php endif; ?>
                    <div class="form-actions">
                        <button type="submit" class="btn btn-primary">Simpan</button>
                        <a class="btn btn-ghost" href="<?= e(self_path()) ?>">Batal</a>
                    </div>
                </form>
            </section>
            <?php
        }, $this->c['scripts']);
    }
}
