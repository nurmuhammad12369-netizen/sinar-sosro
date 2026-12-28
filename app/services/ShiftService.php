<?php
declare(strict_types=1);

/** Logika shift. Dipakai Master Shift sekarang dan StockService/API pada tahap berikutnya. */
final class ShiftService
{
    public static function toMinutes(string $hhmm): int
    {
        $p = explode(':', $hhmm);
        return ((int)$p[0]) * 60 + (int)($p[1] ?? 0);
    }

    public static function hhmm(int $minutes): string
    {
        $minutes = (($minutes % 1440) + 1440) % 1440;
        return sprintf('%02d.%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /** Apakah menit $m (0-1439) berada dalam [start, end) — mendukung lintas tengah malam. */
    public static function covers(int $start, int $end, int $m): bool
    {
        if ($start < $end) {
            return $m >= $start && $m < $end;
        }
        return $m >= $start || $m < $end;   // start > end: melewati tengah malam
    }

    /** Shift yang berlaku pada tanggal tertentu (Y-m-d), diurutkan menurut nomor. */
    public static function activeOn(string $date): array
    {
        return Database::fetchAll(
            'SELECT id, shift_no, name, start_time, end_time, effective_from, effective_to FROM shifts
             WHERE effective_from <= ? AND (effective_to IS NULL OR effective_to >= ?) ORDER BY shift_no',
            [$date, $date]
        );
    }

    /** Tentukan shift dari timestamp transaksi (waktu server). null = di luar cakupan shift. */
    public static function resolve(DateTimeInterface $t): ?array
    {
        $m = ((int)$t->format('H')) * 60 + (int)$t->format('i');
        foreach (self::activeOn($t->format('Y-m-d')) as $s) {
            if (self::covers(self::toMinutes($s['start_time']), self::toMinutes($s['end_time']), $m)) {
                return $s;
            }
        }
        return null;
    }

    /**
     * Validasi satu set shift.
     * @param array<int,array{start:string,end:string}> $set kunci = nomor shift (1..3), jam 'HH:MM'
     * @return string[] pesan error
     */
    public static function validateSet(array $set): array
    {
        $errors = [];
        $count = array_fill(0, 1440, 0);
        foreach ($set as $no => $s) {
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$s['start']) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$s['end'])) {
                $errors[] = "Shift $no: format jam harus HH:MM (00:00–23:59).";
                continue;
            }
            $a = self::toMinutes($s['start']);
            $b = self::toMinutes($s['end']);
            if ($a === $b) {
                $errors[] = "Shift $no: jam mulai dan jam selesai tidak boleh sama.";
                continue;
            }
            for ($m = 0; $m < 1440; $m++) {
                if (self::covers($a, $b, $m)) {
                    $count[$m]++;
                }
            }
        }
        if ($errors) {
            return $errors;
        }
        // Cari rentang tumpang tindih.
        foreach (self::runs($count, fn($c) => $c > 1) as [$from, $to]) {
            $errors[] = 'Jam shift tumpang tindih pada ' . self::hhmm($from) . '–' . self::hhmm($to) . '.';
        }
        return $errors;
    }

    /** Rentang jam yang tidak tercakup shift mana pun, mis. [['05.00','08.00']]. */
    public static function uncovered(array $set): array
    {
        $count = array_fill(0, 1440, 0);
        foreach ($set as $s) {
            $a = self::toMinutes($s['start']);
            $b = self::toMinutes($s['end']);
            if ($a === $b) {
                continue;
            }
            for ($m = 0; $m < 1440; $m++) {
                if (self::covers($a, $b, $m)) {
                    $count[$m]++;
                }
            }
        }
        $out = [];
        foreach (self::runs($count, fn($c) => $c === 0) as [$from, $to]) {
            $out[] = [self::hhmm($from), self::hhmm($to)];
        }
        return $out;
    }

    /** Rentang menit berurutan (melingkar 24 jam) yang memenuhi $pred. Mengembalikan [[from,to],...] ($to eksklusif). */
    private static function runs(array $count, callable $pred): array
    {
        $runs = [];
        $start = null;
        for ($m = 0; $m <= 1440; $m++) {
            $hit = $m < 1440 && $pred($count[$m]);
            if ($hit && $start === null) {
                $start = $m;
            } elseif (!$hit && $start !== null) {
                $runs[] = [$start, $m];
                $start = null;
            }
        }
        // Gabungkan rentang yang melewati tengah malam (berakhir 1440 dan mulai 0).
        if (count($runs) > 1 && $runs[0][0] === 0 && $runs[count($runs) - 1][1] === 1440) {
            $last = array_pop($runs);
            $runs[0] = [$last[0], $runs[0][1]];
        }
        return $runs;
    }
}
