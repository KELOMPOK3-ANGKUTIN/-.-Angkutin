-- Jalankan sekali melalui phpMyAdmin > database angkutin_db > tab SQL.
-- Menambahkan bio dan foto profil untuk fitur halaman Profil Angkutin.
ALTER TABLE users
    ADD COLUMN bio VARCHAR(160) NULL AFTER email,
    ADD COLUMN foto_profil VARCHAR(255) NULL AFTER bio;
