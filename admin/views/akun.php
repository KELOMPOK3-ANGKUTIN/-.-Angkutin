<?php
if (!defined("ANGKUTIN_ADMIN")) {
    http_response_code(403);
    exit("Akses ditolak.");
}

// Statistik akun pelanggan & kurir
$statAkun = [
    "total" => 0,
    "pelanggan" => 0,
    "kurir" => 0,
    "aktif" => 0,
    "nonaktif" => 0
];

$resStatAkun = mysqli_query(
    $conn,
    "SELECT role, status_akun, COUNT(*) AS jml
     FROM users
     WHERE role IN ('pelanggan', 'kurir')
     GROUP BY role, status_akun"
);
if ($resStatAkun) {
    while ($r = mysqli_fetch_assoc($resStatAkun)) {
        $j = (int) $r["jml"];
        $statAkun["total"] += $j;
        if ($r["role"] === "pelanggan") $statAkun["pelanggan"] += $j;
        if ($r["role"] === "kurir") $statAkun["kurir"] += $j;
        if ($r["status_akun"] === "aktif") $statAkun["aktif"] += $j;
        if ($r["status_akun"] === "nonaktif") $statAkun["nonaktif"] += $j;
    }
}

$filterRole = $_GET["role"] ?? "semua";
if (!in_array($filterRole, ["semua", "pelanggan", "kurir"], true)) {
    $filterRole = "semua";
}

$filterStatusAkun = $_GET["status_akun"] ?? "semua";
if (!in_array($filterStatusAkun, ["semua", "aktif", "nonaktif"], true)) {
    $filterStatusAkun = "semua";
}

$cariUser = trim($_GET["q"] ?? "");

$whereAkun = ["u.role IN ('pelanggan', 'kurir')"];
$typesAkun = "";
$paramsAkun = [];

if ($filterRole !== "semua") {
    $whereAkun[] = "u.role = ?";
    $typesAkun .= "s";
    $paramsAkun[] = $filterRole;
}
if ($filterStatusAkun !== "semua") {
    $whereAkun[] = "u.status_akun = ?";
    $typesAkun .= "s";
    $paramsAkun[] = $filterStatusAkun;
}
if ($cariUser !== "") {
    $whereAkun[] = "(u.username LIKE ? OR u.email LIKE ?)";
    $typesAkun .= "ss";
    $likeUser = "%" . $cariUser . "%";
    $paramsAkun[] = $likeUser;
    $paramsAkun[] = $likeUser;
}

$sqlAkun = "SELECT
                u.id,
                u.username,
                u.email,
                u.role,
                u.status_akun,
                u.created_at,
                (SELECT COUNT(*) FROM pesanan p WHERE p.user_id = u.id) AS jumlah_pesanan,
                (SELECT COUNT(*) FROM pesanan p WHERE p.kurir_id = u.id) AS jumlah_tugas
            FROM users u
            WHERE " . implode(" AND ", $whereAkun) . "
            ORDER BY u.role ASC, u.created_at DESC";

$stmtAkun = mysqli_prepare($conn, $sqlAkun);
$daftarAkun = [];
if ($stmtAkun) {
    if ($typesAkun !== "") {
        mysqli_stmt_bind_param($stmtAkun, $typesAkun, ...$paramsAkun);
    }
    mysqli_stmt_execute($stmtAkun);
    $resAkun = mysqli_stmt_get_result($stmtAkun);
    while ($row = mysqli_fetch_assoc($resAkun)) {
        $daftarAkun[] = $row;
    }
    mysqli_stmt_close($stmtAkun);
}

$currentAkunQuery = http_build_query([
    "role" => $filterRole,
    "status_akun" => $filterStatusAkun,
    "q" => $cariUser
]);
?>

<section class="stats-grid stats-5">
    <div class="stat-card">
        <div class="stat-top">
            <span class="stat-label">Total Akun</span>
            <span class="stat-dot"></span>
        </div>
        <strong class="stat-value"><?= $statAkun["total"] ?></strong>
        <span class="stat-sub">Pelanggan &amp; Kurir</span>
    </div>
    <div class="stat-card accent-blue">
        <div class="stat-top">
            <span class="stat-label">Akun Pelanggan</span>
            <span class="stat-dot blue"></span>
        </div>
        <strong class="stat-value"><?= $statAkun["pelanggan"] ?></strong>
        <span class="stat-sub">Pengguna terdaftar</span>
    </div>
    <div class="stat-card accent-amber">
        <div class="stat-top">
            <span class="stat-label">Akun Kurir</span>
            <span class="stat-dot amber"></span>
        </div>
        <strong class="stat-value"><?= $statAkun["kurir"] ?></strong>
        <span class="stat-sub">Kurir pengangkutan</span>
    </div>
    <div class="stat-card accent-green">
        <div class="stat-top">
            <span class="stat-label">Akun Aktif</span>
            <span class="stat-dot green"></span>
        </div>
        <strong class="stat-value"><?= $statAkun["aktif"] ?></strong>
        <span class="stat-sub">Bisa login &amp; aktif</span>
    </div>
    <div class="stat-card accent-red">
        <div class="stat-top">
            <span class="stat-label">Akun Nonaktif</span>
            <span class="stat-dot red"></span>
        </div>
        <strong class="stat-value"><?= $statAkun["nonaktif"] ?></strong>
        <span class="stat-sub">Diblokir sementara</span>
    </div>
</section>

<section class="panel">
    <div class="panel-header">
        <div>
            <h2>Daftar Akun Pelanggan &amp; Kurir</h2>
            <p>Nonaktifkan sementara untuk memblokir login, atau hapus permanen tanpa menghilangkan rekap penghasilan.</p>
        </div>
        <span class="pill-tag"><?= count($daftarAkun) ?> akun ditemukan</span>
    </div>

    <form class="filter-bar" method="GET" action="index.php" style="margin-bottom:18px;">
        <input type="hidden" name="page" value="akun">

        <div class="filter-field">
            <label for="cariAkunUser">Cari Username / Email</label>
            <input
                type="text"
                id="cariAkunUser"
                name="q"
                class="input-control"
                value="<?= e($cariUser) ?>"
                placeholder="Cari username atau email..."
            >
        </div>

        <div class="filter-field">
            <label for="filterRole">Role Akun</label>
            <select id="filterRole" name="role" class="select-control">
                <option value="semua" <?= $filterRole === "semua" ? "selected" : "" ?>>Semua Role</option>
                <option value="pelanggan" <?= $filterRole === "pelanggan" ? "selected" : "" ?>>Pelanggan</option>
                <option value="kurir" <?= $filterRole === "kurir" ? "selected" : "" ?>>Kurir</option>
            </select>
        </div>

        <div class="filter-field">
            <label for="filterStatusAkun">Status Akun</label>
            <select id="filterStatusAkun" name="status_akun" class="select-control">
                <option value="semua" <?= $filterStatusAkun === "semua" ? "selected" : "" ?>>Semua Status</option>
                <option value="aktif" <?= $filterStatusAkun === "aktif" ? "selected" : "" ?>>Aktif</option>
                <option value="nonaktif" <?= $filterStatusAkun === "nonaktif" ? "selected" : "" ?>>Nonaktif</option>
            </select>
        </div>

        <div class="filter-actions">
            <button type="submit" class="btn btn-blue">Filter</button>
            <a href="index.php?page=akun" class="btn btn-outline">Reset</a>
        </div>
    </form>

    <div class="table-wrapper">
        <table class="table-compact">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Pengguna</th>
                    <th>Role</th>
                    <th>Status Akun</th>
                    <th>Aktivitas</th>
                    <th>Terdaftar</th>
                    <th>Aksi Kelola</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($daftarAkun)): ?>
                    <tr>
                        <td colspan="7">
                            <div class="empty-state">
                                <strong>Belum ada akun yang sesuai</strong>
                                <p>Coba ubah filter role, status akun, atau kata kunci pencarian.</p>
                            </div>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($daftarAkun as $akun): ?>
                        <?php $isAktif = ($akun["status_akun"] === "aktif"); ?>
                        <tr>
                            <td>#<?= e($akun["id"]) ?></td>
                            <td>
                                <strong><?= e($akun["username"]) ?></strong><br>
                                <span class="muted-text"><?= e($akun["email"]) ?></span>
                            </td>
                            <td>
                                <span class="badge badge-<?= e($akun["role"]) ?>">
                                    <?= $akun["role"] === "kurir" ? "Kurir" : "Pelanggan" ?>
                                </span>
                            </td>
                            <td>
                                <span class="badge badge-<?= e($akun["status_akun"]) ?>">
                                    <?= $isAktif ? "Aktif" : "Nonaktif" ?>
                                </span>
                            </td>
                            <td>
                                <?php if ($akun["role"] === "kurir"): ?>
                                    <strong><?= (int) $akun["jumlah_tugas"] ?></strong> tugas angkut
                                <?php else: ?>
                                    <strong><?= (int) $akun["jumlah_pesanan"] ?></strong> pesanan
                                <?php endif; ?>
                            </td>
                            <td class="muted-text">
                                <?= e(date("d M Y", strtotime($akun["created_at"]))) ?>
                            </td>
                            <td>
                                <div style="display:flex;gap:8px;flex-wrap:wrap;">
                                    <form method="POST" action="index.php"
                                          onsubmit="return confirm('<?= $isAktif ? 'Nonaktifkan akun ' . e($akun['username']) . '? Pengguna tidak akan bisa login.' : 'Aktifkan kembali akun ' . e($akun['username']) . '?' ?>');">
                                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_admin"]) ?>">
                                        <input type="hidden" name="aksi" value="toggle_akun">
                                        <input type="hidden" name="redirect_page" value="akun">
                                        <input type="hidden" name="redirect_query" value="<?= e($currentAkunQuery) ?>">
                                        <input type="hidden" name="target_user_id" value="<?= e($akun["id"]) ?>">

                                        <button type="submit" class="btn btn-sm <?= $isAktif ? 'btn-warning' : 'btn-success' ?>">
                                            <?= $isAktif ? "Nonaktifkan" : "Aktifkan" ?>
                                        </button>
                                    </form>

                                    <form method="POST" action="index.php"
                                          onsubmit="return confirm('Hapus PERMANEN akun <?= e($akun['username']) ?> (<?= e($akun['role']) ?>)? Tindakan ini tidak bisa dibatalkan.');">
                                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_admin"]) ?>">
                                        <input type="hidden" name="aksi" value="hapus_akun">
                                        <input type="hidden" name="redirect_page" value="akun">
                                        <input type="hidden" name="redirect_query" value="<?= e($currentAkunQuery) ?>">
                                        <input type="hidden" name="target_user_id" value="<?= e($akun["id"]) ?>">

                                        <button type="submit" class="btn btn-sm btn-danger">
                                            Hapus Akun
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
