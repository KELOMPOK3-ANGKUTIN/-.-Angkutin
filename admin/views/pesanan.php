<?php
if (!defined("ANGKUTIN_ADMIN")) {
    http_response_code(403);
    exit("Akses ditolak.");
}

// Ambil kurir aktif untuk dropdown penugasan
$daftarKurir = [];
$resKurir = mysqli_query(
    $conn,
    "SELECT id, username, email
     FROM users
     WHERE role = 'kurir' AND status_akun = 'aktif'
     ORDER BY username ASC"
);
if ($resKurir) {
    while ($k = mysqli_fetch_assoc($resKurir)) {
        $daftarKurir[] = $k;
    }
}

// Ambil daftar tahun tersedia dari pesanan
$daftarTahun = [];
$resTahun = mysqli_query(
    $conn,
    "SELECT DISTINCT YEAR(created_at) AS th
     FROM pesanan
     WHERE created_at IS NOT NULL
     ORDER BY th DESC"
);
if ($resTahun) {
    while ($t = mysqli_fetch_assoc($resTahun)) {
        if (!empty($t["th"])) {
            $daftarTahun[] = (int) $t["th"];
        }
    }
}

// Filter parameter GET
$prosesValid = ["semua", "menunggu", "terkonfirm", "selesai", "dibatalkan", "ditolak_kurir"];
$filterProses = $_GET["proses"] ?? "semua";
if (!in_array($filterProses, $prosesValid, true)) {
    $filterProses = "semua";
}

$filterBulan = isset($_GET["bulan"]) ? (int) $_GET["bulan"] : 0;
if ($filterBulan < 0 || $filterBulan > 12) {
    $filterBulan = 0;
}

$filterTahun = isset($_GET["tahun"]) ? (int) $_GET["tahun"] : 0;
if ($filterTahun < 0) {
    $filterTahun = 0;
}

$cariAkun = trim($_GET["q"] ?? "");

// Hitung statistik proses (menghormati filter bulan, tahun, dan pencarian akun jika diisi)
$statistik = [
    "semua" => 0,
    "menunggu" => 0,
    "terkonfirm" => 0,
    "selesai" => 0,
    "dibatalkan" => 0,
    "ditolak_kurir" => 0
];

$whereStat = [];
$typesStat = "";
$paramsStat = [];

if ($filterBulan > 0) {
    $whereStat[] = "MONTH(p.created_at) = ?";
    $typesStat .= "i";
    $paramsStat[] = $filterBulan;
}
if ($filterTahun > 0) {
    $whereStat[] = "YEAR(p.created_at) = ?";
    $typesStat .= "i";
    $paramsStat[] = $filterTahun;
}
if ($cariAkun !== "") {
    $whereStat[] = "(COALESCE(pelanggan.username, '') LIKE ? OR p.nama_pelanggan LIKE ?)";
    $typesStat .= "ss";
    $likeParam = "%" . $cariAkun . "%";
    $paramsStat[] = $likeParam;
    $paramsStat[] = $likeParam;
}

$sqlStat = "SELECT p.status, COUNT(*) AS jumlah
            FROM pesanan p
            LEFT JOIN users pelanggan ON p.user_id = pelanggan.id";
if (!empty($whereStat)) {
    $sqlStat .= " WHERE " . implode(" AND ", $whereStat);
}
$sqlStat .= " GROUP BY p.status";

$stmtStat = mysqli_prepare($conn, $sqlStat);
if ($stmtStat) {
    if ($typesStat !== "") {
        mysqli_stmt_bind_param($stmtStat, $typesStat, ...$paramsStat);
    }
    mysqli_stmt_execute($stmtStat);
    $resStat = mysqli_stmt_get_result($stmtStat);
    while ($rowStat = mysqli_fetch_assoc($resStat)) {
        $st = $rowStat["status"];
        $jml = (int) $rowStat["jumlah"];
        $statistik["semua"] += $jml;
        if ($st === "menunggu") {
            $statistik["menunggu"] += $jml;
        } elseif ($st === "terkonfirm" || $st === "diproses") {
            $statistik["terkonfirm"] += $jml;
        } elseif ($st === "selesai") {
            $statistik["selesai"] += $jml;
        } elseif ($st === "dibatalkan") {
            $statistik["dibatalkan"] += $jml;
        } elseif ($st === "ditolak_kurir") {
            $statistik["ditolak_kurir"] += $jml;
        }
    }
    mysqli_stmt_close($stmtStat);
}

// Query daftar pesanan sesuai semua filter
$whereOrders = $whereStat;
$typesOrders = $typesStat;
$paramsOrders = $paramsStat;

if ($filterProses === "menunggu") {
    $whereOrders[] = "p.status = 'menunggu'";
} elseif ($filterProses === "terkonfirm") {
    $whereOrders[] = "p.status IN ('terkonfirm', 'diproses')";
} elseif ($filterProses === "selesai") {
    $whereOrders[] = "p.status = 'selesai'";
} elseif ($filterProses === "dibatalkan") {
    $whereOrders[] = "p.status = 'dibatalkan'";
} elseif ($filterProses === "ditolak_kurir") {
    $whereOrders[] = "p.status = 'ditolak_kurir'";
}

$sqlOrders = "SELECT
                p.*,
                pelanggan.username AS username_pelanggan,
                pelanggan.status_akun AS status_akun_pelanggan,
                kurir.username AS username_kurir,
                kurir.status_akun AS status_akun_kurir
              FROM pesanan p
              LEFT JOIN users pelanggan ON p.user_id = pelanggan.id
              LEFT JOIN users kurir ON p.kurir_id = kurir.id";

if (!empty($whereOrders)) {
    $sqlOrders .= " WHERE " . implode(" AND ", $whereOrders);
}
$sqlOrders .= " ORDER BY p.created_at DESC, p.id DESC";

$stmtOrders = mysqli_prepare($conn, $sqlOrders);
$kelompokBulan = [];
$totalTampil = 0;

if ($stmtOrders) {
    if ($typesOrders !== "") {
        mysqli_stmt_bind_param($stmtOrders, $typesOrders, ...$paramsOrders);
    }
    mysqli_stmt_execute($stmtOrders);
    $resOrders = mysqli_stmt_get_result($stmtOrders);

    while ($row = mysqli_fetch_assoc($resOrders)) {
        $ymKey = !empty($row["created_at"]) ? date("Y-m", strtotime($row["created_at"])) : "lainnya";
        if (!isset($kelompokBulan[$ymKey])) {
            $kelompokBulan[$ymKey] = [
                "label" => $ymKey === "lainnya" ? "Tanggal Tidak Diketahui" : formatBulanTahun($ymKey),
                "items" => [],
                "total_biaya" => 0.0
            ];
        }
        $kelompokBulan[$ymKey]["items"][] = $row;
        $kelompokBulan[$ymKey]["total_biaya"] += (float) $row["estimasi_biaya"];
        $totalTampil++;
    }
    mysqli_stmt_close($stmtOrders);
}

$labelStatus = [
    "menunggu" => "Menunggu",
    "terkonfirm" => "Terkonfirm",
    "diproses" => "Terkonfirm • Diproses Kurir",
    "selesai" => "Selesai",
    "dibatalkan" => "Batal (Admin)",
    "ditolak_kurir" => "Batal (Ditolak Kurir)"
];

$currentFilterQuery = http_build_query([
    "proses" => $filterProses,
    "bulan" => $filterBulan,
    "tahun" => $filterTahun,
    "q" => $cariAkun
]);

$buildProsesUrl = function (string $proses) use ($filterBulan, $filterTahun, $cariAkun): string {
    return "index.php?" . http_build_query([
        "page" => "pesanan",
        "proses" => $proses,
        "bulan" => $filterBulan,
        "tahun" => $filterTahun,
        "q" => $cariAkun
    ]);
};
?>

<section class="stats-grid stats-6">
    <a class="stat-card <?= $filterProses === 'semua' ? 'is-active' : '' ?>" href="<?= e($buildProsesUrl('semua')) ?>">
        <div class="stat-top">
            <span class="stat-label">Total Pesanan</span>
            <span class="stat-dot"></span>
        </div>
        <strong class="stat-value"><?= $statistik["semua"] ?></strong>
        <span class="stat-sub">Semua status</span>
    </a>

    <a class="stat-card accent-amber <?= $filterProses === 'menunggu' ? 'is-active' : '' ?>" href="<?= e($buildProsesUrl('menunggu')) ?>">
        <div class="stat-top">
            <span class="stat-label">Menunggu</span>
            <span class="stat-dot amber"></span>
        </div>
        <strong class="stat-value"><?= $statistik["menunggu"] ?></strong>
        <span class="stat-sub">Perlu konfirmasi</span>
    </a>

    <a class="stat-card accent-blue <?= $filterProses === 'terkonfirm' ? 'is-active' : '' ?>" href="<?= e($buildProsesUrl('terkonfirm')) ?>">
        <div class="stat-top">
            <span class="stat-label">Terkonfirm</span>
            <span class="stat-dot blue"></span>
        </div>
        <strong class="stat-value"><?= $statistik["terkonfirm"] ?></strong>
        <span class="stat-sub">Sedang berjalan</span>
    </a>

    <a class="stat-card accent-green <?= $filterProses === 'selesai' ? 'is-active' : '' ?>" href="<?= e($buildProsesUrl('selesai')) ?>">
        <div class="stat-top">
            <span class="stat-label">Selesai</span>
            <span class="stat-dot green"></span>
        </div>
        <strong class="stat-value"><?= $statistik["selesai"] ?></strong>
        <span class="stat-sub">Selesai dari kurir</span>
    </a>

    <a class="stat-card accent-red <?= $filterProses === 'dibatalkan' ? 'is-active' : '' ?>" href="<?= e($buildProsesUrl('dibatalkan')) ?>">
        <div class="stat-top">
            <span class="stat-label">Batal</span>
            <span class="stat-dot red"></span>
        </div>
        <strong class="stat-value"><?= $statistik["dibatalkan"] ?></strong>
        <span class="stat-sub">Ditolak admin</span>
    </a>

    <a class="stat-card accent-purple <?= $filterProses === 'ditolak_kurir' ? 'is-active' : '' ?>" href="<?= e($buildProsesUrl('ditolak_kurir')) ?>">
        <div class="stat-top">
            <span class="stat-label">Ditolak Kurir</span>
            <span class="stat-dot purple"></span>
        </div>
        <strong class="stat-value"><?= $statistik["ditolak_kurir"] ?></strong>
        <span class="stat-sub">Batal oleh kurir</span>
    </a>
</section>

<section class="panel">
    <!-- Tab Pengelompokan Proses & Counter -->
    <div class="toolbar-tabs-row">
        <div class="status-tabs" role="tablist" aria-label="Filter proses pesanan" style="margin-bottom:0;padding-bottom:0;border-bottom:0;">
            <a class="tab-pill <?= $filterProses === 'semua' ? 'active' : '' ?>" href="<?= e($buildProsesUrl('semua')) ?>">
                Semua <span class="tab-count"><?= $statistik["semua"] ?></span>
            </a>
            <a class="tab-pill <?= $filterProses === 'menunggu' ? 'active' : '' ?>" href="<?= e($buildProsesUrl('menunggu')) ?>">
                Menunggu <span class="tab-count"><?= $statistik["menunggu"] ?></span>
            </a>
            <a class="tab-pill <?= $filterProses === 'terkonfirm' ? 'active' : '' ?>" href="<?= e($buildProsesUrl('terkonfirm')) ?>">
                Terkonfirm <span class="tab-count"><?= $statistik["terkonfirm"] ?></span>
            </a>
            <a class="tab-pill <?= $filterProses === 'selesai' ? 'active' : '' ?>" href="<?= e($buildProsesUrl('selesai')) ?>">
                Selesai (Kurir) <span class="tab-count"><?= $statistik["selesai"] ?></span>
            </a>
            <a class="tab-pill <?= $filterProses === 'dibatalkan' ? 'active' : '' ?>" href="<?= e($buildProsesUrl('dibatalkan')) ?>">
                Batal <span class="tab-count"><?= $statistik["dibatalkan"] ?></span>
            </a>
            <a class="tab-pill <?= $filterProses === 'ditolak_kurir' ? 'active' : '' ?>" href="<?= e($buildProsesUrl('ditolak_kurir')) ?>">
                Batal Ditolak Kurir <span class="tab-count"><?= $statistik["ditolak_kurir"] ?></span>
            </a>
        </div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <span class="pill-tag"><?= $totalTampil ?> pesanan ditampilkan</span>
            <a href="index.php?page=pesanan&<?= e($currentFilterQuery) ?>&export=xls" class="btn btn-sm btn-success">Export Excel (Tabel)</a>
            <a href="index.php?page=pesanan&<?= e($currentFilterQuery) ?>&export=csv" class="btn btn-sm btn-outline">Export CSV</a>
        </div>
    </div>

    <!-- Filter Pencarian Akun + Bulan + Tahun -->
    <form class="filter-bar" method="GET" action="index.php">
        <input type="hidden" name="page" value="pesanan">
        <input type="hidden" name="proses" value="<?= e($filterProses) ?>">

        <div class="filter-field">
            <label for="filterCariAkun">Cari Nama Akun Pengguna / Pelanggan</label>
            <input
                type="text"
                id="filterCariAkun"
                name="q"
                class="input-control"
                value="<?= e($cariAkun) ?>"
                placeholder="Ketik username akun atau nama pelanggan..."
            >
        </div>

        <div class="filter-field">
            <label for="filterBulan">Filter Bulan</label>
            <select id="filterBulan" name="bulan" class="select-control">
                <option value="0">Semua Bulan</option>
                <?php for ($b = 1; $b <= 12; $b++): ?>
                    <option value="<?= $b ?>" <?= $filterBulan === $b ? "selected" : "" ?>>
                        <?= e(namaBulanIndo($b)) ?>
                    </option>
                <?php endfor; ?>
            </select>
        </div>

        <div class="filter-field">
            <label for="filterTahun">Filter Tahun</label>
            <select id="filterTahun" name="tahun" class="select-control">
                <option value="0">Semua Tahun</option>
                <?php foreach ($daftarTahun as $th): ?>
                    <option value="<?= $th ?>" <?= $filterTahun === $th ? "selected" : "" ?>>
                        <?= $th ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="filter-actions">
            <button type="submit" class="btn btn-blue">Terapkan</button>
            <a href="index.php?page=pesanan" class="btn btn-outline">Reset</a>
        </div>
    </form>
</section>

<?php if (empty($kelompokBulan)): ?>
    <section class="panel">
        <div class="empty-state">
            <strong>Tidak ada pesanan yang cocok</strong>
            <p>Ubah filter proses, bulan/tahun, atau kata kunci pencarian akun pengguna.</p>
        </div>
    </section>
<?php else: ?>
    <?php foreach ($kelompokBulan as $grup): ?>
        <section class="month-group">
            <div class="month-banner">
                <div class="month-banner-title">
                    <span>📅 <?= e($grup["label"]) ?></span>
                </div>
                <div class="month-banner-meta">
                    <span class="pill-tag"><?= count($grup["items"]) ?> Pesanan</span>
                    <span class="pill-tag">Total Nilai: <?= e(rupiah($grup["total_biaya"])) ?></span>
                </div>
            </div>

            <div class="table-wrapper">
                <table class="orders-table">
                    <thead>
                        <tr>
                            <th>Pesanan</th>
                            <th>Akun &amp; Pelanggan</th>
                            <th>Detail Perjalanan</th>
                            <th>Jadwal &amp; Biaya</th>
                            <th>Status &amp; Bukti</th>
                            <th>Aksi Admin &amp; Kurir</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($grup["items"] as $p): ?>
                            <?php
                                $status = $p["status"];
                                $infoBatal = in_array($status, ["dibatalkan", "ditolak_kurir", "ditolak"], true)
                                    ? tentukanSumberPembatalan($p)
                                    : null;
                                $label = $infoBatal ? $infoBatal["label"] : ($labelStatus[$status] ?? $status);
                                $bisaKelola = in_array($status, ["menunggu", "terkonfirm", "diproses", "ditolak_kurir"], true);
                                $usernamePelanggan = $p["username_pelanggan"] ?? null;
                            ?>
                            <tr id="order-row-<?= (int) $p["id"] ?>">
                                <td>
                                    <strong>#<?= e($p["id"]) ?></strong><br>
                                    <span class="muted-text">
                                        <?= $p["user_id"] ? "User ID " . e($p["user_id"]) : "Akun dihapus" ?>
                                    </span>
                                </td>

                                <td class="cell-stack">
                                    <p><strong><?= e($p["nama_pelanggan"]) ?></strong></p>
                                    <p>
                                        <?php if ($usernamePelanggan !== null): ?>
                                            <span class="username-badge">@<?= e($usernamePelanggan) ?></span>
                                            <?php if (($p["status_akun_pelanggan"] ?? "aktif") === "nonaktif"): ?>
                                                <span class="badge badge-nonaktif">Akun Nonaktif</span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="muted-text">Akun pengguna dihapus</span>
                                        <?php endif; ?>
                                    </p>
                                    <p class="muted-text">WA: <?= e($p["nomor_whatsapp"]) ?></p>
                                </td>

                                <td class="cell-stack">
                                    <p><strong><?= e($p["kendaraan"]) ?></strong> • <?= e($p["jarak_km"]) ?> km</p>
                                    <p class="route-line" title="<?= e($p["alamat_penjemputan"]) ?>"><strong>Dari:</strong> <?= e($p["alamat_penjemputan"]) ?></p>
                                    <p class="route-line" title="<?= e($p["alamat_tujuan"]) ?>"><strong>Ke:</strong> <?= e($p["alamat_tujuan"]) ?></p>
                                    <p class="muted-text">Catatan: <?= e($p["catatan"] ?: "-") ?></p>
                                </td>

                                <td class="cell-stack">
                                    <p><strong>Angkut:</strong> <?= e($p["tanggal_angkut"]) ?></p>
                                    <p class="muted-text">Dibuat: <?= e(date("d M Y H:i", strtotime($p["created_at"]))) ?></p>
                                    <?php if (!empty($p["selesai_pada"])): ?>
                                        <p class="muted-text">Selesai: <?= e(date("d M Y H:i", strtotime($p["selesai_pada"]))) ?></p>
                                    <?php endif; ?>
                                    <p style="margin-top:6px;">
                                        <strong style="font-size:15px;color:var(--navy);">
                                            <?= e(rupiah($p["estimasi_biaya"])) ?>
                                        </strong>
                                    </p>
                                </td>

                                <td class="cell-stack">
                                    <p>
                                        <span class="badge badge-<?= e($status) ?>">
                                            <?= e($label) ?>
                                        </span>
                                    </p>
                                    <p>
                                        <span class="badge <?= !empty($p["bukti_pembayaran"]) ? 'badge-selesai' : 'badge-diproses' ?>">
                                            <?= !empty($p["bukti_pembayaran"]) ? "Pembayaran: Diunggah" : "Pembayaran: Menunggu" ?>
                                        </span>
                                    </p>

                                    <?php
                                        $adaBuktiBayar = !empty($p["bukti_pembayaran"]) && is_file(__DIR__ . "/../../" . $p["bukti_pembayaran"]);
                                        $adaFotoKurir = !empty($p["foto_bukti"]) && is_file(__DIR__ . "/../../" . $p["foto_bukti"]);
                                    ?>
                                    <?php if (!empty($p["bukti_pembayaran"]) || !empty($p["foto_bukti"])): ?>
                                        <div class="proof-pair">
                                            <?php if ($adaBuktiBayar): ?>
                                                <button
                                                    type="button"
                                                    class="proof-thumb"
                                                    onclick="bukaLightbox('../<?= e($p['bukti_pembayaran']) ?>', 'Bukti Pembayaran Pesanan #<?= e($p['id']) ?>')"
                                                    title="Klik untuk memperbesar bukti pembayaran"
                                                >
                                                    <img src="../<?= e($p["bukti_pembayaran"]) ?>" alt="Bukti bayar #<?= e($p["id"]) ?>">
                                                    <span>Bukti Bayar</span>
                                                </button>
                                            <?php elseif (!empty($p["bukti_pembayaran"])): ?>
                                                <span class="proof-missing">Bukti bayar hilang</span>
                                            <?php endif; ?>

                                            <?php if ($adaFotoKurir): ?>
                                                <button
                                                    type="button"
                                                    class="proof-thumb"
                                                    onclick="bukaLightbox('../<?= e($p['foto_bukti']) ?>', 'Foto Penyelesaian Kurir #<?= e($p['id']) ?>')"
                                                    title="Klik untuk memperbesar foto kurir"
                                                >
                                                    <img src="../<?= e($p["foto_bukti"]) ?>" alt="Foto kurir #<?= e($p["id"]) ?>">
                                                    <span>Foto Kurir</span>
                                                </button>
                                            <?php elseif (!empty($p["foto_bukti"])): ?>
                                                <span class="proof-missing">Foto kurir hilang</span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($infoBatal !== null): ?>
                                        <div class="reason-box" title="<?= e($infoBatal["keterangan"]) ?>">
                                            <strong>Sumber: <?= e($infoBatal["sumber"]) ?></strong><br>
                                            <?= e($infoBatal["keterangan"]) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <div class="order-action-stack">
                                        <div class="muted-text">
                                            Kurir:
                                            <?php if (!empty($p["kurir_id"]) && !empty($p["username_kurir"])): ?>
                                                <strong><?= e($p["username_kurir"]) ?></strong>
                                                <?php if (isset($p["status_akun_kurir"]) && $p["status_akun_kurir"] === "nonaktif"): ?>
                                                    <span class="badge badge-nonaktif">Nonaktif</span>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <strong>Belum ditugaskan</strong>
                                            <?php endif; ?>
                                        </div>

                                        <?php if ($bisaKelola): ?>
                                            <?php if (count($daftarKurir) > 0): ?>
                                                <form method="POST" action="index.php" class="cell-stack keep-scroll-form">
                                                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_admin"]) ?>">
                                                    <input type="hidden" name="aksi" value="tugaskan">
                                                    <input type="hidden" name="redirect_page" value="pesanan">
                                                    <input type="hidden" name="redirect_query" value="<?= e($currentFilterQuery) ?>">
                                                    <input type="hidden" name="pesanan_id" value="<?= e($p["id"]) ?>">

                                                    <select name="kurir_id" class="select-control" required>
                                                        <option value="">-- Pilih kurir aktif --</option>
                                                        <?php foreach ($daftarKurir as $k): ?>
                                                            <option value="<?= e($k["id"]) ?>" <?= (int) $p["kurir_id"] === (int) $k["id"] ? "selected" : "" ?>>
                                                                <?= e($k["username"]) ?> (ID <?= e($k["id"]) ?>)
                                                            </option>
                                                        <?php endforeach; ?>
                                                    </select>

                                                    <button type="submit" class="btn btn-sm btn-primary btn-block" style="margin-top:6px;">
                                                        <?php if ($status === "menunggu"): ?>
                                                            Konfirmasi &amp; Tugaskan
                                                        <?php elseif ($status === "ditolak_kurir"): ?>
                                                            Tugaskan Kurir Lain
                                                        <?php else: ?>
                                                            Perbarui Kurir
                                                        <?php endif; ?>
                                                    </button>
                                                </form>
                                            <?php else: ?>
                                                <span class="muted-text">Tidak ada akun kurir aktif.</span>
                                            <?php endif; ?>

                                            <button
                                                type="button"
                                                class="btn btn-sm btn-outline-danger btn-block"
                                                onclick="bukaModalTolak(<?= (int) $p['id'] ?>, '<?= e($p['nama_pelanggan']) ?>')"
                                            >
                                                Tolak Pesanan
                                            </button>
                                        <?php else: ?>
                                            <span class="muted-text">Aksi dikunci untuk status ini.</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endforeach; ?>
<?php endif; ?>

<!-- Modal Tolak Pesanan -->
<div class="modal-backdrop" id="modalTolak" aria-hidden="true">
    <div class="modal-card">
        <div class="modal-head">
            <h3>Tolak Pesanan <span id="tolakOrderLabel">#</span></h3>
            <button type="button" class="modal-close" onclick="tutupModal('modalTolak')" aria-label="Tutup">&times;</button>
        </div>
        <form method="POST" action="index.php" class="keep-scroll-form">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_admin"]) ?>">
            <input type="hidden" name="aksi" value="tolak_admin">
            <input type="hidden" name="redirect_page" value="pesanan">
            <input type="hidden" name="redirect_query" value="<?= e($currentFilterQuery) ?>">
            <input type="hidden" name="pesanan_id" id="tolakOrderId" value="">

            <p class="muted-text">Pesanan untuk <strong id="tolakCustomerName"></strong> akan dibatalkan dan alasan akan tampil ke pelanggan.</p>

            <div class="reason-chips">
                <button type="button" class="chip-btn" onclick="isiAlasan('Bukti pembayaran tidak valid atau buram.')">Bukti bayar tidak valid</button>
                <button type="button" class="chip-btn" onclick="isiAlasan('Armada tidak tersedia pada tanggal yang dipilih.')">Armada penuh</button>
                <button type="button" class="chip-btn" onclick="isiAlasan('Alamat penjemputan/tujuan di luar jangkauan layanan.')">Di luar jangkauan</button>
            </div>

            <label for="tolakReasonInput" style="display:block;font-size:13px;font-weight:700;margin-bottom:6px;">
                Alasan Penolakan
            </label>
            <textarea
                id="tolakReasonInput"
                name="alasan_penolakan"
                class="textarea-control"
                rows="3"
                maxlength="500"
                placeholder="Tulis alasan penolakan pesanan..."
                required
            ></textarea>

            <div class="modal-actions">
                <button type="button" class="btn btn-outline" onclick="tutupModal('modalTolak')">Batal</button>
                <button type="submit" class="btn btn-danger">Tolak &amp; Batalkan Pesanan</button>
            </div>
        </form>
    </div>
</div>
