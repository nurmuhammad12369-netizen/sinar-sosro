-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Waktu pembuatan: 02 Nov 2026 pada 15.39
-- Versi server: 10.4.32-MariaDB
-- Versi PHP: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `sinar_sosro_gudang`
--

-- --------------------------------------------------------

--
-- Struktur dari tabel `materials`
--

CREATE TABLE `materials` (
  `id` int(10) UNSIGNED NOT NULL,
  `code` varchar(40) NOT NULL,
  `name` varchar(150) NOT NULL,
  `category_id` int(10) UNSIGNED NOT NULL,
  `primary_warehouse_id` int(10) UNSIGNED DEFAULT NULL COMMENT 'gudang utama (tidak mengunci; bahan bisa disimpan di gudang lain)',
  `unit_id` int(10) UNSIGNED NOT NULL,
  `container_type_id` int(10) UNSIGNED DEFAULT NULL,
  `container_capacity` decimal(18,3) DEFAULT NULL COMMENT 'kapasitas standar per wadah; wadah aktual boleh berbeda',
  `min_stock` decimal(18,3) DEFAULT NULL COMMENT 'batas minimum (opsional), dalam satuan bahan',
  `max_stock` decimal(18,3) DEFAULT NULL COMMENT 'batas maksimum (opsional), dalam satuan bahan',
  `shelf_life_days` smallint(5) UNSIGNED DEFAULT NULL COMMENT 'masa simpan (hari) sejak tanggal produksi; dipakai bila unit tidak punya tanggal kedaluwarsa',
  `qr_code` varchar(60) NOT NULL COMMENT 'identifier stabil, TIDAK berisi saldo; 1 bahan = 1 QR',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ;

--
-- Dumping data untuk tabel `materials`
--

INSERT INTO `materials` (`id`, `code`, `name`, `category_id`, `primary_warehouse_id`, `unit_id`, `container_type_id`, `container_capacity`, `min_stock`, `max_stock`, `shelf_life_days`, `qr_code`, `is_active`, `created_at`, `updated_at`) VALUES
(1, 'CCB00035', 'KARTON PRIM-A 220 ML', 1, 3, 1, 1, NULL, 10000.000, 40000.000, NULL, 'MAT-CCB00035', 1, '2026-10-31 12:52:46', '2026-10-31 12:52:46'),
(2, 'CCB00042', 'KARTON PRIM-A 600 ML SN', 1, 3, 1, 1, NULL, 50000.000, 350000.000, NULL, 'MAT-CCB00042', 1, '2026-10-31 12:55:02', '2026-10-31 12:55:02'),
(3, 'CCB00034', 'KARTON PRIM-A 1500 ML SN', 1, 3, 1, 1, NULL, 15000.000, 60000.000, NULL, 'MAT-CCB00034', 1, '2026-10-31 12:56:13', '2026-10-31 12:56:13'),
(4, 'CCB00039', 'KARTON PRIM-A 330 ML SN', 1, 3, 1, 1, NULL, 20000.000, 60000.000, NULL, 'MAT-CCB00039', 1, '2026-10-31 12:56:58', '2026-10-31 12:56:58'),
(5, 'CCP00022', 'PREFORM 330 ML SN', 1, 2, 1, 2, NULL, 108000.000, 1440000.000, NULL, 'MAT-CCP00022', 1, '2026-10-31 12:58:07', '2026-10-31 12:58:07'),
(6, 'CCP00017', 'PREFORM 1500 ML SN', 1, 2, 1, 2, NULL, 120000.000, 1440000.000, NULL, 'MAT-CCP00017', 1, '2026-10-31 12:59:08', '2026-10-31 12:59:08'),
(7, 'CCP00024', 'PREFORM 600 ML PRIM-A SN', 1, 2, 1, 2, NULL, 376800.000, 8400000.000, NULL, 'MAT-CCP00024', 1, '2026-10-31 13:00:14', '2026-10-31 13:00:14'),
(8, 'CCB00086', 'LAYER PRIMA 220 ML', 1, 3, 1, 1, NULL, 10000.000, 40000.000, NULL, 'MAT-CCB00086', 1, '2026-10-31 13:11:25', '2026-10-31 13:11:25'),
(9, 'DDS00085', 'KAPORIT CAIR', 2, 6, 2, NULL, NULL, 140.000, 210.000, NULL, 'MAT-DDS00085', 1, '2026-10-31 13:16:06', '2026-10-31 13:16:06'),
(10, 'DDS00083', 'INK BLACK - V-412D', 2, 6, 2, NULL, NULL, 0.750, 3.000, NULL, 'MAT-DDS00083', 1, '2026-10-31 13:18:27', '2026-10-31 13:18:27'),
(11, 'DDS00123', 'RASCHEM 403', 2, 6, 2, NULL, NULL, 30.000, 90.000, NULL, 'MAT-DDS00123', 1, '2026-10-31 13:24:53', '2026-10-31 13:24:53'),
(12, 'DDS00122', 'RASCHEM 401', 2, 6, 2, NULL, NULL, 30.000, 90.000, NULL, 'MAT-DDS00122', 1, '2026-10-31 13:26:00', '2026-10-31 13:26:00'),
(13, 'DDS00025', 'CAC 100', 2, 6, 2, NULL, NULL, 30.000, 60.000, NULL, 'MAT-DDS00025', 1, '2026-10-31 13:26:42', '2026-10-31 13:26:42'),
(14, 'DDS00056', 'EONDRYLUBE 805', 2, 6, 2, NULL, NULL, 40.000, 240.000, NULL, 'MAT-DDS00056', 1, '2026-10-31 13:29:59', '2026-10-31 13:29:59'),
(15, 'DDS00002', 'ACID 50', 2, 6, 2, NULL, NULL, 30.000, 90.000, NULL, 'MAT-DDS00002', 1, '2026-10-31 13:30:55', '2026-10-31 13:30:55'),
(16, 'DDS00019', 'BELCLEANER 323', 2, 6, 2, NULL, NULL, 30.000, 60.000, NULL, 'MAT-DDS00019', 1, '2026-10-31 13:31:51', '2026-10-31 13:31:51'),
(17, 'DDS00091', 'MAKE UP - 88-683', 2, 6, 2, NULL, NULL, 1.000, 4.000, NULL, 'MAT-DDS00091', 1, '2026-10-31 13:33:03', '2026-10-31 13:33:03'),
(18, 'DDS00020', 'BELCLEANER 501', 2, 6, 2, NULL, NULL, 30.000, 60.000, NULL, 'MAT-DDS00020', 1, '2026-10-31 13:33:49', '2026-10-31 13:33:49'),
(19, 'DDS00078', 'INK BLACK - 88-882', 2, 6, 2, NULL, NULL, 0.750, 1.500, NULL, 'MAT-DDS00078', 1, '2026-10-31 13:34:33', '2026-10-31 13:34:33'),
(20, 'DDS00080', 'INK BLACK - V-411D', 2, 6, 2, NULL, NULL, 0.750, 2.250, NULL, 'MAT-DDS00080', 1, '2026-10-31 13:35:25', '2026-10-31 13:35:25'),
(21, 'DDS00109', 'PAA 150', 2, 6, 2, NULL, NULL, 60.000, 150.000, NULL, 'MAT-DDS00109', 1, '2026-10-31 13:36:13', '2026-10-31 13:36:13'),
(22, 'DDS00120', 'QS 100', 2, 6, 2, NULL, NULL, 10.000, 60.000, NULL, 'MAT-DDS00120', 1, '2026-10-31 13:37:25', '2026-10-31 13:37:25'),
(23, 'DDS00001', 'ACID 5', 2, 6, 2, NULL, NULL, 30.000, 60.000, NULL, 'MAT-DDS00001', 1, '2026-10-31 13:38:06', '2026-10-31 13:38:06'),
(24, 'DDS00017', 'ARMI C-09', 2, 6, 2, NULL, NULL, 25.000, 50.000, NULL, 'MAT-DDS00017', 1, '2026-10-31 13:39:12', '2026-10-31 13:39:12'),
(25, 'DDS00004', 'ACID HYDROCLORIDE', 2, 6, 2, NULL, NULL, 10.000, 70.000, NULL, 'MAT-DDS00004', 1, '2026-10-31 13:39:45', '2026-10-31 13:39:45'),
(26, 'DDS00039', 'CONLUB DRY', 2, 6, 2, NULL, NULL, 30.000, 300.000, NULL, 'MAT-DDS00039', 1, '2026-10-31 13:40:36', '2026-10-31 13:40:36'),
(27, 'DDS00084', 'IPC 100', 2, 6, 2, NULL, NULL, 30.000, 90.000, NULL, 'MAT-DDS00084', 1, '2026-10-31 13:41:13', '2026-10-31 13:41:13'),
(28, 'DDS00018', 'BELCLEANER 228', 2, 6, 2, NULL, NULL, 30.000, 60.000, NULL, 'MAT-DDS00018', 1, '2026-10-31 13:41:53', '2026-10-31 13:41:53'),
(29, 'DDS00016', 'ANTISCHALANT CHEMICAL', 2, 6, 2, NULL, NULL, 1.000, 5.000, NULL, 'MAT-DDS00016', 1, '2026-10-31 13:42:33', '2026-10-31 13:42:33'),
(30, 'CCC00007', 'HANGER BOTOL', 1, 1, 1, 1, NULL, 6000.000, 1440000.000, NULL, 'MAT-CCC00007', 1, '2026-10-31 13:46:46', '2026-10-31 13:46:46');

--
-- Indexes for dumped tables
--

--
-- Indeks untuk tabel `materials`
--
ALTER TABLE `materials`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_materials_code` (`code`),
  ADD UNIQUE KEY `uq_materials_qr` (`qr_code`),
  ADD KEY `ix_materials_name` (`name`),
  ADD KEY `ix_materials_cat` (`category_id`,`is_active`),
  ADD KEY `fk_materials_wh` (`primary_warehouse_id`),
  ADD KEY `fk_materials_unit` (`unit_id`),
  ADD KEY `fk_materials_ctype` (`container_type_id`);

--
-- AUTO_INCREMENT untuk tabel yang dibuang
--

--
-- AUTO_INCREMENT untuk tabel `materials`
--
ALTER TABLE `materials`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- Ketidakleluasaan untuk tabel pelimpahan (Dumped Tables)
--

--
-- Ketidakleluasaan untuk tabel `materials`
--
ALTER TABLE `materials`
  ADD CONSTRAINT `fk_materials_cat` FOREIGN KEY (`category_id`) REFERENCES `material_categories` (`id`),
  ADD CONSTRAINT `fk_materials_ctype` FOREIGN KEY (`container_type_id`) REFERENCES `container_types` (`id`),
  ADD CONSTRAINT `fk_materials_unit` FOREIGN KEY (`unit_id`) REFERENCES `units` (`id`),
  ADD CONSTRAINT `fk_materials_wh` FOREIGN KEY (`primary_warehouse_id`) REFERENCES `warehouses` (`id`);
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
