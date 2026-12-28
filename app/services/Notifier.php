<?php
declare(strict_types=1);

final class Notifier
{
    /** Buat notifikasi; dedupe_key mencegah notifikasi ganda untuk kejadian yang sama. */
    public static function create(string $type, string $severity, string $title, string $message,
                                  ?string $refType = null, ?int $refId = null, ?string $dedupeKey = null): void
    {
        try {
            Database::execute(
                'INSERT IGNORE INTO notifications (type, severity, title, message, ref_type, ref_id, dedupe_key) VALUES (?,?,?,?,?,?,?)',
                [$type, $severity, mb_substr($title, 0, 150), mb_substr($message, 0, 500), $refType, $refId, $dedupeKey !== null ? mb_substr($dedupeKey, 0, 120) : null]
            );
        } catch (Throwable $e) {
            log_error($e);   // notifikasi tidak boleh menggagalkan transaksi
        }
    }
}
