<?php
/**
 * Skrip terjadwal (CLI / Task Scheduler) untuk memperbarui pesanan yang
 * tanggal pengangkutannya sudah terlewat (WIB) menjadi Pesanan Gagal.
 *
 * Contoh perintah Windows Task Scheduler:
 * C:\xampp\php\php.exe C:\xampp\htdocs\angkutin_baru\cron_pesanan_gagal.php
 */

if (PHP_SAPI !== "cli") {
    $remoteAddr = $_SERVER["REMOTE_ADDR"] ?? "";
    if (!in_array($remoteAddr, ["127.0.0.1", "::1"], true)) {
        http_response_code(403);
        exit("Akses ditolak. Skrip ini hanya untuk dijalankan secara terjadwal di server.");
    }
}

require_once __DIR__ . "/koneksi.php";
require_once __DIR__ . "/includes/pesanan_otomatis.php";

$jumlahDiubah = prosesPesananKedaluwarsa($conn);
mysqli_close($conn);

$waktuWib = date("Y-m-d H:i:s") . " WIB";
$barisLog = "[" . $waktuWib . "] Pemeriksaan selesai. Pesanan diubah menjadi gagal: " . $jumlahDiubah . PHP_EOL;

$logDir = __DIR__ . "/logs";
if (!is_dir($logDir)) {
    @mkdir($logDir, 0755, true);
}
@file_put_contents($logDir . "/pesanan_gagal.log", $barisLog, FILE_APPEND);

if (PHP_SAPI === "cli") {
    echo $barisLog;
} else {
    header("Content-Type: text/plain; charset=utf-8");
    echo $barisLog;
}
