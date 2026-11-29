<?php
require_once __DIR__ . "/_auth.php";
require_once __DIR__ . "/_layout.php";
require_once __DIR__ . "/../includes/pesanan_otomatis.php";

// Pastikan pesanan kedaluwarsa otomatis diperbarui sebelum aksi maupun tampilan daftar.
prosesPesananKedaluwarsa($conn);

// Notifikasi pembatasan satu tugas aktif.
$pesanTugasAktif =
    "Selesaikan tugas yang sedang berjalan terlebih dahulu sebelum mengambil tugas baru.";

// ========================================================
// PROSES AKSI KURIR
// ========================================================
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_kurir"], $token)) {
        exit("Permintaan tidak valid. Silakan muat ulang halaman.");
    }

    $pesanan_id = filter_input(
        INPUT_POST,
        "pesanan_id",
        FILTER_VALIDATE_INT
    );

    $aksi = $_POST["aksi"] ?? "";

    if (!$pesanan_id) {
        flash_kurir("error", "ID pesanan tidak valid.");
        header("Location: index.php");
        exit;
    }

    // Pastikan pesanan ditugaskan kepada kurir yang login.
    $stmtCek = mysqli_prepare(
        $conn,
        "SELECT id, status
         FROM pesanan
         WHERE id = ? AND kurir_id = ?"
    );

    mysqli_stmt_bind_param($stmtCek, "ii", $pesanan_id, $user_id);
    mysqli_stmt_execute($stmtCek);
    $resultCek = mysqli_stmt_get_result($stmtCek);
    $pesanan = mysqli_fetch_assoc($resultCek);
    mysqli_stmt_close($stmtCek);

    if (!$pesanan) {
        flash_kurir("error", "Pesanan tidak ditemukan atau bukan tugas kamu.");
        header("Location: index.php");
        exit;
    }

    // ====================================
    // 3A. MULAI PROSES PESANAN
    // ====================================
    if ($aksi === "mulai") {

        mysqli_begin_transaction($conn);

        try {
            $stmtKunci = mysqli_prepare(
                $conn,
                "SELECT id FROM users WHERE id = ? FOR UPDATE"
            );

            if (!$stmtKunci) {
                throw new Exception("Kunci akun kurir gagal disiapkan.");
            }

            mysqli_stmt_bind_param($stmtKunci, "i", $user_id);
            mysqli_stmt_execute($stmtKunci);
            $resultKunci = mysqli_stmt_get_result($stmtKunci);
            $akunKunci = mysqli_fetch_assoc($resultKunci);
            mysqli_stmt_close($stmtKunci);

            if (!$akunKunci) {
                throw new Exception("Akun kurir tidak ditemukan.");
            }

            $stmtCekKunci = mysqli_prepare(
                $conn,
                "SELECT status, tanggal_angkut
                 FROM pesanan
                 WHERE id = ? AND kurir_id = ?
                 FOR UPDATE"
            );
            mysqli_stmt_bind_param($stmtCekKunci, "ii", $pesanan_id, $user_id);
            mysqli_stmt_execute($stmtCekKunci);
            $resultCekKunci = mysqli_stmt_get_result($stmtCekKunci);
            $pesananKunci = mysqli_fetch_assoc($resultCekKunci);
            mysqli_stmt_close($stmtCekKunci);

            if (!$pesananKunci) {
                throw new Exception(
                    "Pesanan tidak ditemukan atau bukan tugas kamu."
                );
            }

            if (!in_array($pesananKunci["status"], ["menunggu", "terkonfirm"], true)) {
                throw new Exception(
                    "Pesanan tidak dapat dimulai dari status sekarang."
                );
            }

            if ($pesananKunci["tanggal_angkut"] < date("Y-m-d")) {
                throw new Exception(
                    "Pesanan sudah melewati tanggal pengangkutan dan otomatis berstatus gagal."
                );
            }

            // Pastikan kurir tidak mengerjakan lebih dari satu pesanan aktif di tanggal angkut yang sama.
            $stmtTanggalSama = mysqli_prepare(
                $conn,
                "SELECT id
                 FROM pesanan
                 WHERE kurir_id = ?
                   AND tanggal_angkut = ?
                   AND id <> ?
                   AND status = 'diproses'
                   AND tanggal_angkut >= CURDATE()
                 LIMIT 1
                 FOR UPDATE"
            );
            mysqli_stmt_bind_param(
                $stmtTanggalSama,
                "isi",
                $user_id,
                $pesananKunci["tanggal_angkut"],
                $pesanan_id
            );
            mysqli_stmt_execute($stmtTanggalSama);
            $bentrokTanggal = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtTanggalSama));
            mysqli_stmt_close($stmtTanggalSama);

            if ($bentrokTanggal) {
                throw new Exception(
                    "Kamu sudah memiliki pesanan #" . $bentrokTanggal["id"] . " pada tanggal " . $pesananKunci["tanggal_angkut"] . ". Pesanan di tanggal yang sama tidak dapat dikerjakan kurir yang sama."
                );
            }

            $stmtAktif = mysqli_prepare(
                $conn,
                "SELECT id
                 FROM pesanan
                 WHERE kurir_id = ? AND status = 'diproses'
                 LIMIT 1
                 FOR UPDATE"
            );
            mysqli_stmt_bind_param($stmtAktif, "i", $user_id);
            mysqli_stmt_execute($stmtAktif);
            $resultAktif = mysqli_stmt_get_result($stmtAktif);
            $tugasLain = mysqli_fetch_assoc($resultAktif);
            mysqli_stmt_close($stmtAktif);

            if ($tugasLain) {
                throw new Exception($pesanTugasAktif);
            }

            $stmtUpdate = mysqli_prepare(
                $conn,
                "UPDATE pesanan
                 SET status = 'diproses'
                 WHERE id = ?
                   AND kurir_id = ?
                   AND status IN ('menunggu', 'terkonfirm')"
            );
            mysqli_stmt_bind_param($stmtUpdate, "ii", $pesanan_id, $user_id);
            mysqli_stmt_execute($stmtUpdate);

            if (mysqli_stmt_affected_rows($stmtUpdate) !== 1) {
                mysqli_stmt_close($stmtUpdate);
                throw new Exception("Status pesanan gagal diperbarui.");
            }

            mysqli_stmt_close($stmtUpdate);
            mysqli_commit($conn);

            flash_kurir("success", "Pesanan berhasil dimulai. Silakan jalankan pengangkutan.");
            header("Location: index.php?view=dijalankan");
            exit;
        } catch (Throwable $error) {
            mysqli_rollback($conn);

            $pesanError = (int) $error->getCode() === 1062
                ? $pesanTugasAktif
                : $error->getMessage();

            flash_kurir("error", $pesanError);
        }

        header("Location: index.php?view=tugas");
        exit;
    }

    // ====================================
    // 3B. TOLAK PESANAN (MENUNGGU / TERKONFIRM)
    // ====================================
    if ($aksi === "tolak") {

        if (!in_array($pesanan["status"], ["menunggu", "terkonfirm"], true)) {
            flash_kurir(
                "error",
                "Hanya pesanan yang belum berjalan yang dapat ditolak."
            );
        } else {
            $alasan = trim($_POST["alasan"] ?? ($_POST["alasan_penolakan"] ?? ""));
            $panjangAlasan = function_exists("mb_strlen")
                ? mb_strlen($alasan)
                : strlen($alasan);

            if ($panjangAlasan < 10) {
                flash_kurir(
                    "error",
                    "Alasan penolakan wajib diisi minimal 10 karakter."
                );
            } elseif ($panjangAlasan > 160) {
                flash_kurir(
                    "error",
                    "Alasan penolakan maksimal 160 karakter agar tetap rapi di dashboard admin."
                );
            } else {
                $stmtTolak = mysqli_prepare(
                    $conn,
                    "UPDATE pesanan
                     SET status = 'ditolak_kurir',
                         dibatalkan_oleh = 'kurir',
                         alasan_penolakan = ?
                     WHERE id = ?
                       AND kurir_id = ?
                       AND status IN ('menunggu', 'terkonfirm')"
                );

                mysqli_stmt_bind_param(
                    $stmtTolak,
                    "sii",
                    $alasan,
                    $pesanan_id,
                    $user_id
                );

                mysqli_stmt_execute($stmtTolak);

                $berhasil = mysqli_stmt_affected_rows($stmtTolak) === 1;
                mysqli_stmt_close($stmtTolak);

                flash_kurir(
                    $berhasil ? "success" : "error",
                    $berhasil
                        ? "Pesanan ditolak. Admin akan menerima notifikasi dan dapat menugaskannya kembali."
                        : "Penolakan gagal disimpan. Silakan coba lagi."
                );
            }
        }

        header("Location: index.php");
        exit;
    }

    // ====================================
    // 3C. SELESAIKAN PESANAN DENGAN FOTO
    // ====================================
    if ($aksi === "selesai") {

        if ($pesanan["status"] !== "diproses") {
            flash_kurir(
                "error",
                "Pesanan harus berstatus diproses sebelum diselesaikan."
            );

            header("Location: index.php");
            exit;
        }

        if (
            !isset($_FILES["foto_bukti"]) ||
            $_FILES["foto_bukti"]["error"] !== UPLOAD_ERR_OK
        ) {
            flash_kurir(
                "error",
                "Foto gagal diunggah. Pilih foto lalu coba lagi."
            );

            header("Location: index.php");
            exit;
        }

        $foto = $_FILES["foto_bukti"];

        if ($foto["size"] > 5 * 1024 * 1024) {
            flash_kurir("error", "Ukuran foto maksimal 5 MB.");
            header("Location: index.php");
            exit;
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($foto["tmp_name"]);

        $tipeDiizinkan = [
            "image/jpeg" => "jpg",
            "image/png" => "png",
            "image/webp" => "webp"
        ];

        if (!isset($tipeDiizinkan[$mime])) {
            flash_kurir("error", "Format foto harus JPG, PNG, atau WEBP.");
            header("Location: index.php");
            exit;
        }

        $folderFoto = __DIR__ . "/../uploads/bukti_pesanan/";

        if (
            !is_dir($folderFoto) &&
            !mkdir($folderFoto, 0755, true)
        ) {
            flash_kurir("error", "Folder foto gagal dibuat.");
            header("Location: index.php");
            exit;
        }

        if (!is_writable($folderFoto)) {
            flash_kurir("error", "Folder foto tidak bisa ditulisi PHP.");
            header("Location: index.php");
            exit;
        }

        $namaFile = bin2hex(random_bytes(16))
            . "." . $tipeDiizinkan[$mime];

        $tujuanFile = $folderFoto . $namaFile;

        if (!move_uploaded_file($foto["tmp_name"], $tujuanFile)) {
            flash_kurir("error", "Foto gagal disimpan.");
            header("Location: index.php");
            exit;
        }

        $lokasiFoto = "uploads/bukti_pesanan/" . $namaFile;

        $stmtSelesai = mysqli_prepare(
            $conn,
            "UPDATE pesanan
             SET status = 'selesai',
                 foto_bukti = ?,
                 selesai_pada = NOW()
             WHERE id = ?
               AND kurir_id = ?
               AND status = 'diproses'"
        );

        mysqli_stmt_bind_param(
            $stmtSelesai,
            "sii",
            $lokasiFoto,
            $pesanan_id,
            $user_id
        );

        mysqli_stmt_execute($stmtSelesai);

        $berhasil = mysqli_stmt_affected_rows($stmtSelesai) === 1;
        mysqli_stmt_close($stmtSelesai);

        if ($berhasil) {
            flash_kurir(
                "success",
                "Pesanan selesai dan foto bukti berhasil disimpan."
            );
            header("Location: index.php?view=selesai");
            exit;
        } else {
            if (is_file($tujuanFile)) {
                unlink($tujuanFile);
            }

            flash_kurir("error", "Data gagal diperbarui. Silakan coba lagi.");
            header("Location: index.php?view=dijalankan");
            exit;
        }
    }

    flash_kurir("error", "Aksi tidak dikenali.");
    header("Location: index.php");
    exit;
}

$viewParam = $_GET["view"] ?? "tugas";
$view = in_array($viewParam, ["tugas", "dijalankan", "selesai"], true) ? $viewParam : "tugas";

// ========================================
// LABEL STATUS (DIPAKAI FILTER DAN TAMPILAN)
// ========================================
$labelStatus = [
    "menunggu" => "Menunggu",
    "terkonfirm" => "Terkonfirmasi",
    "diproses" => "Sedang diproses",
    "selesai" => "Selesai",
    "dibatalkan" => "Dibatalkan",
    "ditolak_kurir" => "Ditolak kurir",
    "ditolak" => "Ditolak kurir"
];

$opsiFilterStatus = [
    "menunggu" => "Menunggu",
    "terkonfirm" => "Terkonfirmasi"
];

// ========================================
// BACA FILTER DARI URL
// ========================================
$fTanggal = trim((string) ($_GET["tanggal"] ?? ""));
$fBulan = trim((string) ($_GET["bulan"] ?? ""));
$fTahun = trim((string) ($_GET["tahun"] ?? ""));
$fStatus = trim((string) ($_GET["status"] ?? ""));
$fNama = trim((string) ($_GET["nama"] ?? ""));

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fTanggal)) {
    $fTanggal = "";
}
if (!preg_match('/^\d{4}-\d{2}$/', $fBulan)) {
    $fBulan = "";
}
if (!preg_match('/^\d{4}$/', $fTahun)) {
    $fTahun = "";
}
if (!array_key_exists($fStatus, $opsiFilterStatus)) {
    $fStatus = "";
}

$fNamaTokens = [];
if ($fNama !== "") {
    $namaLower = function_exists("mb_strtolower")
        ? mb_strtolower($fNama, "UTF-8")
        : strtolower($fNama);

    $potonganNama = preg_split('/\s+/u', $namaLower);

    if ($potonganNama !== false) {
        foreach ($potonganNama as $token) {
            $token = trim($token);
            if ($token !== "") {
                $fNamaTokens[] = $token;
            }
        }
    }
}

$filterAktif = $fTanggal !== "" || $fBulan !== ""
    || $fTahun !== "" || $fStatus !== "" || $fNamaTokens !== [];

// ========================================
// RINGKASAN STATISTIK (SINKRON DENGAN TIAP HALAMAN SIDEBAR)
// ========================================
$hariIniWib = date("Y-m-d");
$statistik = [
    "total" => 0,
    "diproses" => 0,
    "hari_ini" => 0,
    "selesai" => 0
];

// 1. Total Tugas = isi Daftar Tugas aktif (menunggu / terkonfirm, tanggal >= hari ini)
$stmtDaftarCount = mysqli_prepare(
    $conn,
    "SELECT COUNT(*) AS jml
     FROM pesanan
     WHERE kurir_id = ?
       AND status IN ('menunggu', 'terkonfirm')
       AND tanggal_angkut >= CURDATE()"
);
if ($stmtDaftarCount) {
    mysqli_stmt_bind_param($stmtDaftarCount, "i", $user_id);
    mysqli_stmt_execute($stmtDaftarCount);
    $rowDaftar = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtDaftarCount));
    $statistik["total"] = (int) ($rowDaftar["jml"] ?? 0);
    mysqli_stmt_close($stmtDaftarCount);
}

// 2. Sedang Dikerjakan = isi halaman Tugas yang Dijalankan (status diproses)
$stmtDiprosesCount = mysqli_prepare(
    $conn,
    "SELECT COUNT(*) AS jml FROM pesanan WHERE kurir_id = ? AND status = 'diproses'"
);
if ($stmtDiprosesCount) {
    mysqli_stmt_bind_param($stmtDiprosesCount, "i", $user_id);
    mysqli_stmt_execute($stmtDiprosesCount);
    $rowDiproses = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtDiprosesCount));
    $statistik["diproses"] = (int) ($rowDiproses["jml"] ?? 0);
    mysqli_stmt_close($stmtDiprosesCount);
}

// 3. Jadwal Hari Ini = tugas aktif dengan tanggal angkut hari ini
$stmtHariIniCount = mysqli_prepare(
    $conn,
    "SELECT COUNT(*) AS jml
     FROM pesanan
     WHERE kurir_id = ?
       AND tanggal_angkut = ?
       AND status IN ('menunggu', 'terkonfirm', 'diproses')"
);
if ($stmtHariIniCount) {
    mysqli_stmt_bind_param($stmtHariIniCount, "is", $user_id, $hariIniWib);
    mysqli_stmt_execute($stmtHariIniCount);
    $rowHariIni = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtHariIniCount));
    $statistik["hari_ini"] = (int) ($rowHariIni["jml"] ?? 0);
    mysqli_stmt_close($stmtHariIniCount);
}

// 4. Pesanan Selesai = isi halaman Pesanan Selesai (status selesai)
$stmtSelesaiCount = mysqli_prepare(
    $conn,
    "SELECT COUNT(*) AS jml FROM pesanan WHERE kurir_id = ? AND status = 'selesai'"
);
if ($stmtSelesaiCount) {
    mysqli_stmt_bind_param($stmtSelesaiCount, "i", $user_id);
    mysqli_stmt_execute($stmtSelesaiCount);
    $rowSelesaiCount = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtSelesaiCount));
    $statistik["selesai"] = (int) ($rowSelesaiCount["jml"] ?? 0);
    mysqli_stmt_close($stmtSelesaiCount);
}

$stmtTugasAktif = mysqli_prepare(
    $conn,
    "SELECT
        p.id,
        p.nama_pelanggan,
        p.nomor_whatsapp,
        p.alamat_penjemputan,
        p.alamat_tujuan,
        p.tanggal_angkut,
        p.jarak_km,
        p.kendaraan,
        p.catatan,
        p.estimasi_biaya,
        p.status,
        p.foto_bukti,
        p.selesai_pada,
        p.alasan_penolakan,
        p.created_at,
        u.username AS username_pelanggan
     FROM pesanan p
     LEFT JOIN users u ON p.user_id = u.id
     WHERE p.kurir_id = ? AND p.status = 'diproses'
     ORDER BY p.id DESC
     LIMIT 1"
);
mysqli_stmt_bind_param($stmtTugasAktif, "i", $user_id);
mysqli_stmt_execute($stmtTugasAktif);
$resultTugasAktif = mysqli_stmt_get_result($stmtTugasAktif);
$tugasDiproses = mysqli_fetch_assoc($resultTugasAktif) ?: null;
mysqli_stmt_close($stmtTugasAktif);

// ========================================
// DAFTAR PESANAN: FILTER LANGSUNG DI DATABASE
// ========================================
$sqlPesanan = "
    SELECT
        p.id,
        p.nama_pelanggan,
        p.nomor_whatsapp,
        p.alamat_penjemputan,
        p.alamat_tujuan,
        p.tanggal_angkut,
        p.jarak_km,
        p.kendaraan,
        p.catatan,
        p.estimasi_biaya,
        p.status,
        p.foto_bukti,
        p.selesai_pada,
        p.alasan_penolakan,
        p.created_at,
        u.username AS username_pelanggan
     FROM pesanan p
     LEFT JOIN users u ON p.user_id = u.id
     WHERE p.kurir_id = ?
";

$tipeFilter = "i";
$nilaiFilter = [$user_id];

if ($view === "selesai") {
    $sqlPesanan .= " AND p.status = 'selesai'";
} elseif ($view === "dijalankan") {
    $sqlPesanan .= " AND p.status = 'diproses'";
} else {
    $sqlPesanan .= " AND p.status IN ('menunggu', 'terkonfirm') AND p.tanggal_angkut >= CURDATE()";
}

if ($fTanggal !== "") {
    $sqlPesanan .= " AND DATE(p.tanggal_angkut) = ?";
    $tipeFilter .= "s";
    $nilaiFilter[] = $fTanggal;
}

if ($fBulan !== "") {
    $sqlPesanan .= " AND DATE_FORMAT(p.tanggal_angkut, '%Y-%m') = ?";
    $tipeFilter .= "s";
    $nilaiFilter[] = $fBulan;
}

if ($fTahun !== "") {
    $sqlPesanan .= " AND DATE_FORMAT(p.tanggal_angkut, '%Y') = ?";
    $tipeFilter .= "s";
    $nilaiFilter[] = $fTahun;
}

if ($view === "tugas" && $fStatus !== "") {
    $sqlPesanan .= " AND p.status = ?";
    $tipeFilter .= "s";
    $nilaiFilter[] = $fStatus;
}

foreach ($fNamaTokens as $tokenNama) {
    $sqlPesanan .= " AND ("
        . "LOCATE(?, LOWER(p.nama_pelanggan)) > 0"
        . " OR LOCATE(?, LOWER(COALESCE(u.username, ''))) > 0"
        . " OR LOCATE(?, LOWER(COALESCE(u.email, ''))) > 0"
        . ")";
    $tipeFilter .= "sss";
    $nilaiFilter[] = $tokenNama;
    $nilaiFilter[] = $tokenNama;
    $nilaiFilter[] = $tokenNama;
}

if ($view === "selesai") {
    $sqlPesanan .= " ORDER BY COALESCE(p.selesai_pada, p.created_at) DESC, p.id DESC";
} else {
    $sqlPesanan .= " ORDER BY (CASE WHEN p.tanggal_angkut <= CURDATE() THEN 0 ELSE 1 END) ASC, p.tanggal_angkut ASC, p.id DESC";
}

$stmtPesanan = mysqli_prepare($conn, $sqlPesanan);

if (!$stmtPesanan) {
    exit("Gagal menyiapkan query pesanan. Periksa struktur tabel pesanan.");
}

$parameterFilter = [$stmtPesanan, $tipeFilter];
foreach ($nilaiFilter as $indeks => $nilai) {
    $parameterFilter[] = &$nilaiFilter[$indeks];
}
call_user_func_array("mysqli_stmt_bind_param", $parameterFilter);

mysqli_stmt_execute($stmtPesanan);
$resultPesanan = mysqli_stmt_get_result($stmtPesanan);

$semuaPesanan = [];

while ($baris = mysqli_fetch_assoc($resultPesanan)) {
    $semuaPesanan[] = $baris;
}

$jumlahHasil = count($semuaPesanan);

// ========================================
// KARTU TUGAS YANG DIJALANKAN (LENGKAP + PETA)
// ========================================
function renderTugasAktifCard($p, $labelStatus, $tugasDiproses) {
    $status = $p["status"];
    $label = $labelStatus[$status] ?? $status;
    $id = (int) $p["id"];

    $trackingAktif = $status === "diproses"
        && $tugasDiproses !== null
        && (int) $tugasDiproses["id"] === $id;

    $tombolNonaktif = $tugasDiproses
        ? ' disabled title="Selesaikan tugas aktif terlebih dahulu"'
        : "";

    $atributTracking = "";
    if ($trackingAktif) {
        $atributTracking = ' data-tracking="1"'
            . ' data-pesanan-id="' . e($id) . '"'
            . ' data-csrf="' . e($_SESSION["csrf_kurir"]) . '"';
    }

    $wa = preg_replace('/[^0-9]/', '', (string) $p["nomor_whatsapp"]);
    if (strpos($wa, "0") === 0) {
        $wa = "62" . substr($wa, 1);
    }
?>
<article class="order-card order-<?= e($status) ?>" id="pesanan-<?= e($id) ?>">

    <header class="order-head">
        <div class="order-title">
            <span class="order-kicker">Tugas yang dijalankan</span>
            <h3>Pesanan #<?= e($id) ?></h3>
            <span class="task-status-line">
                Status pengerjaan: <strong><?= e($label) ?></strong>
                · Tugas aktif utama
            </span>
        </div>
        <span class="status <?= e($status) ?>"><?= e($label) ?></span>
    </header>

    <div class="order-body">
        <section class="customer-card" aria-label="Data pelanggan">
            <span class="block-label">Pelanggan</span>
            <p class="customer-name"><?= e($p["nama_pelanggan"]) ?></p>

            <?php if (!empty($p["username_pelanggan"])): ?>
                <p class="customer-account">
                    Akun pemesan: <?= e($p["username_pelanggan"]) ?>
                </p>
            <?php endif; ?>

            <a class="wa-link"
               href="https://wa.me/<?= e($wa) ?>"
               target="_blank" rel="noopener">
                <?= kurir_icon("phone") ?>
                <span><?= e($p["nomor_whatsapp"]) ?></span>
                <small>Hubungi via WhatsApp</small>
            </a>
        </section>

        <section class="route-card" aria-label="Rute pengangkutan">
            <div class="route-point">
                <span class="route-marker pickup" aria-hidden="true"></span>
                <div>
                    <span class="block-label">Penjemputan</span>
                    <p><?= e($p["alamat_penjemputan"]) ?></p>
                </div>
            </div>

            <div class="route-connector" aria-hidden="true"></div>

            <div class="route-point">
                <span class="route-marker tujuan" aria-hidden="true"></span>
                <div>
                    <span class="block-label">Tujuan</span>
                    <p><?= e($p["alamat_tujuan"]) ?></p>
                </div>
            </div>
        </section>

        <section class="meta-grid" aria-label="Detail pengangkutan">
            <div class="meta-item">
                <span>Tanggal angkut</span>
                <strong><?= e($p["tanggal_angkut"]) ?></strong>
            </div>

            <div class="meta-item">
                <span>Kendaraan</span>
                <strong><?= e($p["kendaraan"]) ?></strong>
            </div>

            <div class="meta-item">
                <span>Jarak</span>
                <strong><?= e($p["jarak_km"]) ?> km</strong>
            </div>

            <div class="meta-item">
                <span>Estimasi biaya</span>
                <strong class="price">
                    Rp<?= number_format((float) $p["estimasi_biaya"], 0, ",", ".") ?>
                </strong>
            </div>
        </section>

        <div class="note-card">
            <span class="block-label">Catatan pelanggan</span>
            <p><?= e($p["catatan"] ?: "-") ?></p>
        </div>
    </div>

    <div class="kurir-map"
         data-pickup="<?= e($p["alamat_penjemputan"]) ?>"
         data-destination="<?= e($p["alamat_tujuan"]) ?>"
         data-kendaraan="<?= e($p["kendaraan"]) ?>"<?= $atributTracking ?>>
        <span class="map-vehicle">
            Pengangkutan: <?= e($p["kendaraan"]) ?>
        </span>

        <p class="map-help">
            Peta rute penjemputan dan tujuan. Memakai sistem peta yang sama dengan
            halaman pemesanan: Leaflet, OpenStreetMap, dan OSRM.
        </p>

        <div class="map-legend" aria-label="Legenda peta">
            <span class="legend-item">
                <span class="legend-dot pickup"></span> Penjemputan
            </span>
            <span class="legend-item">
                <span class="legend-dot tujuan"></span> Tujuan
            </span>
            <span class="legend-item">
                <span class="legend-dot kurir"></span> Posisi kurir (GPS)
            </span>
            <span class="legend-item">
                <span class="legend-line rute-kurir"></span> Rute kurir → penjemputan
            </span>
            <span class="legend-item">
                <span class="legend-line rute-utama"></span> Rute penjemputan → tujuan
            </span>
        </div>

        <div class="peta-canvas"
             aria-label="Peta rute pesanan #<?= e($id) ?>"></div>
        <p class="route-status">Menyiapkan peta...</p>

        <?php if ($trackingAktif): ?>
            <p class="gps-status">Menunggu GPS kurir...</p>
            <p class="tracking-status">
                Live tracking siap. Berikan izin lokasi pada browser untuk
                mengirim posisi GPS secara berkala.
            </p>
        <?php endif; ?>
    </div>

    <div class="aksi">
        <?php if (in_array($status, ["menunggu", "terkonfirm"], true)): ?>

            <div class="form-actions">
                <form method="POST" action="index.php">
                    <?= csrf_kurir_field() ?>
                    <input type="hidden" name="pesanan_id" value="<?= e($id) ?>">
                    <input type="hidden" name="aksi" value="mulai">
                    <button type="submit" class="btn btn-primary"<?= $tombolNonaktif ?>>
                        Mulai Proses Pesanan
                    </button>
                </form>
            </div>

            <h4 class="aksi-title">Tolak penugasan</h4>
            <p>
                Hanya pesanan yang belum berjalan yang dapat ditolak.
                Alasan wajib diisi minimal 10 karakter agar admin dapat memindahkannya ke kurir lain.
            </p>

            <form method="POST" action="index.php">
                <?= csrf_kurir_field() ?>
                <input type="hidden" name="pesanan_id" value="<?= e($id) ?>">
                <input type="hidden" name="aksi" value="tolak">

                <label for="alasan_<?= e($id) ?>">Alasan penolakan (10–160 karakter)</label>
                <div class="reason-chips">
                    <button type="button" class="chip-btn" onclick="isiAlasanKurir('alasan_<?= e($id) ?>', 'Tanggal ini sudah ada pesanan lain yang harus dikerjakan.')">Tanggal ini sudah ada pesanan</button>
                    <button type="button" class="chip-btn" onclick="isiAlasanKurir('alasan_<?= e($id) ?>', 'Armada sedang dalam perawatan / kendala teknis.')">Armada kendala teknis</button>
                    <button type="button" class="chip-btn" onclick="isiAlasanKurir('alasan_<?= e($id) ?>', 'Lokasi penjemputan sulit dijangkau kendaraan.')">Lokasi sulit dijangkau</button>
                    <button type="button" class="chip-btn" onclick="isiAlasanKurir('alasan_<?= e($id) ?>', 'Jarak penjemputan terlalu jauh dari rute saat ini.')">Jarak terlalu jauh</button>
                </div>
                <textarea
                    id="alasan_<?= e($id) ?>"
                    name="alasan"
                    minlength="10"
                    maxlength="160"
                    oninput="updateCharCount(this, 'cnt_<?= e($id) ?>')"
                    placeholder="Pilih alasan cepat di atas atau tulis alasan singkat (maks. 160 karakter)..."
                    required></textarea>
                <div class="char-counter"><span id="cnt_<?= e($id) ?>">0</span> / 160 karakter</div>

                <div class="form-actions">
                    <button type="submit" class="btn btn-outline-danger">
                        Tolak Pesanan
                    </button>
                </div>
            </form>

        <?php elseif ($status === "diproses"): ?>

            <?php if (!$trackingAktif): ?>
                <p class="muted">
                    Tugas ini masih berstatus diproses, tetapi bukan tugas aktif
                    utama. Live tracking hanya berjalan untuk pesanan
                    #<?= e((int) $tugasDiproses["id"]) ?>.
                </p>
            <?php endif; ?>

            <h4>Perbarui Status &amp; Selesaikan Tugas</h4>
            <p>
                Pilih foto yang menunjukkan pesanan sudah selesai diantar.
                Penolakan tidak tersedia untuk pesanan yang sedang diproses.
            </p>

            <form method="POST" action="index.php" enctype="multipart/form-data">
                <?= csrf_kurir_field() ?>
                <input type="hidden" name="pesanan_id" value="<?= e($id) ?>">
                <input type="hidden" name="aksi" value="selesai">

                <label for="foto_<?= e($id) ?>">
                    Foto bukti (JPG, PNG, WEBP; maksimal 5 MB)
                </label>

                <input
                    type="file"
                    id="foto_<?= e($id) ?>"
                    name="foto_bukti"
                    accept=".jpg,.jpeg,.png,.webp"
                    required>

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary">
                        Perbarui Status &amp; Selesaikan Tugas
                    </button>
                </div>
            </form>

        <?php elseif ($status === "selesai"): ?>

            <p><strong>Pesanan selesai.</strong></p>

            <?php if (!empty($p["selesai_pada"])): ?>
                <p>Waktu selesai: <?= e($p["selesai_pada"]) ?></p>
            <?php endif; ?>

            <?php if (!empty($p["foto_bukti"]) && is_file(__DIR__ . "/../" . $p["foto_bukti"])): ?>
                <p>Foto bukti:</p>
                <a href="../<?= e($p["foto_bukti"]) ?>"
                   target="_blank" rel="noopener">
                    <img
                        class="proof"
                        src="../<?= e($p["foto_bukti"]) ?>"
                        alt="Foto bukti pesanan #<?= e($id) ?> selesai">
                </a>
            <?php else: ?>
                <p class="muted">Foto bukti belum tersedia.</p>
            <?php endif; ?>

        <?php elseif (in_array($status, ["ditolak", "ditolak_kurir"], true)): ?>

            <p><strong>Pesanan ini kamu tolak.</strong></p>
            <p>
                <strong>Alasan:</strong>
                <?= e($p["alasan_penolakan"] ?: "-") ?>
            </p>
            <p class="muted">
                Admin telah menerima notifikasi dan dapat memindahkan pesanan ini ke kurir lain.
            </p>

        <?php elseif ($status === "dibatalkan"): ?>

            <p>Pesanan ini dibatalkan oleh pelanggan/admin.</p>

        <?php endif; ?>
    </div>
</article>
<?php
}

// ========================================
// KARTU RINGKAS DAFTAR TUGAS (DENGAN FILTER)
// ========================================
function renderDaftarCard($p, $labelStatus, $tugasDiproses, $pesanTugasAktif) {
    $status = $p["status"];
    $label = $labelStatus[$status] ?? $status;
    $id = (int) $p["id"];

    $trackingAktif = $status === "diproses"
        && $tugasDiproses !== null
        && (int) $tugasDiproses["id"] === $id;

    $tombolNonaktif = $tugasDiproses
        ? ' disabled title="' . e($pesanTugasAktif) . '"'
        : "";

    $tampilkanPeta = !$trackingAktif;

    $wa = preg_replace('/[^0-9]/', '', (string) $p["nomor_whatsapp"]);
    if (strpos($wa, "0") === 0) {
        $wa = "62" . substr($wa, 1);
    }
?>
<article class="order-card order-<?= e($status) ?> daftar-card"
         id="daftar-pesanan-<?= e($id) ?>">

    <header class="order-head">
        <div class="order-title">
            <span class="order-kicker">Daftar tugas</span>
            <h3>Pesanan #<?= e($id) ?></h3>
        </div>
        <span class="status <?= e($status) ?>"><?= e($label) ?></span>
    </header>

    <div class="order-body">
        <section class="customer-card" aria-label="Data pelanggan">
            <span class="block-label">Pelanggan</span>
            <p class="customer-name"><?= e($p["nama_pelanggan"]) ?></p>

            <?php if (!empty($p["username_pelanggan"])): ?>
                <p class="customer-account">
                    Akun pemesan: <?= e($p["username_pelanggan"]) ?>
                </p>
            <?php endif; ?>

            <a class="wa-link"
               href="https://wa.me/<?= e($wa) ?>"
               target="_blank" rel="noopener">
                <?= kurir_icon("phone") ?>
                <span><?= e($p["nomor_whatsapp"]) ?></span>
                <small>Hubungi via WhatsApp</small>
            </a>
        </section>

        <section class="route-card" aria-label="Rute pengangkutan">
            <div class="route-point">
                <span class="route-marker pickup" aria-hidden="true"></span>
                <div>
                    <span class="block-label">Penjemputan</span>
                    <p><?= e($p["alamat_penjemputan"]) ?></p>
                </div>
            </div>

            <div class="route-connector" aria-hidden="true"></div>

            <div class="route-point">
                <span class="route-marker tujuan" aria-hidden="true"></span>
                <div>
                    <span class="block-label">Tujuan</span>
                    <p><?= e($p["alamat_tujuan"]) ?></p>
                </div>
            </div>
        </section>

        <section class="meta-grid" aria-label="Detail pengangkutan">
            <div class="meta-item">
                <span>Tanggal angkut</span>
                <strong><?= e($p["tanggal_angkut"]) ?></strong>
            </div>
            <div class="meta-item">
                <span>Kendaraan</span>
                <strong><?= e($p["kendaraan"]) ?></strong>
            </div>
            <div class="meta-item">
                <span>Jarak</span>
                <strong><?= e($p["jarak_km"]) ?> km</strong>
            </div>
            <div class="meta-item">
                <span>Estimasi biaya</span>
                <strong class="price">
                    Rp<?= number_format((float) $p["estimasi_biaya"], 0, ",", ".") ?>
                </strong>
            </div>
        </section>

        <?php if (!empty($p["catatan"])): ?>
            <div class="note-card">
                <span class="block-label">Catatan pelanggan</span>
                <p><?= e($p["catatan"]) ?></p>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($tampilkanPeta): ?>
        <div class="kurir-map"
             data-pickup="<?= e($p["alamat_penjemputan"]) ?>"
             data-destination="<?= e($p["alamat_tujuan"]) ?>"
             data-kendaraan="<?= e($p["kendaraan"]) ?>">
            <span class="map-vehicle">
                Pengangkutan: <?= e($p["kendaraan"]) ?>
            </span>
            <div class="peta-canvas"
                 aria-label="Peta rute pesanan #<?= e($id) ?>"></div>
            <p class="route-status">Menyiapkan peta...</p>
        </div>
    <?php endif; ?>

    <div class="aksi">
        <?php if (in_array($status, ["menunggu", "terkonfirm"], true)): ?>

            <?php if ($tugasDiproses): ?>
                <p class="muted"><?= e($pesanTugasAktif) ?></p>
            <?php endif; ?>

            <div class="form-actions">
                <form method="POST" action="index.php">
                    <?= csrf_kurir_field() ?>
                    <input type="hidden" name="pesanan_id" value="<?= e($id) ?>">
                    <input type="hidden" name="aksi" value="mulai">
                    <button type="submit" class="btn btn-primary"<?= $tombolNonaktif ?>>
                        Mulai Proses Pesanan
                    </button>
                </form>

                <details class="tolak-form">
                    <summary class="btn btn-outline-danger">Tolak Penugasan</summary>
                    <div class="tolak-panel">
                        <form method="POST" action="index.php">
                            <?= csrf_kurir_field() ?>
                            <input type="hidden" name="pesanan_id" value="<?= e($id) ?>">
                            <input type="hidden" name="aksi" value="tolak">
                            <label for="alasan_daftar_<?= e($id) ?>">Alasan penolakan (10–160 karakter)</label>
                            <div class="reason-chips">
                                <button type="button" class="chip-btn" onclick="isiAlasanKurir('alasan_daftar_<?= e($id) ?>', 'Tanggal ini sudah ada pesanan lain yang harus dikerjakan.')">Tanggal ini sudah ada pesanan</button>
                                <button type="button" class="chip-btn" onclick="isiAlasanKurir('alasan_daftar_<?= e($id) ?>', 'Armada sedang dalam perawatan / kendala teknis.')">Armada kendala teknis</button>
                                <button type="button" class="chip-btn" onclick="isiAlasanKurir('alasan_daftar_<?= e($id) ?>', 'Lokasi penjemputan sulit dijangkau kendaraan.')">Lokasi sulit dijangkau</button>
                                <button type="button" class="chip-btn" onclick="isiAlasanKurir('alasan_daftar_<?= e($id) ?>', 'Jarak penjemputan terlalu jauh dari rute saat ini.')">Jarak terlalu jauh</button>
                            </div>
                            <textarea
                                id="alasan_daftar_<?= e($id) ?>"
                                name="alasan"
                                minlength="10"
                                maxlength="160"
                                oninput="updateCharCount(this, 'cnt_daftar_<?= e($id) ?>')"
                                placeholder="Pilih alasan cepat di atas atau tulis alasan singkat (maks. 160 karakter)..."
                                required></textarea>
                            <div class="char-counter"><span id="cnt_daftar_<?= e($id) ?>">0</span> / 160 karakter</div>
                            <div class="form-actions">
                                <button type="submit" class="btn btn-danger">
                                    Kirim Penolakan
                                </button>
                            </div>
                        </form>
                    </div>
                </details>
            </div>

            <p class="muted">
                Penolakan wajib diisi alasan 10–160 karakter dan akan
                diteruskan ke admin untuk dipindahkan ke kurir lain.
            </p>

        <?php elseif ($status === "diproses"): ?>

            <?php if ($trackingAktif): ?>
                <p>
                    <a href="#tugas-dijalankan">
                        <strong>Lihat tugas aktif &amp; perbarui status</strong>
                    </a>
                </p>
            <?php else: ?>
                <p class="muted">
                    Tugas ini masih berstatus diproses. Selesaikan tugas ini
                    untuk membebaskan slot tugas aktif.
                </p>
                <h4>Perbarui Status &amp; Selesaikan Tugas</h4>

                <form method="POST" action="index.php" enctype="multipart/form-data">
                    <?= csrf_kurir_field() ?>
                    <input type="hidden" name="pesanan_id" value="<?= e($id) ?>">
                    <input type="hidden" name="aksi" value="selesai">
                    <label for="foto_daftar_<?= e($id) ?>">
                        Foto bukti (JPG, PNG, WEBP; maksimal 5 MB)
                    </label>
                    <input type="file"
                           id="foto_daftar_<?= e($id) ?>"
                           name="foto_bukti"
                           accept=".jpg,.jpeg,.png,.webp"
                           required>
                    <div class="form-actions">
                        <button type="submit" class="btn btn-primary">
                            Perbarui Status &amp; Selesaikan Tugas
                        </button>
                    </div>
                </form>
            <?php endif; ?>

        <?php elseif ($status === "selesai"): ?>
            <p><strong>Pesanan selesai.</strong></p>
            <?php if (!empty($p["selesai_pada"])): ?>
                <p>Waktu selesai: <?= e($p["selesai_pada"]) ?></p>
            <?php endif; ?>
            <?php if (!empty($p["foto_bukti"]) && is_file(__DIR__ . "/../" . $p["foto_bukti"])): ?>
                <p style="margin-bottom:8px;">Foto bukti penyelesaian:</p>
                <a href="../<?= e($p["foto_bukti"]) ?>"
                   target="_blank" rel="noopener">
                    <img class="proof" src="../<?= e($p["foto_bukti"]) ?>" alt="Foto bukti pesanan #<?= e($id) ?> selesai">
                </a>
            <?php else: ?>
                <p class="muted">Foto bukti belum tersedia.</p>
            <?php endif; ?>

        <?php elseif (in_array($status, ["ditolak", "ditolak_kurir"], true)): ?>
            <p><strong>Pesanan ini kamu tolak.</strong></p>
            <p><strong>Alasan:</strong> <?= e($p["alasan_penolakan"] ?: "-") ?></p>
            <p class="muted">
                Admin dapat memindahkan pesanan ini ke kurir lain. Data tetap tersimpan.
            </p>

        <?php elseif ($status === "dibatalkan"): ?>
            <p class="muted">Pesanan dibatalkan oleh pelanggan/admin.</p>
        <?php endif; ?>
    </div>
</article>
<?php
}

$judulHalamanKurir = $view === "selesai"
    ? "Pesanan Selesai"
    : ($view === "dijalankan" ? "Tugas yang Dijalankan" : "Daftar Tugas");

kurir_header(
    $view,
    $judulHalamanKurir,
    '<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">'
);
?>

<?php tampilkan_flash_kurir(); ?>

<?php if ($view === "tugas"): ?>
    <section class="kurir-stats" aria-label="Ringkasan tugas kurir">
        <a href="index.php?view=tugas" class="kstat-card" title="Lihat seluruh Daftar Tugas aktif">
            <span>Total Tugas</span>
            <strong><?= e($statistik["total"]) ?></strong>
        </a>
        <a href="index.php?view=dijalankan" class="kstat-card kstat-amber" title="Buka halaman Tugas yang Dijalankan">
            <span>Sedang Dikerjakan</span>
            <strong><?= e($statistik["diproses"]) ?></strong>
        </a>
        <a href="index.php?view=tugas&tanggal=<?= e($hariIniWib) ?>" class="kstat-card kstat-blue" title="Saring tugas untuk hari ini">
            <span>Jadwal Hari Ini</span>
            <strong><?= e($statistik["hari_ini"]) ?></strong>
        </a>
        <a href="index.php?view=selesai" class="kstat-card kstat-green" title="Buka halaman Pesanan Selesai">
            <span>Pesanan Selesai</span>
            <strong><?= e($statistik["selesai"]) ?></strong>
        </a>
    </section>
<?php endif; ?>

<?php if ($view === "dijalankan"): ?>
    <h2 class="section-title" id="tugas-dijalankan">Tugas yang Sedang Dijalankan</h2>

    <?php if ($tugasDiproses): ?>
        <?php renderTugasAktifCard($tugasDiproses, $labelStatus, $tugasDiproses); ?>
    <?php else: ?>
        <section class="panel empty">
            <h3>Belum ada tugas yang sedang dijalankan</h3>
            <p>
                Pilih pesanan pada menu <strong>Daftar Tugas</strong> dan tekan tombol
                <strong>Mulai Proses Pesanan</strong> untuk mulai mengantar dan mengaktifkan live tracking GPS.
            </p>
            <div style="margin-top:16px;">
                <a href="index.php?view=tugas" class="btn btn-primary">Buka Daftar Tugas →</a>
            </div>
        </section>
    <?php endif; ?>
<?php else: ?>

<h2 class="section-title" id="daftar-tugas">
    <?= $view === "selesai" ? "Riwayat Pesanan Selesai" : "Daftar Tugas" ?>
</h2>

<section class="panel filter-panel" aria-labelledby="judul-filter">
    <h3 id="judul-filter">Filter Pesanan</h3>
    <p class="panel-intro">
        <?= $view === "selesai"
            ? "Saring pesanan yang sudah selesai berdasarkan tanggal, bulan, tahun, atau nama pelanggan."
            : "Saring tugas yang siap dijalankan berdasarkan tanggal, bulan, tahun, status, atau nama pelanggan." ?>
    </p>

    <form method="GET" action="index.php">
        <input type="hidden" name="view" value="<?= e($view) ?>">
        <div class="filter-grid">
            <label>
                Tanggal tertentu
                <input type="date" name="tanggal" value="<?= e($fTanggal) ?>">
            </label>

            <label>
                Bulan
                <input type="month" name="bulan" value="<?= e($fBulan) ?>">
            </label>

            <label>
                Tahun
                <select name="tahun">
                    <option value="">Semua tahun</option>
                    <?php
                        $tahunSekarang = (int) date("Y");
                        $daftarTahun = range($tahunSekarang - 5, $tahunSekarang + 1);

                        if (
                            $fTahun !== ""
                            && !in_array((int) $fTahun, $daftarTahun, true)
                        ) {
                            $daftarTahun[] = (int) $fTahun;
                        }

                        rsort($daftarTahun);

                        foreach ($daftarTahun as $tahunOpsi):
                    ?>
                        <option
                            value="<?= e($tahunOpsi) ?>"
                            <?= $fTahun === (string) $tahunOpsi ? "selected" : "" ?>>
                            <?= e($tahunOpsi) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <?php if ($view === "tugas"): ?>
            <label>
                Status proses
                <select name="status">
                    <option value="">Semua status siap</option>
                    <?php foreach ($opsiFilterStatus as $nilaiStatus => $teksStatus): ?>
                        <option
                            value="<?= e($nilaiStatus) ?>"
                            <?= $fStatus === $nilaiStatus ? "selected" : "" ?>>
                            <?= e($teksStatus) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php endif; ?>

            <label>
                Nama pemesan
                <input
                    type="text"
                    name="nama"
                    value="<?= e($fNama) ?>"
                    placeholder="Cari nama pelanggan...">
            </label>
        </div>

        <div class="filter-actions">
            <button type="submit" class="btn btn-primary">Terapkan Filter</button>
            <a class="btn btn-ghost" href="index.php?view=<?= e($view) ?>">
                Reset Filter
            </a>
        </div>
    </form>

    <?php if ($filterAktif): ?>
        <p class="filter-info">
            Menampilkan <?= e($jumlahHasil) ?> pesanan yang sesuai dengan filter.
        </p>
    <?php endif; ?>
</section>

<?php if ($view === "tugas" && $tugasDiproses): ?>
    <div class="active-task-notice" role="status">
        <?= e($pesanTugasAktif) ?>
        <a href="index.php?view=dijalankan">
            <strong>Buka Tugas yang Dijalankan (#<?= e((int) $tugasDiproses["id"]) ?>) →</strong>
        </a>
    </div>
<?php endif; ?>

<?php if ($jumlahHasil > 0): ?>

    <?php foreach ($semuaPesanan as $p): ?>
        <?php renderDaftarCard(
            $p,
            $labelStatus,
            $tugasDiproses,
            $pesanTugasAktif
        ); ?>
    <?php endforeach; ?>

<?php else: ?>

    <section class="panel empty">
        <h3><?= $filterAktif ? "Tidak ada hasil filter" : ($view === "selesai" ? "Belum ada pesanan selesai" : "Belum ada tugas baru") ?></h3>
        <p>
            <?php if ($filterAktif): ?>
                Tidak ada pesanan yang sesuai dengan filter yang dipilih.
                Coba ubah atau reset filter.
            <?php elseif ($view === "selesai"): ?>
                Pesanan yang sudah kamu selesaikan akan muncul di halaman ini.
            <?php else: ?>
                Pesanan baru yang ditugaskan admin dan belum dijalankan akan muncul di sini.
            <?php endif; ?>
        </p>
    </section>

<?php endif; ?>
<?php endif; ?>

<?php
kurir_footer(
    '<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>'
    . '<script src="../assets/js/kurir_peta.js?v=20261127a"></script>'
    . '<script>
        function isiAlasanKurir(targetId, teks) {
            const el = document.getElementById(targetId);
            if (!el) return;
            el.value = teks.slice(0, 160);
            el.dispatchEvent(new Event("input"));
            el.focus();
        }
        function updateCharCount(el, counterId) {
            const c = document.getElementById(counterId);
            if (c) c.textContent = el.value.length;
        }
    </script>'
);

mysqli_stmt_close($stmtPesanan);
mysqli_close($conn);
