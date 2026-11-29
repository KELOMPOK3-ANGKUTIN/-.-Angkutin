-- Migrasi Live Tracking Kurir Angkutin (MySQL 8.x / MariaDB).
-- Jalankan sekali melalui phpMyAdmin > database angkutin_db > tab SQL.
-- Script ini TIDAK menghapus tabel, kolom, maupun data pesanan yang sudah ada.

ALTER TABLE pesanan
    ADD COLUMN kurir_lat DECIMAL(10,7) NULL,
    ADD COLUMN kurir_lng DECIMAL(10,7) NULL,
    ADD COLUMN lokasi_diperbarui_pada DATETIME NULL;
