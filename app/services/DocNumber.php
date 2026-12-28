<?php
declare(strict_types=1);

/** Penomoran dokumen atomik per jenis dan bulan: RC-202610-0001. Baris urutan terkunci sampai commit. */
final class DocNumber
{
    public const PREFIX = ['OPENING' => 'OB', 'RECEIPT' => 'RC', 'ISSUE' => 'IS', 'TRANSFER' => 'TR',
                           'REPACK' => 'RP', 'ADJUST' => 'AJ', 'OPNAME' => 'SO'];

    public static function next(string $type, ?DateTimeInterface $at = null): string
    {
        $at = $at ?? new DateTimeImmutable('now');
        $period = $at->format('Ym');
        Database::execute('INSERT IGNORE INTO document_sequences (doc_type, period, last_no) VALUES (?, ?, 0)', [$type, $period]);
        Database::execute('UPDATE document_sequences SET last_no = LAST_INSERT_ID(last_no + 1) WHERE doc_type = ? AND period = ?', [$type, $period]);
        $n = (int)Database::fetchValue('SELECT LAST_INSERT_ID()');
        return (self::PREFIX[$type] ?? 'XX') . '-' . $period . '-' . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
    }
}
