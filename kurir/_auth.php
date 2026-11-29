<?php
// ========================================================
// Guard, helper, dan CSRF untuk seluruh halaman kurir.
// ========================================================
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . "/../koneksi.php";

if (!isset($_SESSION["user_id"])) {
    header("Location: ../auth/Form%20login.php");
    exit;
}

$user_id = (int) $_SESSION["user_id"];

$stmtAuth = mysqli_prepare(
    $conn,
    "SELECT username, email, role, status_akun, foto_profil FROM users WHERE id = ? LIMIT 1"
);
mysqli_stmt_bind_param($stmtAuth, "i", $user_id);
mysqli_stmt_execute($stmtAuth);
$resultAuth = mysqli_stmt_get_result($stmtAuth);
$user = mysqli_fetch_assoc($resultAuth);
mysqli_stmt_close($stmtAuth);

if (!$user || $user["role"] !== "kurir") {
    http_response_code(403);
    exit("Akses ditolak. Halaman ini khusus kurir.");
}

if (($user["status_akun"] ?? "aktif") !== "aktif") {
    $_SESSION = [];
    session_destroy();
    http_response_code(403);
    exit("Akun kurir Anda sedang dinonaktifkan oleh admin.");
}

if (empty($_SESSION["csrf_kurir"])) {
    $_SESSION["csrf_kurir"] = bin2hex(random_bytes(32));
}

function e($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8");
}

function flash_kurir($jenis, $pesan) {
    $_SESSION["flash_kurir"] = [
        "jenis" => $jenis,
        "pesan" => $pesan
    ];
}

function csrf_kurir_field() {
    return '<input type="hidden" name="csrf_token" value="'
        . e($_SESSION["csrf_kurir"]) . '">';
}

function tampilkan_flash_kurir() {
    $flash = $_SESSION["flash_kurir"] ?? null;
    unset($_SESSION["flash_kurir"]);

    if ($flash): ?>
        <div class="notice <?= e($flash["jenis"]) ?>" role="status">
            <?= e($flash["pesan"]) ?>
        </div>
    <?php endif;
}
