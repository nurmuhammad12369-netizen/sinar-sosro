<?php
declare(strict_types=1);

/**
 * Template cetak/PDF bersama: kop surat, ringkasan filter, kolom tanda tangan, dan footer tiap halaman.
 * Dipakai oleh Laporan (reports/index.php), Laporan Suhu Harian, Riwayat Suhu Bulanan, dan Riwayat Login.
 * Elemen kop bersifat "print-only" kecuali $screen = true (tampil juga di layar sebagai pratinjau kertas).
 */

/** @param array<int,array{0:string,1:string}> $meta pasangan [label, nilai] yang ditampilkan di bawah judul */
function print_letterhead(string $title, ?string $subtitle = null, array $meta = [], bool $screen = false): string
{
    $adm = $GLOBALS['ADMIN'] ?? null;
    $meta[] = ['Dicetak oleh', (string)($adm['full_name'] ?? '-')];
    $meta[] = ['Tanggal cetak', fmt_datetime(date('Y-m-d H:i:s')) . ' WIB'];
    $h = '<header class="rpt-head' . ($screen ? '' : ' print-only') . '">'
       . '<div class="rpt-brand"><img src="' . e(asset('img/sosro-logo-bulat.png')) . '" alt="" class="rpt-logo">'
       . '<div class="rpt-company"><strong>' . e(mb_strtoupper((string)config('app.company'))) . '</strong>'
       . '<span>a REKSO Company &middot; KPB Pandaan</span><em>Warehouse &amp; Temperature Monitoring System</em></div>'
       . '</div>'
       . '<div class="rpt-rule"></div>'
       . '<h2 class="rpt-title">' . e($title) . '</h2>' . ($subtitle !== null && $subtitle !== '' ? '<p class="rpt-sub">' . e($subtitle) . '</p>' : '')
       . '<dl class="rpt-meta">';
    foreach ($meta as [$k, $v]) {
        $h .= '<div><dt>' . e($k) . '</dt><dd>' . e($v) . '</dd></div>';
    }
    return $h . '</dl></header>';
}

/** Kolom tanda tangan. @param string[] $roles */
function print_signatures(array $roles = ['Dibuat oleh', 'Diperiksa oleh', 'Disetujui oleh'], array $titles = ['Petugas Gudang', 'Supervisor', 'Kepala Gudang'], bool $screen = false): string
{
    $h = '<section class="rpt-sign' . ($screen ? '' : ' print-only') . '"><p class="rpt-sign-place">Pandaan, ' . e(fmt_date(date('Y-m-d'))) . '</p><div class="rpt-sign-row">';
    foreach ($roles as $i => $r) {
        // Judul, jabatan, dan nama penanda tangan dapat diatur di Pengaturan Aplikasi (nilai parameter dipakai bila belum diatur).
        $n = $i + 1;
        $role  = trim((string)Settings::get('sign_role_' . $n, '')) ?: $r;
        $title = trim((string)Settings::get('sign_title_' . $n, '')) ?: ($titles[$i] ?? '');
        $name  = trim((string)Settings::get('sign_name_' . $n, ''));
        $h .= '<div class="rpt-sign-box"><span>' . e($role) . '</span><div class="rpt-sign-space"></div><b>' . ($name !== '' ? '( ' . e($name) . ' )' : '( ............................ )') . '</b><small>' . e($title) . '</small></div>';
    }
    return $h . '</div></section>';
}

/** Footer tetap yang diulang di setiap halaman cetak. */
function print_footer(string $docName): string
{
    return '<div class="rpt-foot print-only"><span>' . e((string)config('app.company')) . ' &middot; ' . e($docName) . '</span><span>Dokumen dihasilkan sistem &middot; dicetak ' . e(fmt_datetime(date('Y-m-d H:i:s'))) . '</span></div>';
}
