<?php
declare(strict_types=1);

/**
 * Rencana pembagian isi wadah (pallet/nicktanner) untuk suatu jumlah. Fungsi murni (tanpa DB).
 * Contoh: total 8.750.000, kapasitas 300.000 -> 29 wadah penuh + 1 wadah sisa 50.000 = 30 wadah.
 * Isi sisa TIDAK dibulatkan menjadi kapasitas penuh.
 */
final class ContainerPlan
{
    public const MAX_CONTAINERS = 2000;

    /**
     * @param int         $total      jumlah total (milli)
     * @param int|null    $capacity   kapasitas standar per wadah (milli) atau null
     * @param string|null $manual     rincian manual "300000, 300000, 50000" (pemisah koma/titik koma/baris baru); menimpa kapasitas
     * @param bool        $tracked    false = bahan tanpa jenis wadah -> tidak ada wadah yang dilacak
     * @param int         $decimals   desimal satuan (untuk validasi isi tiap wadah)
     * @return array{units:int[],errors:string[],full:int,rest:int,capacity:?int}
     */
    public static function build(int $total, ?int $capacity, ?string $manual, bool $tracked, int $decimals = 0): array
    {
        $r = ['units' => [], 'errors' => [], 'full' => 0, 'rest' => 0, 'capacity' => $capacity];
        if ($total <= 0) {
            $r['errors'][] = 'Jumlah harus lebih besar dari 0.';
            return $r;
        }
        if (!$tracked) {
            return $r;   // stok dicatat sebagai angka tanpa rincian wadah
        }
        if ($manual !== null && trim($manual) !== '') {
            $sum = 0;
            foreach (preg_split('/[,;\r\n]+/', $manual) as $i => $tok) {
                $tok = trim($tok);
                if ($tok === '') {
                    continue;
                }
                $n = parse_decimal($tok);
                if ($n === null) {
                    $r['errors'][] = 'Rincian wadah ke-' . ($i + 1) . ' bukan angka: ' . $tok;
                    continue;
                }
                $q = Qty::milli($n);
                if ($q <= 0) {
                    $r['errors'][] = 'Isi wadah harus lebih besar dari 0 (wadah ke-' . ($i + 1) . ').';
                    continue;
                }
                if (!Qty::scaleOk($q, $decimals)) {
                    $r['errors'][] = 'Isi wadah ke-' . ($i + 1) . ' melebihi jumlah desimal yang diizinkan satuan.';
                    continue;
                }
                $r['units'][] = $q;
                $sum += $q;
            }
            if (count($r['units']) > self::MAX_CONTAINERS) {
                $r['errors'][] = 'Jumlah wadah melebihi batas ' . self::MAX_CONTAINERS . '.';
            }
            if (!$r['errors'] && $sum !== $total) {
                $r['errors'][] = 'Total rincian wadah (' . Qty::fmt($sum) . ') tidak sama dengan jumlah diterima (' . Qty::fmt($total) . '); selisih ' . Qty::fmt($total - $sum) . '.';
            }
            return $r;
        }
        if ($capacity !== null && $capacity > 0) {
            $full = intdiv($total, $capacity);
            $rest = $total % $capacity;
            if ($full + ($rest > 0 ? 1 : 0) > self::MAX_CONTAINERS) {
                $r['errors'][] = 'Jumlah wadah melebihi batas ' . self::MAX_CONTAINERS . '. Periksa kapasitas per wadah.';
                return $r;
            }
            for ($i = 0; $i < $full; $i++) {
                $r['units'][] = $capacity;
            }
            if ($rest > 0) {
                $r['units'][] = $rest;
            }
            $r['full'] = $full;
            $r['rest'] = $rest;
            return $r;
        }
        $r['units'][] = $total;   // tanpa kapasitas: satu wadah berisi seluruh jumlah
        return $r;
    }

    /** Ringkasan manusiawi: "29 wadah penuh @ 300.000 + 1 wadah sisa 50.000 = 30 wadah". */
    public static function summary(array $plan, string $typeName = 'wadah'): string
    {
        $n = count($plan['units']);
        if ($n === 0) {
            return 'Tanpa rincian wadah';
        }
        if ($plan['capacity'] !== null && $plan['full'] > 0) {
            $s = $plan['full'] . ' ' . $typeName . ' penuh @ ' . Qty::fmt((int)$plan['capacity']);
            if ($plan['rest'] > 0) {
                $s .= ' + 1 ' . $typeName . ' sisa ' . Qty::fmt((int)$plan['rest']);
            }
            return $s . ' = ' . $n . ' ' . $typeName;
        }
        if ($n === 1) {
            return '1 ' . $typeName . ' @ ' . Qty::fmt($plan['units'][0]);
        }
        $parts = [];
        foreach (array_count_values($plan['units']) as $q => $c) {
            $parts[] = $c . '×' . Qty::fmt((int)$q);
        }
        return $n . ' ' . $typeName . ' (' . implode(', ', $parts) . ')';
    }
}
