<?php
// ========================================================
// ENDPOINT LIVE TRACKING KURIR
// Hanya menerima koordinat GPS asli dari browser kurir yang
// sedang menjalankan tugas berstatus diproses.
// ========================================================
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . "/../koneksi.php";

// Endpoint ini selalu membalas JSON. Matikan exception mysqli agar statement
// yang gagal (misalnya migrasi belum dijalankan) bisa diterima oleh pastikan_stmt.
mysqli_report(MYSQLI_REPORT_OFF);

header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");

function kirim_json($data, $kode = 200) {
    http_response_code($kode);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!isset($_SESSION["user_id"])) {
    kirim_json(["ok" => false, "pesan" => "Belum login."], 401);
}

$user_id = (int) $_SESSION["user_id"];

$stmtRole = mysqli_prepare(
    $conn,
    "SELECT username, role FROM users WHERE id = ?"
);
mysqli_stmt_bind_param($stmtRole, "i", $user_id);
mysqli_stmt_execute($stmtRole);
$resultRole = mysqli_stmt_get_result($stmtRole);
$akun = mysqli_fetch_assoc($resultRole);
mysqli_stmt_close($stmtRole);

if (!$akun) {
    kirim_json(["ok" => false, "pesan" => "Akun tidak ditemukan."], 403);
}

$role = $akun["role"];
$aksi = $_GET["action"] ?? "";

function csrf_valid($role) {
    $token = $_POST["csrf_token"]
        ?? $_GET["csrf_token"]
        ?? $_SERVER["HTTP_X_CSRF_TOKEN"]
        ?? "";

    $kunci = $role === "admin" ? "csrf_admin" : "csrf_kurir";

    if (empty($_SESSION[$kunci])) {
        return false;
    }

    return hash_equals((string) $_SESSION[$kunci], (string) $token);
}

function pastikan_tracking_kolom($conn) {
    $res = mysqli_query($conn, "SHOW COLUMNS FROM pesanan LIKE 'kurir_lat'");
    if ($res && mysqli_num_rows($res) === 0) {
        mysqli_query(
            $conn,
            "ALTER TABLE pesanan
             ADD COLUMN kurir_lat DECIMAL(10,7) NULL,
             ADD COLUMN kurir_lng DECIMAL(10,7) NULL,
             ADD COLUMN lokasi_diperbarui_pada DATETIME NULL"
        );
    }
}

pastikan_tracking_kolom($conn);

function pastikan_stmt($stmt, $conn = null) {
    if (!$stmt) {
        $detail = $conn ? (" (" . mysqli_error($conn) . ")") : "";
        kirim_json([
            "ok" => false,
            "pesan" => "Fitur tracking belum siap. Jalankan database_tracking.sql melalui phpMyAdmin." . $detail
        ], 500);
    }
}

// --------------------------------------------------------
// SIMPAN KOORDINAT TERBARU (KURIR SAJA)
// --------------------------------------------------------
if ($aksi === "update") {

    if ($_SERVER["REQUEST_METHOD"] !== "POST") {
        kirim_json(["ok" => false, "pesan" => "Metode tidak diizinkan."], 405);
    }

    if ($role !== "kurir") {
        kirim_json(["ok" => false, "pesan" => "Akses ditolak."], 403);
    }

    if (!csrf_valid($role)) {
        kirim_json(["ok" => false, "pesan" => "Token keamanan tidak valid."], 403);
    }

    $pesanan_id = filter_var(
        $_POST["pesanan_id"] ?? null,
        FILTER_VALIDATE_INT
    );
    $lat = $_POST["lat"] ?? "";
    $lng = $_POST["lng"] ?? "";

    if (!$pesanan_id || !is_numeric($lat) || !is_numeric($lng)) {
        kirim_json(["ok" => false, "pesan" => "Koordinat tidak valid."], 400);
    }

    $lat = (float) $lat;
    $lng = (float) $lng;

    if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
        kirim_json(["ok" => false, "pesan" => "Rentang koordinat tidak valid."], 400);
    }

    // Pastikan tugas masih aktif dan benar milik kurir yang login.
    $stmtTugas = mysqli_prepare(
        $conn,
        "SELECT id FROM pesanan
         WHERE kurir_id = ? AND status = 'diproses'
         ORDER BY id DESC
         LIMIT 1"
    );
    pastikan_stmt($stmtTugas);

    mysqli_stmt_bind_param($stmtTugas, "i", $user_id);
    mysqli_stmt_execute($stmtTugas);
    $resultTugas = mysqli_stmt_get_result($stmtTugas);
    $tugas = mysqli_fetch_assoc($resultTugas);
    mysqli_stmt_close($stmtTugas);

    if (!$tugas || (int) $tugas["id"] !== $pesanan_id) {
        kirim_json([
            "ok" => false,
            "pesan" => "Tugas tidak aktif atau bukan milik kamu."
        ], 403);
    }

    $stmtUpdate = mysqli_prepare(
        $conn,
        "UPDATE pesanan
         SET kurir_lat = ?, kurir_lng = ?, lokasi_diperbarui_pada = NOW()
         WHERE id = ? AND kurir_id = ? AND status = 'diproses'"
    );
    pastikan_stmt($stmtUpdate);

    mysqli_stmt_bind_param(
        $stmtUpdate,
        "ddii",
        $lat,
        $lng,
        $pesanan_id,
        $user_id
    );
    mysqli_stmt_execute($stmtUpdate);

    // affected_rows bisa bernilai 0 bila koordinat dan waktu masih sama,
    // jadi yang diperiksa adalah error eksekusi statement.
    $gagalUpdate = mysqli_stmt_errno($stmtUpdate) !== 0;
    mysqli_stmt_close($stmtUpdate);

    if ($gagalUpdate) {
        kirim_json(["ok" => false, "pesan" => "Lokasi gagal disimpan."], 500);
    }

    $stmtWaktu = mysqli_prepare(
        $conn,
        "SELECT lokasi_diperbarui_pada FROM pesanan WHERE id = ?"
    );
    pastikan_stmt($stmtWaktu);

    mysqli_stmt_bind_param($stmtWaktu, "i", $pesanan_id);
    mysqli_stmt_execute($stmtWaktu);
    $resultWaktu = mysqli_stmt_get_result($stmtWaktu);
    $dataWaktu = mysqli_fetch_assoc($resultWaktu);
    mysqli_stmt_close($stmtWaktu);

    kirim_json([
        "ok" => true,
        "pesan" => "Lokasi diperbarui.",
        "waktu" => $dataWaktu["lokasi_diperbarui_pada"] ?? null
    ]);
}

// --------------------------------------------------------
// AMBIL KOORDINAT (KURIR OWN / ADMIN ALL)
// --------------------------------------------------------
if ($aksi === "get" || $aksi === "get_all") {

    if ($_SERVER["REQUEST_METHOD"] !== "GET") {
        kirim_json(["ok" => false, "pesan" => "Metode tidak diizinkan."], 405);
    }

    if (!in_array($role, ["kurir", "admin"], true)) {
        kirim_json(["ok" => false, "pesan" => "Akses ditolak."], 403);
    }

    if (!csrf_valid($role)) {
        kirim_json(["ok" => false, "pesan" => "Token keamanan tidak valid."], 403);
    }

    if ($role === "admin") {

        $stmtAdmin = mysqli_prepare(
            $conn,
            "SELECT
                p.id,
                p.nama_pelanggan,
                p.kendaraan,
                p.kurir_lat,
                p.kurir_lng,
                p.lokasi_diperbarui_pada,
                u.username AS username_kurir
             FROM pesanan p
             INNER JOIN users u ON p.kurir_id = u.id
             INNER JOIN (
                 SELECT kurir_id, MAX(id) AS id_aktif
                 FROM pesanan
                 WHERE status = 'diproses'
                 GROUP BY kurir_id
             ) aktif
                 ON aktif.kurir_id = p.kurir_id
                 AND aktif.id_aktif = p.id
             WHERE p.status = 'diproses'
               AND p.kurir_lat IS NOT NULL
               AND p.kurir_lng IS NOT NULL
             ORDER BY p.lokasi_diperbarui_pada DESC"
        );
        pastikan_stmt($stmtAdmin);

        mysqli_stmt_execute($stmtAdmin);
        $resultAdmin = mysqli_stmt_get_result($stmtAdmin);

        $data = [];
        while ($baris = mysqli_fetch_assoc($resultAdmin)) {
            $data[] = [
                "id" => (int) $baris["id"],
                "pelanggan" => $baris["nama_pelanggan"],
                "kendaraan" => $baris["kendaraan"],
                "kurir" => $baris["username_kurir"],
                "lat" => (float) $baris["kurir_lat"],
                "lng" => (float) $baris["kurir_lng"],
                "waktu" => $baris["lokasi_diperbarui_pada"]
            ];
        }
        mysqli_stmt_close($stmtAdmin);

        kirim_json(["ok" => true, "data" => $data]);
    }

    // Kurir hanya boleh membaca lokasi tugas aktif miliknya sendiri.
    $pesanan_id = filter_var(
        $_GET["pesanan_id"] ?? null,
        FILTER_VALIDATE_INT
    );

    if (!$pesanan_id) {
        kirim_json(["ok" => false, "pesan" => "ID pesanan tidak valid."], 400);
    }

    $stmtKurir = mysqli_prepare(
        $conn,
        "SELECT id, kurir_lat, kurir_lng, lokasi_diperbarui_pada
         FROM pesanan
         WHERE kurir_id = ? AND status = 'diproses'
         ORDER BY id DESC
         LIMIT 1"
    );
    pastikan_stmt($stmtKurir);

    mysqli_stmt_bind_param($stmtKurir, "i", $user_id);
    mysqli_stmt_execute($stmtKurir);
    $resultKurir = mysqli_stmt_get_result($stmtKurir);
    $dataKurir = mysqli_fetch_assoc($resultKurir);
    mysqli_stmt_close($stmtKurir);

    if (!$dataKurir || (int) $dataKurir["id"] !== $pesanan_id) {
        kirim_json([
            "ok" => false,
            "pesan" => "Tugas tidak aktif atau bukan milik kamu."
        ], 403);
    }

    kirim_json([
        "ok" => true,
        "data" => [
            "id" => (int) $dataKurir["id"],
            "lat" => $dataKurir["kurir_lat"] === null
                ? null : (float) $dataKurir["kurir_lat"],
            "lng" => $dataKurir["kurir_lng"] === null
                ? null : (float) $dataKurir["kurir_lng"],
            "waktu" => $dataKurir["lokasi_diperbarui_pada"]
        ]
    ]);
}

kirim_json(["ok" => false, "pesan" => "Aksi tidak dikenali."], 400);
