<?php
declare(strict_types=1);

/**
 * Ikon bahan: dipilih dari kata kunci pada nama bahan (dan kategori). Ikon hanya hiasan visual.
 * @return string  <span class="mi mi-KEY"><svg ...></svg></span>
 */
function material_icon_key(string $name, string $category = ''): string
{
    $s = mb_strtolower($name . ' ' . $category);
    $map = [
        'preform' => ['preform', 'botol', 'bottle', 'pet '],
        'box'     => ['karton', 'dus', 'carton', 'box', 'kardus'],
        'tag'     => ['label', 'etiket', 'sticker', 'stiker'],
        'cap'     => ['tutup', 'cap', 'crown', 'segel', 'seal', 'closure'],
        'roll'    => ['plastik', 'film', 'wrap', 'shrink', 'stretch', 'lakban', 'tape', 'strapping', 'selotip'],
        'drop'    => ['sirup', 'sirop', 'gula', 'flavor', 'flavour', 'perisa', 'ekstrak', 'extract', 'cairan', 'teh ', 'air '],
        'tank'    => ['co2', 'gas', 'nitrogen'],
        'pallet'  => ['pallet', 'palet', 'nicktanner'],
    ];
    foreach ($map as $key => $words) {
        foreach ($words as $w) {
            if (str_contains($s . ' ', $w)) {
                return $key;
            }
        }
    }
    return 'cube';
}

function material_icon(string $name, string $category = '', string $extra = ''): string
{
    static $svg = [
        'preform' => '<path d="M9 2h6v2h-1v3.1l1.5 1.2A3 3 0 0 1 16.6 10.6V19a3 3 0 0 1-3 3h-3.2a3 3 0 0 1-3-3v-8.4a3 3 0 0 1 1.1-2.3L10 7.1V4H9z"/>',
        'box'     => '<path d="M12 2 3 6.5v11L12 22l9-4.5v-11zm0 2.2 5.8 2.9L12 10 6.2 7.1zM5 8.7l6 3v7.6l-6-3zm8 10.6v-7.6l6-3v7.6z"/>',
        'tag'     => '<path d="M3 12.2V4a1 1 0 0 1 1-1h8.2a1 1 0 0 1 .7.3l8.8 8.8a1 1 0 0 1 0 1.4l-7.2 7.2a1 1 0 0 1-1.4 0L3.3 12.9a1 1 0 0 1-.3-.7zM7.5 6a1.6 1.6 0 1 0 0 3.2 1.6 1.6 0 0 0 0-3.2z"/>',
        'cap'     => '<path d="M6 4h12a1 1 0 0 1 1 1v3H5V5a1 1 0 0 1 1-1zM5 9.5h14V19a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1zm3 1.8v6.4h1.5v-6.4zm3.25 0v6.4h1.5v-6.4zm3.25 0v6.4H16v-6.4z"/>',
        'roll'    => '<path fill-rule="evenodd" d="M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zm0 5.5a3.5 3.5 0 1 1 0 7 3.5 3.5 0 0 1 0-7z"/>',
        'drop'    => '<path d="M12 2.5s6.5 6.6 6.5 11.2a6.5 6.5 0 0 1-13 0C5.5 9.1 12 2.5 12 2.5z"/>',
        'tank'    => '<path d="M9 2h6v2h-1v2.1a5 5 0 0 1 3 4.6V20a2 2 0 0 1-2 2H9a2 2 0 0 1-2-2v-9.3a5 5 0 0 1 3-4.6V4H9z"/>',
        'pallet'  => '<path d="M12 3 3 7l9 4 9-4zM3 9.5l9 4 9-4V12l-9 4-9-4zM3 14.5l9 4 9-4V17l-9 4-9-4z"/>',
        'cube'    => '<path d="M12 2 3 6.5v11L12 22l9-4.5v-11zm0 2.2 5.8 2.9L12 10 6.2 7.1zM5 8.7l6 3v7.6l-6-3zm8 10.6v-7.6l6-3v7.6z"/>',
    ];
    $k = material_icon_key($name, $category);
    return '<span class="mi mi-' . $k . ($extra !== '' ? ' ' . $extra : '') . '" aria-hidden="true"><svg viewBox="0 0 24 24" fill="currentColor">' . $svg[$k] . '</svg></span>';
}
