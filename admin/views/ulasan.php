<?php
if (!defined("ANGKUTIN_ADMIN")) {
    http_response_code(403);
    exit("Akses ditolak.");
}

// Statistik rating
$statUlasan = [
    "total" => 0,
    "avg" => 0.0,
    "bintang" => [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0]
];

$resStatUlasan = mysqli_query(
    $conn,
    "SELECT rating, COUNT(*) AS jml FROM ulasan GROUP BY rating"
);
$totalSkor = 0;
if ($resStatUlasan) {
    while ($row = mysqli_fetch_assoc($resStatUlasan)) {
        $r = (int) $row["rating"];
        $j = (int) $row["jml"];
        $statUlasan["total"] += $j;
        $totalSkor += ($r * $j);
        if (isset($statUlasan["bintang"][$r])) {
            $statUlasan["bintang"][$r] = $j;
        }
    }
}
if ($statUlasan["total"] > 0) {
    $statUlasan["avg"] = round($totalSkor / $statUlasan["total"], 1);
}

$filterRating = isset($_GET["rating"]) ? (int) $_GET["rating"] : 0;
if ($filterRating < 0 || $filterRating > 5) {
    $filterRating = 0;
}
$cariUlasan = trim($_GET["q"] ?? "");

$whereUlasan = [];
$typesUlasan = "";
$paramsUlasan = [];

if ($filterRating >= 1 && $filterRating <= 5) {
    $whereUlasan[] = "ul.rating = ?";
    $typesUlasan .= "i";
    $paramsUlasan[] = $filterRating;
}
if ($cariUlasan !== "") {
    $whereUlasan[] = "(us.username LIKE ? OR ul.pesan LIKE ?)";
    $typesUlasan .= "ss";
    $likeUlasan = "%" . $cariUlasan . "%";
    $paramsUlasan[] = $likeUlasan;
    $paramsUlasan[] = $likeUlasan;
}

$sqlUlasan = "SELECT ul.id, ul.rating, ul.pesan, ul.created_at, us.username, us.email
              FROM ulasan ul
              INNER JOIN users us ON us.id = ul.user_id";
if (!empty($whereUlasan)) {
    $sqlUlasan .= " WHERE " . implode(" AND ", $whereUlasan);
}
$sqlUlasan .= " ORDER BY ul.created_at DESC, ul.id DESC";

$stmtUlasan = mysqli_prepare($conn, $sqlUlasan);
$daftarUlasan = [];
if ($stmtUlasan) {
    if ($typesUlasan !== "") {
        mysqli_stmt_bind_param($stmtUlasan, $typesUlasan, ...$paramsUlasan);
    }
    mysqli_stmt_execute($stmtUlasan);
    $resUlasan = mysqli_stmt_get_result($stmtUlasan);
    while ($row = mysqli_fetch_assoc($resUlasan)) {
        $daftarUlasan[] = $row;
    }
    mysqli_stmt_close($stmtUlasan);
}

$currentUlasanQuery = http_build_query([
    "rating" => $filterRating,
    "q" => $cariUlasan
]);
?>

<section class="two-col-grid">
    <div class="panel" style="margin-bottom:0;display:flex;flex-direction:column;justify-content:center;">
        <div class="panel-header" style="margin-bottom:10px;">
            <div>
                <h2>Ringkasan Kepuasan Pelanggan</h2>
                <p>Berdasarkan seluruh ulasan yang masuk dari halaman utama.</p>
            </div>
        </div>
        <div style="display:flex;align-items:center;gap:24px;flex-wrap:wrap;">
            <div>
                <div style="font-size:44px;font-weight:800;color:var(--navy);line-height:1;">
                    <?= number_format($statUlasan["avg"], 1) ?> <span style="color:#f59e0b;font-size:32px;">★</span>
                </div>
                <p class="muted-text" style="margin-top:6px;">Dari <?= $statUlasan["total"] ?> total ulasan</p>
            </div>
        </div>
    </div>

    <div class="panel" style="margin-bottom:0;">
        <h2 style="font-size:16px;color:var(--navy);margin-bottom:12px;">Distribusi Bintang</h2>
        <div class="rating-bars">
            <?php for ($b = 5; $b >= 1; $b--): ?>
                <?php
                    $jmlB = $statUlasan["bintang"][$b];
                    $pct = $statUlasan["total"] > 0 ? round(($jmlB / $statUlasan["total"]) * 100) : 0;
                ?>
                <div class="rating-bar-row">
                    <span><?= $b ?> ★</span>
                    <div class="bar-track">
                        <div class="bar-fill" style="width:<?= $pct ?>%;"></div>
                    </div>
                    <span style="text-align:right;"><?= $jmlB ?></span>
                </div>
            <?php endfor; ?>
        </div>
    </div>
</section>

<section class="panel">
    <div class="panel-header">
        <div>
            <h2>Daftar Ulasan Masuk</h2>
            <p>Filter berdasarkan rating bintang atau cari nama pengguna dan isi komentar.</p>
        </div>
        <span class="pill-tag"><?= count($daftarUlasan) ?> ulasan ditampilkan</span>
    </div>

    <form class="filter-bar" method="GET" action="index.php" style="grid-template-columns:2fr 1fr auto;margin-bottom:18px;">
        <input type="hidden" name="page" value="ulasan">

        <div class="filter-field">
            <label for="cariUlasanInput">Cari Username atau Isi Ulasan</label>
            <input
                type="text"
                id="cariUlasanInput"
                name="q"
                class="input-control"
                value="<?= e($cariUlasan) ?>"
                placeholder="Cari nama akun atau kata di ulasan..."
            >
        </div>

        <div class="filter-field">
            <label for="filterRating">Filter Bintang</label>
            <select id="filterRating" name="rating" class="select-control">
                <option value="0" <?= $filterRating === 0 ? "selected" : "" ?>>Semua Rating</option>
                <?php for ($r = 5; $r >= 1; $r--): ?>
                    <option value="<?= $r ?>" <?= $filterRating === $r ? "selected" : "" ?>><?= $r ?> Bintang</option>
                <?php endfor; ?>
            </select>
        </div>

        <div class="filter-actions">
            <button type="submit" class="btn btn-blue">Filter</button>
            <a href="index.php?page=ulasan" class="btn btn-outline">Reset</a>
        </div>
    </form>

    <div class="table-wrapper">
        <table class="table-compact">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Pelanggan</th>
                    <th>Rating</th>
                    <th>Pesan Ulasan</th>
                    <th>Tanggal</th>
                    <th>Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($daftarUlasan)): ?>
                    <tr>
                        <td colspan="6">
                            <div class="empty-state">
                                <strong>Belum ada ulasan pelanggan</strong>
                                <p>Ulasan pelanggan yang masuk akan muncul di sini.</p>
                            </div>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($daftarUlasan as $ul): ?>
                        <tr>
                            <td>#<?= e($ul["id"]) ?></td>
                            <td>
                                <strong><?= e($ul["username"]) ?></strong><br>
                                <span class="muted-text"><?= e($ul["email"]) ?></span>
                            </td>
                            <td>
                                <div class="stars" aria-label="<?= (int) $ul["rating"] ?> dari 5 bintang">
                                    <?php for ($s = 1; $s <= 5; $s++): ?>
                                        <span class="<?= $s <= (int) $ul["rating"] ? '' : 'off' ?>">★</span>
                                    <?php endfor; ?>
                                </div>
                                <span class="muted-text"><?= (int) $ul["rating"] ?>/5</span>
                            </td>
                            <td style="max-width:440px;line-height:1.55;">
                                “<?= e($ul["pesan"]) ?>”
                            </td>
                            <td class="muted-text">
                                <?= e(date("d M Y H:i", strtotime($ul["created_at"]))) ?>
                            </td>
                            <td>
                                <form method="POST" action="index.php"
                                      onsubmit="return confirm('Hapus ulasan dari <?= e($ul['username']) ?> secara permanen?');">
                                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_admin"]) ?>">
                                    <input type="hidden" name="aksi" value="hapus_ulasan">
                                    <input type="hidden" name="redirect_page" value="ulasan">
                                    <input type="hidden" name="redirect_query" value="<?= e($currentUlasanQuery) ?>">
                                    <input type="hidden" name="ulasan_id" value="<?= e($ul["id"]) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger">
                                        Hapus
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
