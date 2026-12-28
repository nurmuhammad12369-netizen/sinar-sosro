<?php
declare(strict_types=1);

/** Bentuk JSON bahan + stok untuk API. Kuantitas selalu string 3 desimal (tanpa float). */
final class StockPresenter
{
    public static function material(array $m): array
    {
        return ['id' => (int)$m['id'], 'code' => $m['code'], 'name' => $m['name'], 'qr_code' => $m['qr_code'],
                'category' => ['code' => $m['category_code'], 'name' => $m['category_name']],
                'unit' => ['id' => (int)$m['unit_id'], 'code' => $m['unit_code'], 'name' => $m['unit_name'], 'decimals' => (int)$m['unit_decimals']],
                'container_type' => $m['container_code'], 'container_capacity' => $m['container_capacity'] !== null ? Qty::dec(Qty::milli($m['container_capacity'])) : null,
                'min_stock' => $m['min_stock'] !== null ? Qty::dec(Qty::milli($m['min_stock'])) : null, 'is_active' => (int)$m['is_active'] === 1];
    }

    public static function findMaterial(string $where, array $params): ?array
    {
        return Database::fetchOne("SELECT m.*, c.code AS category_code, c.name AS category_name, u.code AS unit_code, u.name AS unit_name, u.decimals AS unit_decimals, ct.code AS container_code
            FROM materials m JOIN material_categories c ON c.id = m.category_id JOIN units u ON u.id = m.unit_id LEFT JOIN container_types ct ON ct.id = m.container_type_id WHERE $where", $params);
    }

    /** Saldo per supplier/gudang/lokasi/mutu + isi aktual tiap wadah. Petugas memilih sumber stok dari daftar ini. */
    public static function stock(int $materialId): array
    {
        $bals = Database::fetchAll('SELECT b.id, b.qty, b.quality_status, s.id AS sid, s.code AS scode, s.name AS sname, w.id AS wid, w.code AS wcode, w.name AS wname, l.id AS lid, l.code AS lcode
            FROM stock_balances b LEFT JOIN suppliers s ON s.id = b.supplier_id JOIN warehouses w ON w.id = b.warehouse_id LEFT JOIN locations l ON l.id = b.location_id
            WHERE b.material_id = ? AND b.qty > 0 ORDER BY s.name, w.code, l.code, b.quality_status', [$materialId]);
        $units = [];
        foreach (Database::fetchAll("SELECT u.id, u.balance_id, u.label, ct.code AS ctcode, u.qty_initial, u.qty_remaining FROM stock_units u JOIN container_types ct ON ct.id = u.container_type_id
            WHERE u.material_id = ? AND u.status = 'ACTIVE' AND u.qty_remaining > 0 ORDER BY u.id", [$materialId]) as $u) {
            $units[(int)$u['balance_id']][] = ['id' => (int)$u['id'], 'label' => $u['label'], 'container_type' => $u['ctcode'],
                'qty_initial' => Qty::dec(Qty::milli($u['qty_initial'])), 'qty_remaining' => Qty::dec(Qty::milli($u['qty_remaining']))];
        }
        $out = [];
        $tot = ['LAYAK' => 0, 'RUSAK' => 0];
        foreach ($bals as $b) {
            $q = Qty::milli($b['qty']);
            $tot[$b['quality_status']] += $q;
            $out[] = ['balance_id' => (int)$b['id'], 'quality' => $b['quality_status'], 'issuable' => $b['quality_status'] === 'LAYAK', 'qty' => Qty::dec($q),
                'supplier' => $b['sid'] !== null ? ['id' => (int)$b['sid'], 'code' => $b['scode'], 'name' => $b['sname']] : null,
                'warehouse' => ['id' => (int)$b['wid'], 'code' => $b['wcode'], 'name' => $b['wname']],
                'location' => $b['lid'] !== null ? ['id' => (int)$b['lid'], 'code' => $b['lcode']] : null,
                'containers' => $units[(int)$b['id']] ?? []];
        }
        return ['totals' => ['layak' => Qty::dec($tot['LAYAK']), 'rusak' => Qty::dec($tot['RUSAK'])], 'balances' => $out];
    }
}
