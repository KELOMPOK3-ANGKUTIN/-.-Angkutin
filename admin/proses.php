<?php
if (!defined("ANGKUTIN_ADMIN")) {
    http_response_code(403);
    exit("Akses ditolak.");
}

/**
 * Menangani seluruh aksi POST dari dashboard admin dan melakukan redirect aman.
 */
function prosesAksiAdmin(mysqli $conn, int $adminId): void
{
    $token = $_POST["csrf_token"] ?? "";
    if (!hash_equals($_SESSION["csrf_admin"] ?? "", $token)) {
        http_response_code(403);
        exit("Permintaan tidak valid. Muat ulang halaman.");
    }

    $aksi = $_POST["aksi"] ?? "";
    $redirectPage = $_POST["redirect_page"] ?? "pesanan";
    if (!in_array($redirectPage, ["pesanan", "akun", "ulasan", "penghasilan"], true)) {
        $redirectPage = "pesanan";
    }

    $redirectQuery = trim((string) ($_POST["redirect_query"] ?? ""));
    $targetUrl = "index.php?page=" . urlencode($redirectPage);
    if ($redirectQuery !== "") {
        $targetUrl .= "&" . ltrim($redirectQuery, "&");
    }

    // 1. Tugaskan Kurir & Konfirmasi Pesanan (juga mendukung tugaskan ulang pada ditolak_kurir)
    if ($aksi === "tugaskan") {
        $pesananId = filter_input(INPUT_POST, "pesanan_id", FILTER_VALIDATE_INT);
        $kurirId = filter_input(INPUT_POST, "kurir_id", FILTER_VALIDATE_INT);

        if (!$pesananId || !$kurirId) {
            $_SESSION["flash_admin"] = [
                "jenis" => "error",
                "pesan" => "Data pesanan atau kurir tidak valid."
            ];
            header("Location: " . $targetUrl);
            exit;
        }

        $stmtKurir = mysqli_prepare(
            $conn,
            "SELECT id, username FROM users WHERE id = ? AND role = 'kurir' AND status_akun = 'aktif' LIMIT 1"
        );
        mysqli_stmt_bind_param($stmtKurir, "i", $kurirId);
        mysqli_stmt_execute($stmtKurir);
        $kurirValid = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtKurir));
        mysqli_stmt_close($stmtKurir);

        if (!$kurirValid) {
            $_SESSION["flash_admin"] = [
                "jenis" => "error",
                "pesan" => "Kurir yang dipilih tidak valid atau sedang dinonaktifkan."
            ];
            header("Location: " . $targetUrl);
            exit;
        }

        $stmtCek = mysqli_prepare($conn, "SELECT status, tanggal_angkut FROM pesanan WHERE id = ? LIMIT 1");
        mysqli_stmt_bind_param($stmtCek, "i", $pesananId);
        mysqli_stmt_execute($stmtCek);
        $pesanan = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCek));
        mysqli_stmt_close($stmtCek);

        if (!$pesanan) {
            $_SESSION["flash_admin"] = [
                "jenis" => "error",
                "pesan" => "Pesanan tidak ditemukan."
            ];
        } elseif (in_array($pesanan["status"], ["selesai", "dibatalkan"], true)) {
            $_SESSION["flash_admin"] = [
                "jenis" => "error",
                "pesan" => "Pesanan yang sudah selesai atau dibatalkan tidak bisa ditugaskan."
            ];
        } else {
            // Cek apakah kurir sudah memiliki tugas aktif lain pada tanggal angkut yang sama.
            $stmtBentrok = mysqli_prepare(
                $conn,
                "SELECT p.id
                 FROM pesanan p
                 INNER JOIN users u ON p.kurir_id = u.id
                 WHERE p.kurir_id = ?
                   AND p.tanggal_angkut = ?
                   AND p.id <> ?
                   AND p.status IN ('menunggu', 'terkonfirm', 'diproses')
                   AND p.tanggal_angkut >= CURDATE()
                   AND u.role = 'kurir'
                   AND u.status_akun = 'aktif'
                 LIMIT 1"
            );
            mysqli_stmt_bind_param($stmtBentrok, "isi", $kurirId, $pesanan["tanggal_angkut"], $pesananId);
            mysqli_stmt_execute($stmtBentrok);
            $bentrok = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtBentrok));
            mysqli_stmt_close($stmtBentrok);

            if ($bentrok) {
                $_SESSION["flash_admin"] = [
                    "jenis" => "error",
                    "pesan" => "Kurir " . $kurirValid["username"] . " sudah memiliki pesanan #" . $bentrok["id"] . " pada tanggal angkut " . $pesanan["tanggal_angkut"] . ". Pilih kurir lain."
                ];
                header("Location: " . $targetUrl);
                exit;
            }

            // Jika status masih menunggu atau ditolak_kurir, naikkan ke terkonfirm.
            $statusBaru = in_array($pesanan["status"], ["menunggu", "ditolak_kurir"], true)
                ? "terkonfirm"
                : $pesanan["status"];

            $stmtUpdate = mysqli_prepare(
                $conn,
                "UPDATE pesanan
                 SET kurir_id = ?,
                     status = ?,
                     alasan_penolakan = NULL,
                     dibatalkan_oleh = NULL
                 WHERE id = ?"
            );
            mysqli_stmt_bind_param($stmtUpdate, "isi", $kurirId, $statusBaru, $pesananId);

            if (mysqli_stmt_execute($stmtUpdate)) {
                $_SESSION["flash_admin"] = [
                    "jenis" => "success",
                    "pesan" => "Pesanan #" . $pesananId . " berhasil dikonfirmasi dan ditugaskan ke kurir " . $kurirValid["username"] . "."
                ];
            } else {
                $_SESSION["flash_admin"] = [
                    "jenis" => "error",
                    "pesan" => "Penugasan kurir gagal disimpan."
                ];
            }
            mysqli_stmt_close($stmtUpdate);
        }

        header("Location: " . $targetUrl);
        exit;
    }

    // 2. Tolak / Batalkan Pesanan oleh Admin
    if ($aksi === "tolak_admin") {
        $pesananId = filter_input(INPUT_POST, "pesanan_id", FILTER_VALIDATE_INT);
        $alasan = trim($_POST["alasan_penolakan"] ?? "");

        if (!$pesananId) {
            $_SESSION["flash_admin"] = [
                "jenis" => "error",
                "pesan" => "ID pesanan tidak valid."
            ];
        } elseif ($alasan === "") {
            $_SESSION["flash_admin"] = [
                "jenis" => "error",
                "pesan" => "Alasan penolakan pesanan wajib diisi."
            ];
        } else {
            $stmtCek = mysqli_prepare($conn, "SELECT status FROM pesanan WHERE id = ? LIMIT 1");
            mysqli_stmt_bind_param($stmtCek, "i", $pesananId);
            mysqli_stmt_execute($stmtCek);
            $pesanan = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCek));
            mysqli_stmt_close($stmtCek);

            if (!$pesanan) {
                $_SESSION["flash_admin"] = [
                    "jenis" => "error",
                    "pesan" => "Pesanan tidak ditemukan."
                ];
            } elseif ($pesanan["status"] === "selesai") {
                $_SESSION["flash_admin"] = [
                    "jenis" => "error",
                    "pesan" => "Pesanan yang sudah selesai tidak dapat ditolak."
                ];
            } elseif ($pesanan["status"] === "dibatalkan") {
                $_SESSION["flash_admin"] = [
                    "jenis" => "error",
                    "pesan" => "Pesanan tersebut sudah berstatus dibatalkan."
                ];
            } else {
                $stmtTolak = mysqli_prepare(
                    $conn,
                    "UPDATE pesanan
                     SET status = 'dibatalkan',
                         dibatalkan_oleh = 'admin',
                         alasan_penolakan = ?
                     WHERE id = ?"
                );
                mysqli_stmt_bind_param($stmtTolak, "si", $alasan, $pesananId);
                if (mysqli_stmt_execute($stmtTolak)) {
                    $_SESSION["flash_admin"] = [
                        "jenis" => "success",
                        "pesan" => "Pesanan #" . $pesananId . " berhasil ditolak/dibatalkan."
                    ];
                } else {
                    $_SESSION["flash_admin"] = [
                        "jenis" => "error",
                        "pesan" => "Gagal membatalkan pesanan."
                    ];
                }
                mysqli_stmt_close($stmtTolak);
            }
        }

        header("Location: " . $targetUrl);
        exit;
    }

    // 3. Aktifkan / Nonaktifkan Akun User & Kurir
    if ($aksi === "toggle_akun") {
        $targetUserId = filter_input(INPUT_POST, "target_user_id", FILTER_VALIDATE_INT);

        if (!$targetUserId || $targetUserId === $adminId) {
            $_SESSION["flash_admin"] = [
                "jenis" => "error",
                "pesan" => "Akun tidak valid atau tidak dapat mengubah status akun Anda sendiri."
            ];
            header("Location: " . $targetUrl);
            exit;
        }

        $stmtUser = mysqli_prepare(
            $conn,
            "SELECT id, username, role, status_akun FROM users WHERE id = ? AND role IN ('pelanggan', 'kurir') LIMIT 1"
        );
        mysqli_stmt_bind_param($stmtUser, "i", $targetUserId);
        mysqli_stmt_execute($stmtUser);
        $targetUser = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtUser));
        mysqli_stmt_close($stmtUser);

        if (!$targetUser) {
            $_SESSION["flash_admin"] = [
                "jenis" => "error",
                "pesan" => "Akun pelanggan atau kurir tidak ditemukan."
            ];
        } else {
            $statusBaru = ($targetUser["status_akun"] === "aktif") ? "nonaktif" : "aktif";
            $stmtUpd = mysqli_prepare(
                $conn,
                "UPDATE users SET status_akun = ? WHERE id = ? AND role IN ('pelanggan', 'kurir')"
            );
            mysqli_stmt_bind_param($stmtUpd, "si", $statusBaru, $targetUserId);
            if (mysqli_stmt_execute($stmtUpd)) {
                $ket = ($statusBaru === "nonaktif") ? "dinonaktifkan" : "diaktifkan kembali";
                $_SESSION["flash_admin"] = [
                    "jenis" => "success",
                    "pesan" => "Akun " . $targetUser["username"] . " (" . $targetUser["role"] . ") berhasil " . $ket . "."
                ];
            } else {
                $_SESSION["flash_admin"] = [
                    "jenis" => "error",
                    "pesan" => "Gagal memperbarui status akun."
                ];
            }
            mysqli_stmt_close($stmtUpd);
        }

        header("Location: " . $targetUrl);
        exit;
    }

    // 4. Hapus Akun User & Kurir secara permanen
    if ($aksi === "hapus_akun") {
        $targetUserId = filter_input(INPUT_POST, "target_user_id", FILTER_VALIDATE_INT);

        if (!$targetUserId || $targetUserId === $adminId) {
            $_SESSION["flash_admin"] = [
                "jenis" => "error",
                "pesan" => "Akun tidak valid atau tidak dapat menghapus akun Anda sendiri."
            ];
            header("Location: " . $targetUrl);
            exit;
        }

        $stmtUser = mysqli_prepare(
            $conn,
            "SELECT id, username, role FROM users WHERE id = ? AND role IN ('pelanggan', 'kurir') LIMIT 1"
        );
        mysqli_stmt_bind_param($stmtUser, "i", $targetUserId);
        mysqli_stmt_execute($stmtUser);
        $targetUser = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtUser));
        mysqli_stmt_close($stmtUser);

        if (!$targetUser) {
            $_SESSION["flash_admin"] = [
                "jenis" => "error",
                "pesan" => "Akun pelanggan atau kurir tidak ditemukan."
            ];
            header("Location: " . $targetUrl);
            exit;
        }

        mysqli_begin_transaction($conn);
        try {
            if ($targetUser["role"] === "kurir") {
                $stmtLepasKurir = mysqli_prepare(
                    $conn,
                    "UPDATE pesanan SET kurir_id = NULL WHERE kurir_id = ?"
                );
                mysqli_stmt_bind_param($stmtLepasKurir, "i", $targetUserId);
                mysqli_stmt_execute($stmtLepasKurir);
                mysqli_stmt_close($stmtLepasKurir);
            }

            $stmtDel = mysqli_prepare(
                $conn,
                "DELETE FROM users WHERE id = ? AND role IN ('pelanggan', 'kurir')"
            );
            mysqli_stmt_bind_param($stmtDel, "i", $targetUserId);
            mysqli_stmt_execute($stmtDel);
            $affected = mysqli_stmt_affected_rows($stmtDel);
            mysqli_stmt_close($stmtDel);

            if ($affected !== 1) {
                throw new Exception("Akun gagal dihapus.");
            }

            mysqli_commit($conn);
            $_SESSION["flash_admin"] = [
                "jenis" => "success",
                "pesan" => "Akun " . $targetUser["username"] . " (" . $targetUser["role"] . ") berhasil dihapus permanen."
            ];
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            $_SESSION["flash_admin"] = [
                "jenis" => "error",
                "pesan" => "Gagal menghapus akun: " . $e->getMessage()
            ];
        }

        header("Location: " . $targetUrl);
        exit;
    }

    // 5. Hapus Ulasan Pelanggan
    if ($aksi === "hapus_ulasan") {
        $ulasanId = filter_input(INPUT_POST, "ulasan_id", FILTER_VALIDATE_INT);

        if (!$ulasanId) {
            $_SESSION["flash_admin"] = [
                "jenis" => "error",
                "pesan" => "ID ulasan tidak valid."
            ];
        } else {
            $stmtDelUlasan = mysqli_prepare($conn, "DELETE FROM ulasan WHERE id = ?");
            mysqli_stmt_bind_param($stmtDelUlasan, "i", $ulasanId);
            mysqli_stmt_execute($stmtDelUlasan);
            $berhasil = mysqli_stmt_affected_rows($stmtDelUlasan) === 1;
            mysqli_stmt_close($stmtDelUlasan);

            $_SESSION["flash_admin"] = [
                "jenis" => $berhasil ? "success" : "error",
                "pesan" => $berhasil ? "Ulasan pelanggan berhasil dihapus." : "Ulasan tidak ditemukan."
            ];
        }

        header("Location: " . $targetUrl);
        exit;
    }

    $_SESSION["flash_admin"] = [
        "jenis" => "error",
        "pesan" => "Aksi tidak dikenali."
    ];
    header("Location: " . $targetUrl);
    exit;
}
