-- Migrasi integrasi fitur kurir (Live Tracking + Satu Tugas Aktif) untuk Angkutin.
-- Jalankan melalui phpMyAdmin > database angkutin_db > tab SQL jika kolom tracking belum ada.
-- Catatan: Jika kolom kurir_lat / kurir_lng / lokasi_diperbarui_pada sudah ada dari dump sebelumnya,
-- lewati bagian ALTER TABLE yang sudah ada dan jalankan bagian yang belum ada saja.

ALTER TABLE pesanan
    MODIFY COLUMN status ENUM('menunggu','terkonfirm','diproses','selesai','dibatalkan','ditolak_kurir','ditolak')
        NOT NULL DEFAULT 'menunggu';

-- Tambahkan kolom tracking jika belum ada
ALTER TABLE pesanan
    ADD COLUMN IF NOT EXISTS kurir_lat DECIMAL(10,7) NULL,
    ADD COLUMN IF NOT EXISTS kurir_lng DECIMAL(10,7) NULL,
    ADD COLUMN IF NOT EXISTS lokasi_diperbarui_pada DATETIME NULL;

-- Tabel penanda satu tugas aktif per kurir
CREATE TABLE IF NOT EXISTS `kurir_tugas_aktif` (
    `kurir_id` INT NOT NULL,
    `pesanan_id` INT NOT NULL,
    `dibuat_pada` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `diperbarui_pada` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`kurir_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `kurir_tugas_aktif` (`kurir_id`, `pesanan_id`)
SELECT `kurir_id`, MAX(`id`)
FROM `pesanan`
WHERE `status` = 'diproses' AND `kurir_id` IS NOT NULL
GROUP BY `kurir_id`
ON DUPLICATE KEY UPDATE `pesanan_id` = VALUES(`pesanan_id`);
