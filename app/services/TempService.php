<?php
declare(strict_types=1);

/**
 * Monitoring suhu & kelembapan. Aplikasi petugas memindai QR alat (ALT-...), memotret alat ukur, menjalankan OCR di perangkat,
 * lalu mengirim NILAI hasil OCR. Server memvalidasi, menilai status memakai standar yang berlaku, mencocokkan jadwal, dan menyimpan.
 *  - Nilai kosong/tidak terbaca/tidak valid disimpan sebagai PERLU_KOREKSI (tidak pernah dianggap AMAN dan tidak ditolak).
 *  - Nilai di luar batas TETAP disimpan (status WASPADA/BAHAYA + alarm + notifikasi).
 *  - Waktu kejadian (measured_at) dan waktu terima (received_at) dipisah; data terlambat ditandai.
 *  - Nilai OCR asli tidak pernah ditimpa; koreksi manual mencatat nilai lama/baru dan alasan.
 *  - Satu pembacaan hanya memenuhi satu slot jadwal; riwayat keterlambatan tidak terhapus oleh pemeriksaan susulan.
 * Suhu/kelembapan dihitung sebagai bilangan bulat "centi" (x100) agar tidak ada galat float.
 */
final class TempService
{
    // ------------------------------------------------------------------ fungsi murni
    /** "28.5" / "28,5" / 28 / 28.5 -> 2850 (centi). null bila kosong, bukan angka, >2 desimal, atau di luar rentang fisik [lo, hi]. */
    public static function centi($v, int $lo, int $hi): ?int
    {
        if ($v === null || $v === '' || is_bool($v)) {
            return null;
        }
        if (is_float($v)) {
            $s = sprintf('%.2F', $v);
        } elseif (is_int($v)) {
            $s = (string)$v;
        } elseif (is_string($v)) {
            $s = str_replace(',', '.', trim($v));
        } else {
            return null;
        }
        if (!preg_match('/^(-?)(\d{1,3})(?:\.(\d{1,2}))?$/', $s, $m)) {
            return null;
        }
        $n = ((int)$m[2]) * 100 + (int)str_pad($m[3] ?? '', 2, '0');
        $n = $m[1] === '-' ? -$n : $n;
        return ($n < $lo * 100 || $n > $hi * 100) ? null : $n;
    }

    public static function dec2(?int $centi): ?string
    {
        if ($centi === null) {
            return null;
        }
        $a = abs($centi);
        return ($centi < 0 ? '-' : '') . intdiv($a, 100) . '.' . str_pad((string)($a % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Nilai DECIMAL(5,2) dari DB -> centi (tanpa batas rentang). */
    public static function fromDb($v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        $s = (string)$v;
        $neg = $s[0] === '-';
        [$i, $f] = array_pad(explode('.', ltrim($s, '-')), 2, '0');
        $n = ((int)$i) * 100 + (int)str_pad(substr($f, 0, 2), 2, '0');
        return $neg ? -$n : $n;
    }

    /** AMAN: nilai <= waspada; WASPADA: waspada < nilai <= maksimum; BAHAYA: nilai > maksimum; null -> PERLU_KOREKSI. */
    public static function classify(?int $v, int $warn, int $max): string
    {
        if ($v === null) {
            return 'PERLU_KOREKSI';
        }
        if ($v <= $warn) {
            return 'AMAN';
        }
        return $v <= $max ? 'WASPADA' : 'BAHAYA';
    }

    /**
     * Pilih slot jadwal yang dipenuhi oleh pengukuran pada $measured. Jendela: [jam - toleransi awal (bila aktif), jam + batas terlewat].
     * Mengutamakan slot yang belum terpenuhi, lalu yang terdekat dengan jam jadwal. Slot yang sudah terpenuhi boleh dikembalikan
     * (pemanggil memperlakukannya sebagai pengukuran tambahan).
     * @param array<int,array> $slots tiap elemen: date, time, early_enabled, early_minutes, missed_after_minutes, reading_id
     */
    public static function matchSlot(array $slots, DateTimeImmutable $measured): ?array
    {
        $best = null;
        $bestScore = null;
        foreach ($slots as $s) {
            $t = new DateTimeImmutable($s['date'] . ' ' . $s['time']);
            $start = ((int)$s['early_enabled'] === 1) ? $t->modify('-' . (int)$s['early_minutes'] . ' minutes') : $t;
            $end = $t->modify('+' . (int)$s['missed_after_minutes'] . ' minutes');
            if ($measured < $start || $measured > $end) {
                continue;
            }
            $score = [$s['reading_id'] === null ? 0 : 1, abs($measured->getTimestamp() - $t->getTimestamp())];
            if ($best === null || $score < $bestScore) {
                $best = $s;
                $bestScore = $score;
            }
        }
        return $best;
    }

    // ------------------------------------------------------------------ slot jadwal harian
    /**
     * Buat baris status untuk setiap (jadwal aktif x alat aktif yang ditugaskan) pada tanggal $date.
     * Slot yang jamnya sudah lewat SEBELUM jadwal/alat/penugasan itu ada tidak dibuat (cegah TERLEWAT retroaktif).
     */
    public static function ensureDay(string $date): int
    {
        return Database::execute(
            "INSERT IGNORE INTO temp_schedule_status (schedule_id, device_id, check_date, schedule_time, status)
             SELECT s.id, d.id, ?, s.schedule_time, 'BELUM_DIPERIKSA'
             FROM temp_schedules s JOIN temp_schedule_devices sd ON sd.schedule_id = s.id JOIN temp_devices d ON d.id = sd.device_id
             WHERE s.is_active = 1 AND d.is_active = 1
               AND TIMESTAMP(?, s.schedule_time) >= GREATEST(s.created_at, d.created_at, sd.assigned_at)",
            [$date, $date]
        );
    }

    /**
     * Perbarui status slot yang belum terpenuhi: lewat batas terlambat -> TERLAMBAT; lewat batas terlewat -> TERLEWAT (+ notifikasi).
     * Aman dipanggil berulang (cron, halaman dashboard). @return array{late:int,missed:int}
     */
    public static function refreshStatuses(?DateTimeImmutable $now = null): array
    {
        $now = $now ?? new DateTimeImmutable('now');
        self::ensureDay($now->format('Y-m-d'));
        $rows = Database::fetchAll(
            "SELECT st.id, st.status, st.check_date, st.schedule_time, s.name, s.grace_minutes, s.missed_after_minutes, d.code AS dcode, d.name AS dname
             FROM temp_schedule_status st JOIN temp_schedules s ON s.id = st.schedule_id JOIN temp_devices d ON d.id = st.device_id
             WHERE st.status IN ('BELUM_DIPERIKSA', 'TERLAMBAT') AND st.check_date <= ?", [$now->format('Y-m-d')]);
        $late = 0;
        $missed = 0;
        foreach ($rows as $r) {
            $t = new DateTimeImmutable($r['check_date'] . ' ' . $r['schedule_time']);
            $label = $r['name'] . ' — ' . $r['dcode'] . ' (' . $r['dname'] . ') ' . fmt_date($r['check_date'], true) . ' ' . substr($r['schedule_time'], 0, 5);
            if ($now > $t->modify('+' . (int)$r['missed_after_minutes'] . ' minutes')) {
                $n = Database::execute("UPDATE temp_schedule_status SET status = 'TERLEWAT', missed_at = NOW(), late_flagged_at = COALESCE(late_flagged_at, NOW())
                                        WHERE id = ? AND status IN ('BELUM_DIPERIKSA', 'TERLAMBAT')", [$r['id']]);
                if ($n > 0) {
                    $missed++;
                    Notifier::create('JADWAL_TERLEWAT', 'CRITICAL', 'Jadwal pemeriksaan suhu TERLEWAT', $label . ' tidak diperiksa.', 'temp_schedule_status', (int)$r['id'], 'SCHEDMISS:' . $r['id']);
                }
            } elseif ($r['status'] === 'BELUM_DIPERIKSA' && $now > $t->modify('+' . (int)$r['grace_minutes'] . ' minutes')) {
                $n = Database::execute("UPDATE temp_schedule_status SET status = 'TERLAMBAT', late_flagged_at = NOW() WHERE id = ? AND status = 'BELUM_DIPERIKSA'", [$r['id']]);
                if ($n > 0) {
                    $late++;
                    Notifier::create('JADWAL_TERLEWAT', 'WARNING', 'Pemeriksaan suhu TERLAMBAT', $label . ' belum diperiksa.', 'temp_schedule_status', (int)$r['id'], 'SCHEDLATE:' . $r['id']);
                }
            }
        }
        return ['late' => $late, 'missed' => $missed];
    }

    // ------------------------------------------------------------------ penerimaan hasil
    public static function deviceByQr(string $qr): ?array
    {
        return Database::fetchOne('SELECT d.*, s.name AS standard_name, s.temp_warn, s.temp_max, s.hum_warn, s.hum_max, w.code AS wcode, w.name AS wname, l.code AS lcode
            FROM temp_devices d JOIN temp_standards s ON s.id = d.standard_id JOIN warehouses w ON w.id = d.warehouse_id LEFT JOIN locations l ON l.id = d.location_id WHERE d.qr_code = ?', [$qr]);
    }

    private static function parseWhen($v, DateTimeImmutable $now, array &$errors): DateTimeImmutable
    {
        if ($v === null || $v === '') {
            return $now;
        }
        try {
            $m = (new DateTimeImmutable((string)$v))->setTimezone($now->getTimezone());
        } catch (Throwable $e) {
            $errors[] = 'measured_at tidak valid (gunakan ISO 8601, mis. 2026-10-18T08:05:00+07:00).';
            return $now;
        }
        if ($m->getTimestamp() > $now->getTimestamp() + 300) {
            $errors[] = 'Waktu pengukuran berada di masa depan (jam perangkat tidak sinkron?).';
        }
        $maxH = max(1, (int)Settings::get('temp_max_backdate_hours', 72));
        if ($now->getTimestamp() - $m->getTimestamp() > $maxH * 3600) {
            $errors[] = 'Waktu pengukuran terlalu lama (lebih dari ' . $maxH . ' jam yang lalu).';
        }
        return $m;
    }

    private static function fail(array $errors): void
    {
        if ($errors) {
            throw new StockException('Validasi gagal.', 422, $errors);
        }
    }

    /**
     * @param array $in ['request_id','qr_code'|'device_code','measured_at'?,'temperature','humidity','ocr_temperature'?,'ocr_humidity'?,'correction_note'?]
     * @param array $actor ['api_user_id'=>int] (atau admin_id)
     */
    public static function submitReading(array $in, array $actor): array
    {
        return Database::transaction(function () use ($in, $actor) {
            $errors = [];
            $now = new DateTimeImmutable('now');
            $dev = isset($in['qr_code']) && $in['qr_code'] !== ''
                ? self::deviceByQr((string)$in['qr_code'])
                : Database::fetchOne('SELECT d.*, s.name AS standard_name, s.temp_warn, s.temp_max, s.hum_warn, s.hum_max FROM temp_devices d JOIN temp_standards s ON s.id = d.standard_id WHERE d.code = ?', [(string)($in['device_code'] ?? '')]);
            if (!$dev) {
                throw new StockException('Alat suhu tidak dikenali.', 404);
            }
            if (!(int)$dev['is_active']) {
                $errors[] = 'Alat suhu ' . $dev['code'] . ' nonaktif.';
            }
            $measured = self::parseWhen($in['measured_at'] ?? null, $now, $errors);
            self::fail($errors);

            // Nilai: tidak valid -> NULL + catatan (TIDAK ditolak, ditandai PERLU_KOREKSI).
            $t = self::centi($in['temperature'] ?? null, -30, 100);
            $h = self::centi($in['humidity'] ?? null, 0, 100);
            $notes = [];
            foreach ([['temperature', $t, 'Suhu'], ['humidity', $h, 'Kelembapan']] as [$k, $v, $lbl]) {
                $raw = $in[$k] ?? null;
                if ($v === null) {
                    $notes[] = $lbl . ($raw === null || $raw === '' ? ' tidak terbaca' : ' tidak valid ("' . mb_substr((string)(is_scalar($raw) ? $raw : 'x'), 0, 20) . '")') . '; perlu koreksi.';
                }
            }
            $manual = false;
            $ot = $t;
            $oh = $h;
            $userNote = trim((string)($in['correction_note'] ?? ''));
            if (array_key_exists('ocr_temperature', $in) || array_key_exists('ocr_humidity', $in)) {
                $ot = self::centi($in['ocr_temperature'] ?? null, -30, 100);
                $oh = self::centi($in['ocr_humidity'] ?? null, 0, 100);
                $manual = ($ot !== $t || $oh !== $h);
            }
            if ($userNote !== '') {
                $manual = true;
            }
            if ($manual && mb_strlen($userNote) < 3) {
                throw new StockException('Alasan koreksi manual wajib diisi.', 422, ['correction_note wajib diisi (minimal 3 karakter) bila nilai dikoreksi dari hasil OCR.']);
            }

            $tw = self::fromDb($dev['temp_warn']);
            $tm = self::fromDb($dev['temp_max']);
            $hw = self::fromDb($dev['hum_warn']);
            $hm = self::fromDb($dev['hum_max']);
            $ts = self::classify($t, $tw, $tm);
            $hs = self::classify($h, $hw, $hm);
            $lateMin = max(1, (int)Settings::get('temp_late_data_minutes', 30));
            $isLate = ($now->getTimestamp() - $measured->getTimestamp()) > $lateMin * 60 ? 1 : 0;
            $note = $manual ? $userNote : ($notes ? implode(' ', $notes) : null);

            $rid = Database::insert(
                'INSERT INTO temp_readings (device_id, device_code, measured_at, received_at, is_late_data, source, ocr_temperature, ocr_humidity, final_temperature, final_humidity,
                    temp_status, humidity_status, applied_temp_warn, applied_temp_max, applied_hum_warn, applied_hum_max, api_user_id, correction_note, corrected_at, request_id)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$dev['id'], $dev['code'], $measured->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s'), $isLate, $manual ? 'KOREKSI_MANUAL' : 'OCR',
                 self::dec2($ot), self::dec2($oh), self::dec2($t), self::dec2($h), $ts, $hs, self::dec2($tw), self::dec2($tm), self::dec2($hw), self::dec2($hm),
                 $actor['api_user_id'] ?? null, $note !== null ? mb_substr($note, 0, 500) : null, $manual ? $now->format('Y-m-d H:i:s') : null, (string)$in['request_id']]
            );

            // ---- cocokkan jadwal ----
            $date = $measured->format('Y-m-d');
            self::ensureDay($date);
            $slots = Database::fetchAll('SELECT st.id, st.schedule_id, st.status, st.reading_id, st.check_date AS date, st.schedule_time AS time, s.name, s.early_enabled, s.early_minutes, s.grace_minutes, s.missed_after_minutes
                FROM temp_schedule_status st JOIN temp_schedules s ON s.id = st.schedule_id WHERE st.device_id = ? AND st.check_date = ? ORDER BY st.schedule_time FOR UPDATE', [$dev['id'], $date]);
            $slot = self::matchSlot($slots, $measured);
            $sched = ['matched' => false, 'reason' => $slots ? 'DI_LUAR_JENDELA_JADWAL' : 'TIDAK_ADA_JADWAL'];
            if ($slot !== null) {
                $T = new DateTimeImmutable($slot['date'] . ' ' . $slot['time']);
                $onTime = $measured <= $T->modify('+' . (int)$slot['grace_minutes'] . ' minutes');
                $n = Database::execute("UPDATE temp_schedule_status SET status = 'SUDAH_DIPERIKSA', reading_id = ?, fulfilled_at = NOW(),
                        late_flagged_at = IF(?, late_flagged_at, COALESCE(late_flagged_at, NOW())) WHERE id = ? AND reading_id IS NULL", [$rid, $onTime ? 1 : 0, $slot['id']]);
                if ($n > 0) {
                    Database::execute('UPDATE temp_readings SET schedule_id = ? WHERE id = ?', [$slot['schedule_id'], $rid]);
                    $sched = ['matched' => true, 'schedule_id' => (int)$slot['schedule_id'], 'name' => $slot['name'], 'time' => substr($slot['time'], 0, 5), 'on_time' => $onTime];
                } else {
                    $sched = ['matched' => false, 'reason' => 'JADWAL_SUDAH_TERPENUHI'];   // pengukuran tambahan, tidak menggandakan pemenuhan
                }
            }

            self::syncAlarms($rid, (int)$dev['id'], $dev['code'], $measured, $ts, $hs, $t, $h, $tw, $tm, $hw, $hm);
            if ($ts === 'PERLU_KOREKSI' || $hs === 'PERLU_KOREKSI') {
                Notifier::create('SISTEM', 'INFO', 'Pembacaan suhu perlu koreksi: ' . $dev['code'], implode(' ', $notes), 'temp_readings', $rid, 'TEMPFIX:' . $rid);
            }
            Audit::log('TEMP_READING', 'temp_readings', $rid, 'Pengukuran ' . $dev['code'] . ': suhu ' . ($t === null ? '?' : self::dec2($t)) . ' °C (' . $ts . '), kelembapan ' . ($h === null ? '?' : self::dec2($h)) . '% (' . $hs . ')',
                null, null, ['type' => isset($actor['api_user_id']) ? 'API' : 'ADMIN', 'id' => $actor['api_user_id'] ?? ($actor['admin_id'] ?? null), 'label' => null]);
            $sum = self::summary($rid);
            $sum['schedule'] = $sched;
            return $sum;
        });
    }

    private static function syncAlarms(int $rid, int $deviceId, string $dcode, DateTimeImmutable $at, string $ts, string $hs, ?int $t, ?int $h, int $tw, int $tm, int $hw, int $hm): void
    {
        Database::execute('DELETE FROM temp_alarms WHERE reading_id = ?', [$rid]);
        foreach ([['SUHU', $ts, $t, $tw, $tm, '°C', 'SUHU_LUAR_BATAS'], ['KELEMBAPAN', $hs, $h, $hw, $hm, '% RH', 'KELEMBAPAN_LUAR_BATAS']] as [$kind, $st, $v, $w, $m, $unit, $ntype]) {
            if ($st !== 'WASPADA' && $st !== 'BAHAYA') {
                continue;
            }
            $thr = $st === 'BAHAYA' ? $m : $w;
            Database::execute('INSERT INTO temp_alarms (reading_id, device_id, kind, level, value, threshold, occurred_at) VALUES (?,?,?,?,?,?,?)',
                [$rid, $deviceId, $kind, $st, self::dec2($v), self::dec2($thr), $at->format('Y-m-d H:i:s')]);
            Notifier::create($ntype, $st === 'BAHAYA' ? 'CRITICAL' : 'WARNING', ($kind === 'SUHU' ? 'Suhu ' : 'Kelembapan ') . $st . ': ' . $dcode,
                $dcode . ': ' . self::dec2($v) . ' ' . $unit . ' (' . ($st === 'BAHAYA' ? 'batas maksimum ' : 'batas waspada ') . self::dec2($thr) . ' ' . $unit . ').', 'temp_readings', $rid, 'TEMPALARM:' . $rid . ':' . $kind . ':' . $st);
        }
    }

    /** Ringkasan satu pengukuran (dipakai respons API dan pemeriksaan status pengiriman). */
    public static function summary(int $readingId): array
    {
        $r = Database::fetchOne('SELECT r.*, d.name AS dname, sc.name AS sname, sc.schedule_time FROM temp_readings r JOIN temp_devices d ON d.id = r.device_id LEFT JOIN temp_schedules sc ON sc.id = r.schedule_id WHERE r.id = ?', [$readingId]);
        if (!$r) {
            throw new StockException('Pengukuran tidak ditemukan.', 404);
        }
        return ['id' => (int)$r['id'], 'device' => ['code' => $r['device_code'], 'name' => $r['dname']], 'measured_at' => date('c', (int)strtotime($r['measured_at'])),
            'received_at' => date('c', (int)strtotime($r['received_at'])), 'is_late_data' => (int)$r['is_late_data'] === 1, 'source' => $r['source'],
            'temperature' => ['value' => $r['final_temperature'], 'ocr_value' => $r['ocr_temperature'], 'status' => $r['temp_status'], 'warn' => $r['applied_temp_warn'], 'max' => $r['applied_temp_max']],
            'humidity' => ['value' => $r['final_humidity'], 'ocr_value' => $r['ocr_humidity'], 'status' => $r['humidity_status'], 'warn' => $r['applied_hum_warn'], 'max' => $r['applied_hum_max']],
            'needs_correction' => $r['temp_status'] === 'PERLU_KOREKSI' || $r['humidity_status'] === 'PERLU_KOREKSI',
            'correction_note' => $r['correction_note'],
            'schedule' => $r['schedule_id'] !== null ? ['matched' => true, 'schedule_id' => (int)$r['schedule_id'], 'name' => $r['sname'], 'time' => substr((string)$r['schedule_time'], 0, 5)] : ['matched' => false]];
    }

    // ------------------------------------------------------------------ koreksi manual
    /**
     * Koreksi nilai final. Nilai OCR asli tetap; nilai lama/baru + alasan masuk temp_reading_corrections. Status dinilai ulang memakai
     * ambang yang tersimpan saat pengukuran. Petugas hanya boleh mengoreksi pengukurannya sendiri; admin boleh semua.
     * @param array $in ['temperature'?,'humidity'?,'reason']
     */
    public static function correct(int $readingId, array $in, array $actor): array
    {
        return Database::transaction(function () use ($readingId, $in, $actor) {
            $reason = trim((string)($in['reason'] ?? ''));
            if (mb_strlen($reason) < 3) {
                throw new StockException('Alasan koreksi wajib diisi.', 422, ['reason wajib diisi (minimal 3 karakter).']);
            }
            $r = Database::fetchOne('SELECT * FROM temp_readings WHERE id = ? FOR UPDATE', [$readingId]);
            if (!$r || (isset($actor['api_user_id']) && (int)$r['api_user_id'] !== (int)$actor['api_user_id'])) {
                throw new StockException('Pengukuran tidak ditemukan.', 404);   // milik petugas lain tidak terlihat
            }
            $hasT = array_key_exists('temperature', $in) && $in['temperature'] !== null && $in['temperature'] !== '';
            $hasH = array_key_exists('humidity', $in) && $in['humidity'] !== null && $in['humidity'] !== '';
            if (!$hasT && !$hasH) {
                throw new StockException('Isi suhu dan/atau kelembapan hasil koreksi.', 422);
            }
            $errors = [];
            $oldT = self::fromDb($r['final_temperature']);
            $oldH = self::fromDb($r['final_humidity']);
            $newT = $oldT;
            $newH = $oldH;
            if ($hasT) {
                $newT = self::centi($in['temperature'], -30, 100);
                if ($newT === null) {
                    $errors[] = 'Suhu hasil koreksi tidak valid (-30 sampai 100 °C, maksimal 2 desimal).';
                }
            }
            if ($hasH) {
                $newH = self::centi($in['humidity'], 0, 100);
                if ($newH === null) {
                    $errors[] = 'Kelembapan hasil koreksi tidak valid (0 sampai 100 %, maksimal 2 desimal).';
                }
            }
            self::fail($errors);
            $tw = self::fromDb($r['applied_temp_warn']) ?? 0;
            $tm = self::fromDb($r['applied_temp_max']) ?? 0;
            $hw = self::fromDb($r['applied_hum_warn']) ?? 0;
            $hm = self::fromDb($r['applied_hum_max']) ?? 0;
            $ts = self::classify($newT, $tw, $tm);
            $hs = self::classify($newH, $hw, $hm);
            Database::execute("UPDATE temp_readings SET final_temperature = ?, final_humidity = ?, temp_status = ?, humidity_status = ?, source = 'KOREKSI_MANUAL', correction_note = ?, corrected_at = NOW() WHERE id = ?",
                [self::dec2($newT), self::dec2($newH), $ts, $hs, mb_substr($reason, 0, 500), $readingId]);
            Database::execute('INSERT INTO temp_reading_corrections (reading_id, old_temperature, old_humidity, new_temperature, new_humidity, reason, admin_id, api_user_id) VALUES (?,?,?,?,?,?,?,?)',
                [$readingId, self::dec2($oldT), self::dec2($oldH), self::dec2($newT), self::dec2($newH), mb_substr($reason, 0, 500), $actor['admin_id'] ?? null, $actor['api_user_id'] ?? null]);
            self::syncAlarms($readingId, (int)$r['device_id'], (string)$r['device_code'], new DateTimeImmutable((string)$r['measured_at']), $ts, $hs, $newT, $newH, $tw, $tm, $hw, $hm);
            Audit::log('TEMP_CORRECTION', 'temp_readings', $readingId, 'Koreksi manual ' . $r['device_code'] . ': ' . ($oldT === null ? '?' : self::dec2($oldT)) . '/' . ($oldH === null ? '?' : self::dec2($oldH)) . ' -> '
                . self::dec2($newT) . '/' . self::dec2($newH) . ' — ' . $reason, null, null,
                ['type' => isset($actor['api_user_id']) ? 'API' : 'ADMIN', 'id' => $actor['api_user_id'] ?? ($actor['admin_id'] ?? null), 'label' => null]);
            return self::summary($readingId);
        });
    }

    // ------------------------------------------------------------------ baca
    /** Slot jadwal hari ini (opsional untuk satu alat) untuk aplikasi/dasbor. */
    public static function slotsOn(string $date, ?int $deviceId = null): array
    {
        self::ensureDay($date);
        return Database::fetchAll('SELECT st.id, st.status, st.late_flagged_at, st.fulfilled_at, st.reading_id, st.schedule_time, s.id AS schedule_id, s.name AS sname, s.early_enabled, s.early_minutes, s.grace_minutes, s.missed_after_minutes,
                d.id AS device_id, d.code AS dcode, d.name AS dname
            FROM temp_schedule_status st JOIN temp_schedules s ON s.id = st.schedule_id JOIN temp_devices d ON d.id = st.device_id
            WHERE st.check_date = ?' . ($deviceId !== null ? ' AND st.device_id = ?' : '') . ' ORDER BY st.schedule_time, d.code', $deviceId !== null ? [$date, $deviceId] : [$date]);
    }
}
