-- Migrasi database untuk fitur Dashboard Admin Angkutin:
-- 1. Status aktif/nonaktif akun pada tabel users
-- 2. Pemisahan status pesanan (terkonfirm, ditolak_kurir) & alasan penolakan
-- 3. Mengubah FK pesanan.user_id menjadi ON DELETE SET NULL agar riwayat pesanan & penghasilan tetap aman saat akun dihapus

ALTER TABLE users
    ADD COLUMN status_akun ENUM('aktif','nonaktif') NOT NULL DEFAULT 'aktif' AFTER role;

ALTER TABLE pesanan
    DROP FOREIGN KEY fk_pesanan_user;

ALTER TABLE pesanan
    MODIFY COLUMN user_id INT(11) NULL,
    MODIFY COLUMN status ENUM('menunggu','terkonfirm','diproses','selesai','dibatalkan','ditolak_kurir') NOT NULL DEFAULT 'menunggu',
    ADD COLUMN alasan_penolakan TEXT NULL AFTER status,
    ADD COLUMN dibatalkan_oleh ENUM('admin','kurir') NULL AFTER alasan_penolakan;

ALTER TABLE pesanan
    ADD CONSTRAINT fk_pesanan_user
    FOREIGN KEY (user_id) REFERENCES users (id)
    ON DELETE SET NULL
    ON UPDATE CASCADE;

-- Sinkronisasi pesanan lama yang sudah ditugaskan kurir namun masih berstatus menunggu
UPDATE pesanan
SET status = 'terkonfirm'
WHERE status = 'menunggu' AND kurir_id IS NOT NULL;
