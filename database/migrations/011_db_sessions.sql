-- Sesi login disimpan di database bersama agar tidak hilang saat pindah halaman / berpindah instance Vercel.
-- Aplikasi juga membuat tabel ini otomatis (CREATE TABLE IF NOT EXISTS) saat Session::start() bila belum ada.
CREATE TABLE IF NOT EXISTS app_sessions (
    id VARCHAR(128) NOT NULL PRIMARY KEY,
    data MEDIUMTEXT NOT NULL,
    last_activity INT UNSIGNED NOT NULL,
    KEY idx_app_sessions_last_activity (last_activity)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
