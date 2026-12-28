<?php
declare(strict_types=1);

/**
 * Aritmetika kuantitas dalam "milli" (bilangan bulat, 1 unit = 0,001). Tidak memakai float sama sekali,
 * sehingga 0,1 + 0,2 tidak pernah menghasilkan selisih pembulatan. Kolom DB: DECIMAL(18,3).
 */
final class Qty
{
    /** "300000.000" / "1.5" / 12 -> milli (int). Melempar InvalidArgumentException bila tidak valid. */
    public static function milli($v): int
    {
        if ($v === null || $v === '') {
            return 0;
        }
        $s = trim((string)$v);
        if (!preg_match('/^(-?)(\d{1,13})(?:\.(\d+))?$/', $s, $m)) {
            throw new InvalidArgumentException('Angka tidak valid: ' . $s);
        }
        $frac = $m[3] ?? '';
        if (strlen($frac) > 3) {
            if (rtrim(substr($frac, 3), '0') !== '') {
                throw new InvalidArgumentException('Maksimal 3 angka di belakang koma: ' . $s);
            }
            $frac = substr($frac, 0, 3);
        }
        $n = ((int)$m[2]) * 1000 + (int)str_pad($frac, 3, '0');
        return $m[1] === '-' ? -$n : $n;
    }

    /** milli -> "300000.000" (selalu 3 desimal; format kolom DECIMAL). */
    public static function dec(int $milli): string
    {
        $sign = $milli < 0 ? '-' : '';
        $a = abs($milli);
        return $sign . intdiv($a, 1000) . '.' . str_pad((string)($a % 1000), 3, '0', STR_PAD_LEFT);
    }

    /** Tampilan Indonesia: 8750000 (milli 8750000000) -> "8.750.000"; pecahan: "1.234,5". */
    public static function fmt(int $milli): string
    {
        $sign = $milli < 0 ? '-' : '';
        $a = abs($milli);
        $int = number_format(intdiv($a, 1000), 0, ',', '.');
        $frac = $a % 1000;
        if ($frac === 0) {
            return $sign . $int;
        }
        return $sign . $int . ',' . rtrim(str_pad((string)$frac, 3, '0', STR_PAD_LEFT), '0');
    }

    /** Apakah milli sesuai jumlah desimal satuan (0 = bilangan bulat, 3 = 0,001)? */
    public static function scaleOk(int $milli, int $decimals): bool
    {
        $decimals = max(0, min(3, $decimals));
        $step = (int)(10 ** (3 - $decimals));
        return $milli % $step === 0;
    }
}
