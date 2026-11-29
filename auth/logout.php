<?php
session_start();

// Hapus seluruh data sesi login.
$_SESSION = [];

// Hapus cookie sesi agar sesi login benar-benar berakhir.
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();

    setcookie(
        session_name(),
        "",
        time() - 42000,
        $params["path"],
        $params["domain"],
        $params["secure"],
        $params["httponly"]
    );
}

// Hapus sesi dari server.
session_destroy();

// Setelah logout, kembalikan pengguna ke landing page publik.
header("Location: ../index.php");
exit;
?>
