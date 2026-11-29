<?php
// ========================================================
// Helper Otomatisasi Pesanan Kedaluwarsa (WIB) & Klasifikasi Status Batal
// ========================================================

if (!function_exists("prosesPesananKedaluwarsa")) {
    /**
     * Mengubah pesanan berstatus 'menunggu' atau 'terkonfirm' yang tanggal
     * pengangkutannya sudah terlewat dari hari ini (WIB) menjadi Gagal
     * (disimpan sebagai status 'dibatalkan' dengan keterangan khusus sistem).
     * Idempoten dan aman dijalankan berulang kali di dalam transaksi.
     */
    function prosesPesananKedaluwarsa(mysqli $conn): int
    {
        date_default_timezone_set("Asia/Jakarta");
        $hariIniWib = date("Y-m-d");
        $alasanGagal = "Pesanan gagal: tanggal pengangkutan telah terlewat.";

        mysqli_begin_transaction($conn);
        try {
            $stmt = mysqli_prepare(
                $conn,
                "UPDATE pesanan
                 SET status = 'dibatalkan',
                     dibatalkan_oleh = NULL,
                     alasan_penolakan = ?
                 WHERE tanggal_angkut < ?
                   AND status IN ('menunggu', 'terkonfirm')"
            );

            if (!$stmt) {
                throw new RuntimeException("Gagal menyiapkan query otomatisasi pesanan gagal.");
            }

            mysqli_stmt_bind_param($stmt, "ss", $alasanGagal, $hariIniWib);
            mysqli_stmt_execute($stmt);
            $jumlahDiubah = mysqli_stmt_affected_rows($stmt);
            mysqli_stmt_close($stmt);

            mysqli_commit($conn);
            return max(0, (int) $jumlahDiubah);
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            return 0;
        }
    }
}

if (!function_exists("tentukanSumberPembatalan")) {
    /**
     * Membedakan penyebab pesanan gagal / dibatalkan agar tampil jelas di
     * Admin, Kurir, Pesanan Saya, dan Invoice.
     *
     * @return array{kategori:string, label:string, sumber:string, keterangan:string}
     */
    function tentukanSumberPembatalan(array $pesanan): array
    {
        $status = (string) ($pesanan["status"] ?? "");
        $oleh = (string) ($pesanan["dibatalkan_oleh"] ?? "");
        $alasan = trim((string) ($pesanan["alasan_penolakan"] ?? ""));

        if ($status === "ditolak_kurir" || $status === "ditolak" || $oleh === "kurir") {
            return [
                "kategori" => "kurir",
                "label" => "Ditolak Kurir",
                "sumber" => "Kurir",
                "keterangan" => $alasan !== "" ? $alasan : "Pesanan ditolak oleh kurir."
            ];
        }

        if ($status === "dibatalkan" && stripos($alasan, "Pesanan gagal:") === 0) {
            return [
                "kategori" => "gagal_sistem",
                "label" => "Pesanan Gagal",
                "sumber" => "Otomatis Sistem (Tanggal Terlewat)",
                "keterangan" => "Pesanan gagal karena tanggal pengangkutan telah terlewat."
            ];
        }

        if (
            $status === "dibatalkan"
            && ($oleh === "pelanggan" || stripos($alasan, "Dibatalkan oleh pelanggan") === 0)
        ) {
            return [
                "kategori" => "pelanggan",
                "label" => "Pesanan Dibatalkan",
                "sumber" => "Pelanggan",
                "keterangan" => $alasan !== "" ? $alasan : "Dibatalkan oleh pelanggan."
            ];
        }

        if ($status === "dibatalkan" && $oleh === "admin") {
            return [
                "kategori" => "admin",
                "label" => "Batal (Admin)",
                "sumber" => "Admin",
                "keterangan" => $alasan !== "" ? $alasan : "Pesanan dibatalkan oleh admin."
            ];
        }

        return [
            "kategori" => "lainnya",
            "label" => "Pesanan Dibatalkan",
            "sumber" => "Admin / Sistem",
            "keterangan" => $alasan !== "" ? $alasan : "Pesanan dibatalkan."
        ];
    }
}

if (!function_exists("buatLinkWhatsAppAdmin")) {
    /**
     * Membuat tautan WhatsApp Admin Angkutin (089631707900 -> 6289631707900)
     * dengan pesan otomatis sesuai data pesanan pelanggan.
     */
    function buatLinkWhatsAppAdmin(array $pesanan, string $statusTeks): string
    {
        $nomorWaAdmin = "6289631707900";
        $idPesanan = (int) ($pesanan["id"] ?? 0);
        $namaPelanggan = trim((string) ($pesanan["nama_pelanggan"] ?? "-"));
        $tglAngkut = !empty($pesanan["tanggal_angkut"])
            ? date("d M Y", strtotime($pesanan["tanggal_angkut"]))
            : "-";

        $pesan = "Halo Admin Angkutin, saya ingin menanyakan pesanan saya.\n\n"
            . "Nomor Pesanan: #" . $idPesanan . "\n"
            . "Nama Pelanggan: " . $namaPelanggan . "\n"
            . "Status Pesanan: " . $statusTeks . "\n"
            . "Tanggal Pengangkutan: " . $tglAngkut . "\n\n"
            . "Mohon bantuannya untuk memberikan informasi lebih lanjut. Terima kasih.";

        return "https://wa.me/" . $nomorWaAdmin . "?text=" . rawurlencode($pesan);
    }
}
