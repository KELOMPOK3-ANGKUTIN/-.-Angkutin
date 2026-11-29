<?php
session_start();
require_once "../koneksi.php";

function kembali($pesan) {
    $_SESSION["flash_pesanan"] = $pesan;
    header("Location: saya.php");
    exit;
}

// Auth checks
if (!isset($_SESSION["user_id"]) || ($_SESSION["role"] ?? "") !== "pelanggan") {
    header("Location: ../auth/Form%20login.php");
    exit;
}
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    exit("Metode tidak diizinkan.");
}

// CSRF check
$token = $_POST["csrf_token"] ?? "";
if (empty($_SESSION["csrf_pesanan_saya"]) || !hash_equals($_SESSION["csrf_pesanan_saya"], $token)) {
    kembali("Permintaan tidak valid. Muat ulang halaman dan coba lagi.");
}

$pesananId = filter_input(INPUT_POST, "pesanan_id", FILTER_VALIDATE_INT);
if (!$pesananId) {
    kembali("ID pesanan tidak valid.");
}

$user_id = (int) $_SESSION["user_id"];

// Verify ownership & status
$stmt = mysqli_prepare($conn, "SELECT id, status FROM pesanan WHERE id = ? AND user_id = ? LIMIT 1");
mysqli_stmt_bind_param($stmt, "ii", $pesananId, $user_id);
mysqli_stmt_execute($stmt);
$pesanan = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);

if (!$pesanan) {
    kembali("Pesanan tidak ditemukan.");
}

if ($pesanan["status"] !== "menunggu") {
    kembali("Hanya pesanan dengan status 'Menunggu' yang dapat dibatalkan.");
}

// Cancel the order
$update = mysqli_prepare($conn, "UPDATE pesanan SET status = 'dibatalkan', alasan_penolakan = 'Dibatalkan oleh pelanggan' WHERE id = ? AND user_id = ?");
mysqli_stmt_bind_param($update, "ii", $pesananId, $user_id);

if (mysqli_stmt_execute($update)) {
    mysqli_stmt_close($update);
    mysqli_close($conn);
    kembali("Pesanan #" . $pesananId . " berhasil dibatalkan.");
}

mysqli_stmt_close($update);
mysqli_close($conn);
kembali("Gagal membatalkan pesanan. Silakan coba lagi.");
