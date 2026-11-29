<?php
session_start();

if (!isset($_SESSION["user_id"])) {
    header("Location: ../auth/Form%20login.php");
    exit;
}

$role = $_SESSION["role"] ?? "";
if ($role !== "pelanggan") {
    if ($role === "admin") { header("Location: ../admin/index.php"); }
    elseif ($role === "kurir") { header("Location: ../kurir/index.php"); }
    else { header("Location: ../auth/Form%20login.php"); }
    exit;
}

require_once "../koneksi.php";
require_once "../includes/pesanan_otomatis.php";

$user_id = (int) $_SESSION["user_id"];

// Status akun check
$stmtCekAkun = mysqli_prepare($conn, "SELECT status_akun FROM users WHERE id = ? LIMIT 1");
if ($stmtCekAkun) {
    mysqli_stmt_bind_param($stmtCekAkun, "i", $user_id);
    mysqli_stmt_execute($stmtCekAkun);
    $akunRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCekAkun));
    mysqli_stmt_close($stmtCekAkun);
    if (!$akunRow || $akunRow["status_akun"] !== "aktif") {
        $_SESSION = [];
        session_destroy();
        header("Location: ../auth/Form%20login.php");
        exit;
    }
}

// CSRF token for cancel
if (empty($_SESSION["csrf_pesanan_saya"])) {
    $_SESSION["csrf_pesanan_saya"] = bin2hex(random_bytes(32));
}

// Flash message
$flashMsg = "";
if (isset($_SESSION["flash_pesanan"])) {
    $flashMsg = $_SESSION["flash_pesanan"];
    unset($_SESSION["flash_pesanan"]);
}
if (isset($_SESSION["flash_pembayaran"])) {
    $flashMsg = $_SESSION["flash_pembayaran"];
    unset($_SESSION["flash_pembayaran"]);
}

// Otomatis perbarui pesanan kedaluwarsa (WIB) di database sebelum menampilkan daftar.
prosesPesananKedaluwarsa($conn);

// Fetch orders with more detail
$sql = "SELECT p.id, p.kendaraan, p.alamat_penjemputan, p.alamat_tujuan,
               p.tanggal_angkut, p.jarak_km, p.estimasi_biaya,
               p.status, p.alasan_penolakan, p.created_at,
               p.nama_pelanggan, p.nomor_whatsapp, p.catatan,
               p.bukti_pembayaran, p.status_pembayaran,
               p.foto_bukti, p.selesai_pada,
               u_kurir.username AS nama_kurir
        FROM pesanan p
        LEFT JOIN users u_kurir ON p.kurir_id = u_kurir.id
        WHERE p.user_id = ?
        ORDER BY p.created_at DESC";

$stmt = mysqli_prepare($conn, $sql);
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

$allOrders = [];
$counts = ["semua" => 0, "menunggu" => 0, "aktif" => 0, "selesai" => 0, "batal" => 0];

while ($row = mysqli_fetch_assoc($result)) {
    $allOrders[] = $row;
    $counts["semua"]++;
    switch ($row["status"]) {
        case "menunggu": $counts["menunggu"]++; break;
        case "terkonfirm": case "diproses": $counts["aktif"]++; break;
        case "selesai": $counts["selesai"]++; break;
        case "dibatalkan": case "ditolak_kurir": $counts["batal"]++; break;
    }
}
mysqli_stmt_close($stmt);
mysqli_close($conn);

function e($v) { return htmlspecialchars((string) $v, ENT_QUOTES, "UTF-8"); }
function rp($v) { return "Rp" . number_format((float) $v, 0, ",", "."); }

$labelStatus = [
    "menunggu"      => "Menunggu Konfirmasi",
    "terkonfirm"    => "Terkonfirmasi",
    "diproses"      => "Sedang Diproses",
    "selesai"       => "Selesai",
    "dibatalkan"    => "Dibatalkan",
    "ditolak_kurir" => "Ditolak Kurir"
];

$iconStatus = [
    "menunggu"      => "⏳",
    "terkonfirm"    => "✓",
    "diproses"      => "🚛",
    "selesai"       => "✅",
    "dibatalkan"    => "✕",
    "ditolak_kurir" => "⚠️"
];

$username = e($_SESSION["username"] ?? "Pelanggan");
$csrfToken = e($_SESSION["csrf_pesanan_saya"]);
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Pesanan Saya — Angkutin</title>
<?php require __DIR__ . "/../includes/favicon.php"; ?>
<style>
@import url('https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap');

:root {
    --navy: #142b49;
    --blue: #2463eb;
    --orange: #ff9d35;
    --light: #f5f7fb;
    --text: #283548;
    --muted: #6d7a8c;
    --white: #ffffff;
    --border: #e4e9f1;
    --radius: 14px;
    --green: #059669;
    --red: #dc2626;
}

* { box-sizing: border-box; margin: 0; padding: 0; }

body {
    font-family: "DM Sans", Arial, sans-serif;
    background: var(--light);
    color: var(--text);
    line-height: 1.6;
    min-height: 100vh;
}

/* ===== TOPBAR ===== */
.topbar {
    background: var(--navy);
    color: #fff;
    padding: 0 5%;
    display: flex;
    justify-content: space-between;
    align-items: center;
    min-height: 64px;
    position: sticky;
    top: 0;
    z-index: 100;
}

.topbar-brand {
    display: flex;
    align-items: center;
    gap: 10px;
    text-decoration: none;
    color: #fff;
    font-weight: 800;
    font-size: 20px;
}
.topbar-brand img {
    width: 36px;
    height: 36px;
    object-fit: contain;
    border-radius: 8px;
}
.topbar-brand span span { color: var(--orange); }

.topbar-nav {
    display: flex;
    align-items: center;
    gap: 16px;
}

.topbar-link {
    color: rgba(255,255,255,0.7);
    text-decoration: none;
    font-size: 13px;
    font-weight: 600;
    transition: color .2s;
}
.topbar-link:hover { color: #fff; }

.topbar-user {
    display: flex;
    align-items: center;
    gap: 10px;
    font-size: 13px;
    color: rgba(255,255,255,0.8);
}

.topbar-avatar {
    width: 32px;
    height: 32px;
    border-radius: 50%;
    background: rgba(255,255,255,0.15);
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: 700;
    font-size: 14px;
    color: #fff;
}

/* ===== MAIN CONTAINER ===== */
.main-container {
    max-width: 960px;
    margin: 0 auto;
    padding: 28px 16px 60px;
}

/* ===== FLASH MESSAGE ===== */
.flash-msg {
    padding: 14px 20px;
    background: #d1fae5;
    color: #065f46;
    border: 1px solid #a7f3d0;
    border-radius: 10px;
    font-size: 14px;
    font-weight: 600;
    margin-bottom: 20px;
    display: flex;
    align-items: center;
    gap: 10px;
    animation: slideDown .3s ease;
}

@keyframes slideDown {
    from { opacity: 0; transform: translateY(-10px); }
    to { opacity: 1; transform: translateY(0); }
}

/* ===== PAGE HEADER ===== */
.page-header {
    margin-bottom: 24px;
}

.page-header h1 {
    font-size: 26px;
    font-weight: 800;
    color: var(--navy);
    letter-spacing: -0.5px;
}

.page-header p {
    font-size: 14px;
    color: var(--muted);
    margin-top: 4px;
}

/* ===== STAT CARDS ===== */
.stat-cards {
    display: grid;
    grid-template-columns: repeat(5, 1fr);
    gap: 12px;
    margin-bottom: 24px;
}

.stat-card {
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: 12px;
    padding: 16px;
    text-align: center;
    transition: transform .2s, box-shadow .2s;
}

.stat-card:hover {
    transform: translateY(-2px);
    box-shadow: 0 6px 20px rgba(20,43,73,0.06);
}

.stat-number {
    font-size: 28px;
    font-weight: 800;
    color: var(--navy);
    line-height: 1.1;
}

.stat-label {
    font-size: 11px;
    color: var(--muted);
    font-weight: 600;
    margin-top: 4px;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.stat-card.active .stat-number { color: var(--blue); }
.stat-card.waiting .stat-number { color: var(--orange); }
.stat-card.done .stat-number { color: var(--green); }
.stat-card.cancel .stat-number { color: var(--red); }

/* ===== FILTER TABS ===== */
.filter-tabs {
    display: flex;
    gap: 6px;
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: 12px;
    padding: 6px;
    margin-bottom: 20px;
    overflow-x: auto;
}

.filter-tab {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 10px 18px;
    border: none;
    background: transparent;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 700;
    color: var(--muted);
    cursor: pointer;
    white-space: nowrap;
    transition: all .2s;
}

.filter-tab:hover { color: var(--navy); background: var(--light); }

.filter-tab.active {
    background: var(--navy);
    color: #fff;
}

.filter-tab .tab-count {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 22px;
    height: 22px;
    padding: 0 6px;
    border-radius: 20px;
    background: rgba(0,0,0,0.08);
    font-size: 11px;
    font-weight: 800;
}

.filter-tab.active .tab-count {
    background: rgba(255,255,255,0.2);
}

/* ===== ORDER CARDS ===== */
.order-list { display: flex; flex-direction: column; gap: 14px; }

.order-card {
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: var(--radius);
    overflow: hidden;
    transition: transform .2s, box-shadow .2s;
}

.order-card:hover {
    transform: translateY(-2px);
    box-shadow: 0 8px 24px rgba(20,43,73,0.06);
}

/* Card Header */
.oc-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 16px 20px;
    border-bottom: 1px solid #f1f5f9;
    gap: 12px;
    flex-wrap: wrap;
}

.oc-id {
    font-size: 15px;
    font-weight: 800;
    color: var(--navy);
}

.oc-date {
    font-size: 12px;
    color: var(--muted);
    font-weight: 500;
}

.oc-badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 14px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: 700;
}
.oc-badge.menunggu { background: #fff7ed; color: #c2410c; }
.oc-badge.terkonfirm { background: #dbeafe; color: #1d4ed8; }
.oc-badge.diproses { background: #fef3c7; color: #92400e; }
.oc-badge.selesai { background: #d1fae5; color: #065f46; }
.oc-badge.dibatalkan { background: #fee2e2; color: #991b1b; }
.oc-badge.ditolak_kurir { background: #fee2e2; color: #991b1b; }

/* Card Body */
.oc-body { padding: 18px 20px; }

/* Route visualization */
.oc-route {
    display: flex;
    align-items: flex-start;
    gap: 14px;
    margin-bottom: 16px;
}

.oc-route-line {
    display: flex;
    flex-direction: column;
    align-items: center;
    padding-top: 2px;
    flex-shrink: 0;
}

.oc-dot {
    width: 12px;
    height: 12px;
    border-radius: 50%;
    border: 3px solid var(--blue);
    background: #fff;
    flex-shrink: 0;
}
.oc-dot.dest { border-color: #db2777; }

.oc-line {
    width: 2px;
    height: 28px;
    background: #cbd5e1;
}

.oc-route-addrs { flex: 1; min-width: 0; }

.oc-addr {
    margin-bottom: 10px;
}

.oc-addr-label {
    font-size: 10px;
    font-weight: 700;
    color: var(--muted);
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.oc-addr-text {
    font-size: 14px;
    font-weight: 600;
    color: var(--navy);
    overflow-wrap: anywhere;
}

/* Detail row */
.oc-details {
    display: flex;
    gap: 20px;
    flex-wrap: wrap;
    padding: 14px 0;
    border-top: 1px solid #f1f5f9;
    border-bottom: 1px solid #f1f5f9;
    margin-bottom: 14px;
}

.oc-detail-item {
    display: flex;
    flex-direction: column;
    gap: 2px;
}

.oc-detail-label {
    font-size: 10px;
    font-weight: 700;
    color: var(--muted);
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.oc-detail-value {
    font-size: 14px;
    font-weight: 600;
    color: var(--navy);
}

/* Price section */
.oc-price-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
}

.oc-price {
    font-size: 22px;
    font-weight: 800;
    color: var(--blue);
}

.oc-price small {
    font-size: 11px;
    color: var(--muted);
    font-weight: 500;
    display: block;
}

/* Rejection reason */
.oc-reason {
    margin-top: 12px;
    padding: 12px 16px;
    background: #fef2f2;
    border: 1px solid #fecaca;
    border-radius: 8px;
    font-size: 13px;
    color: #991b1b;
}
.oc-reason strong { display: block; margin-bottom: 2px; font-size: 12px; }

/* Kurir info */
.oc-kurir {
    margin-top: 10px;
    font-size: 13px;
    color: var(--muted);
}
.oc-kurir strong { color: var(--navy); }

/* Catatan */
.oc-catatan {
    margin-top: 10px;
    font-size: 13px;
    color: var(--muted);
    font-style: italic;
}

/* Card Footer Actions */
.oc-actions {
    display: flex;
    gap: 10px;
    padding: 14px 20px;
    background: #fafbfc;
    border-top: 1px solid #f1f5f9;
    flex-wrap: wrap;
}

.btn-action {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 9px 18px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 700;
    text-decoration: none;
    border: none;
    cursor: pointer;
    transition: all .2s;
}

.btn-invoice {
    background: var(--navy);
    color: #fff;
}
.btn-invoice:hover { background: #1e3a5f; }

.btn-cancel {
    background: #fff;
    color: var(--red);
    border: 1px solid #fecaca;
}
.btn-cancel:hover { background: #fef2f2; }

/* ===== PROGRESS STEPPER ===== */
.oc-stepper {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 16px 20px 6px;
    gap: 4px;
}

.step {
    display: flex;
    flex-direction: column;
    align-items: center;
    flex: 1;
    position: relative;
}

.step-dot {
    width: 24px;
    height: 24px;
    border-radius: 50%;
    background: #e2e8f0;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 11px;
    color: #94a3b8;
    font-weight: 700;
    position: relative;
    z-index: 2;
}

.step.done .step-dot {
    background: var(--green);
    color: #fff;
}

.step.current .step-dot {
    background: var(--blue);
    color: #fff;
    box-shadow: 0 0 0 4px rgba(36,99,235,0.15);
}

.step.failed .step-dot {
    background: var(--red);
    color: #fff;
}

.step-label {
    font-size: 10px;
    color: #94a3b8;
    font-weight: 600;
    margin-top: 6px;
    text-align: center;
    white-space: nowrap;
}

.step.done .step-label { color: var(--green); }
.step.current .step-label { color: var(--blue); font-weight: 700; }
.step.failed .step-label { color: var(--red); }

.step-line {
    flex: 1;
    height: 3px;
    background: #e2e8f0;
    margin-top: -20px;
    align-self: center;
}

.step-line.done { background: var(--green); }

/* ===== EMPTY STATE ===== */
.empty-state {
    text-align: center;
    padding: 60px 20px;
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: var(--radius);
}

.empty-icon {
    font-size: 56px;
    margin-bottom: 16px;
}

.empty-state h3 {
    font-size: 20px;
    color: var(--navy);
    margin-bottom: 8px;
}

.empty-state p {
    font-size: 14px;
    color: var(--muted);
    margin-bottom: 20px;
}

.btn-order {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 12px 24px;
    background: var(--blue);
    color: #fff;
    text-decoration: none;
    border-radius: 10px;
    font-weight: 700;
    font-size: 14px;
    transition: background .2s;
}
.btn-order:hover { background: #174ec9; }

/* ===== CANCEL MODAL ===== */
.modal-overlay {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(0,0,0,0.45);
    z-index: 200;
    justify-content: center;
    align-items: center;
    padding: 20px;
}

.modal-overlay.show { display: flex; }

.modal-box {
    background: var(--white);
    border-radius: 16px;
    max-width: 420px;
    width: 100%;
    padding: 32px;
    text-align: center;
    animation: modalIn .2s ease;
}

@keyframes modalIn {
    from { opacity: 0; transform: scale(0.95); }
    to { opacity: 1; transform: scale(1); }
}

.modal-icon {
    font-size: 48px;
    margin-bottom: 12px;
}

.modal-box h3 {
    font-size: 18px;
    color: var(--navy);
    margin-bottom: 8px;
}

.modal-box p {
    font-size: 14px;
    color: var(--muted);
    margin-bottom: 24px;
}

.modal-actions {
    display: flex;
    gap: 10px;
    justify-content: center;
}

.modal-btn {
    padding: 10px 24px;
    border-radius: 8px;
    font-size: 14px;
    font-weight: 700;
    border: none;
    cursor: pointer;
    transition: all .2s;
}

.modal-btn.cancel-confirm {
    background: var(--red);
    color: #fff;
}
.modal-btn.cancel-confirm:hover { background: #b91c1c; }

.modal-btn.cancel-close {
    background: #f1f5f9;
    color: var(--navy);
}
.modal-btn.cancel-close:hover { background: #e2e8f0; }

/* ===== RESPONSIVE ===== */
@media (max-width: 700px) {
    .stat-cards { grid-template-columns: repeat(3, 1fr); }
    .filter-tabs { gap: 4px; padding: 4px; }
    .filter-tab { padding: 8px 12px; font-size: 12px; }
    .oc-header { padding: 14px 16px; }
    .oc-body { padding: 14px 16px; }
    .oc-actions { padding: 12px 16px; }
    .oc-stepper { padding: 12px 12px 4px; }
    .step-label { font-size: 9px; }
    .oc-details { gap: 12px; }
    .topbar { padding: 0 3%; }
}

@media (max-width: 480px) {
    .stat-cards { grid-template-columns: repeat(2, 1fr); }
    .stat-number { font-size: 22px; }
    .oc-price { font-size: 18px; }
    .page-header h1 { font-size: 22px; }
}
</style>
</head>
<body>

<!-- TOPBAR -->
<header class="topbar">
    <a href="../Halaman_utama.php" class="topbar-brand">
        <img src="../Gambar/Logo_Usaha.png" alt="Logo Angkutin">
        <span>Angkut<span>in.</span></span>
    </a>
    <div class="topbar-nav">
        <a href="../Halaman_utama.php" class="topbar-link">Beranda</a>
        <a href="../Halaman_utama.php#pemesanan" class="topbar-link">Pesan Lagi</a>
        <div class="topbar-user">
            <div class="topbar-avatar"><?= strtoupper(substr($username, 0, 1)) ?></div>
            <span><?= $username ?></span>
        </div>
    </div>
</header>

<div class="main-container">

    <?php if ($flashMsg !== ""): ?>
    <div class="flash-msg" id="flashMsg">
        ✓ <?= e($flashMsg) ?>
    </div>
    <script>
    setTimeout(function(){
        var el = document.getElementById('flashMsg');
        if(el){ el.style.opacity='0'; el.style.transition='opacity .4s'; setTimeout(function(){ el.remove(); }, 400); }
    }, 4000);
    </script>
    <?php endif; ?>

    <!-- PAGE HEADER -->
    <div class="page-header">
        <h1>Pesanan Saya</h1>
        <p>Pantau status pesanan jasa angkut barang kamu di sini.</p>
    </div>

    <!-- STAT CARDS -->
    <div class="stat-cards">
        <div class="stat-card">
            <div class="stat-number"><?= $counts["semua"] ?></div>
            <div class="stat-label">Total Pesanan</div>
        </div>
        <div class="stat-card waiting">
            <div class="stat-number"><?= $counts["menunggu"] ?></div>
            <div class="stat-label">Menunggu</div>
        </div>
        <div class="stat-card active">
            <div class="stat-number"><?= $counts["aktif"] ?></div>
            <div class="stat-label">Aktif</div>
        </div>
        <div class="stat-card done">
            <div class="stat-number"><?= $counts["selesai"] ?></div>
            <div class="stat-label">Selesai</div>
        </div>
        <div class="stat-card cancel">
            <div class="stat-number"><?= $counts["batal"] ?></div>
            <div class="stat-label">Batal</div>
        </div>
    </div>

    <!-- FILTER TABS -->
    <div class="filter-tabs" id="filterTabs">
        <button class="filter-tab active" data-filter="semua">
            Semua <span class="tab-count"><?= $counts["semua"] ?></span>
        </button>
        <button class="filter-tab" data-filter="menunggu">
            ⏳ Menunggu <span class="tab-count"><?= $counts["menunggu"] ?></span>
        </button>
        <button class="filter-tab" data-filter="aktif">
            🚛 Aktif <span class="tab-count"><?= $counts["aktif"] ?></span>
        </button>
        <button class="filter-tab" data-filter="selesai">
            ✅ Selesai <span class="tab-count"><?= $counts["selesai"] ?></span>
        </button>
        <button class="filter-tab" data-filter="batal">
            ✕ Batal <span class="tab-count"><?= $counts["batal"] ?></span>
        </button>
    </div>

    <?php if (empty($allOrders)): ?>
    <!-- EMPTY STATE -->
    <div class="empty-state">
        <div class="empty-icon">📦</div>
        <h3>Belum ada pesanan</h3>
        <p>Pesanan yang kamu buat akan muncul di halaman ini. Yuk, mulai pesan layanan angkut barang!</p>
        <a href="../Halaman_utama.php#pemesanan" class="btn-order">🚛 Buat Pesanan Sekarang</a>
    </div>
    <?php else: ?>

    <!-- ORDER LIST -->
    <div class="order-list" id="orderList">
    <?php foreach ($allOrders as $p):
        $st = $p["status"];
        $infoBatal = in_array($st, ["dibatalkan", "ditolak_kurir", "ditolak"], true)
            ? tentukanSumberPembatalan($p)
            : null;
        $isPesananGagal = ($infoBatal !== null && $infoBatal["kategori"] === "gagal_sistem");
        $label = $infoBatal ? $infoBatal["label"] : ($labelStatus[$st] ?? "Tidak diketahui");
        $icon = $isPesananGagal ? "⚠️" : ($iconStatus[$st] ?? "?");
        $tgl = date("d M Y, H:i", strtotime($p["created_at"]));
        $tglAngkut = date("d M Y", strtotime($p["tanggal_angkut"]));

        // Determine filter group
        $filterGroup = "semua";
        if ($st === "menunggu") $filterGroup = "menunggu";
        elseif (in_array($st, ["terkonfirm", "diproses"])) $filterGroup = "aktif";
        elseif ($st === "selesai") $filterGroup = "selesai";
        elseif (in_array($st, ["dibatalkan", "ditolak_kurir", "ditolak"])) $filterGroup = "batal";

        // Stepper
        $steps = ["Dipesan", "Konfirmasi", "Diproses", "Selesai"];
        $currentStep = 0;
        if ($st === "menunggu") $currentStep = 0;
        elseif ($st === "terkonfirm") $currentStep = 1;
        elseif ($st === "diproses") $currentStep = 2;
        elseif ($st === "selesai") $currentStep = 3;
        $isFailed = in_array($st, ["dibatalkan", "ditolak_kurir", "ditolak"]);

        $canInvoice = in_array($st, ["terkonfirm", "diproses", "selesai", "dibatalkan", "ditolak_kurir", "ditolak"], true);
        $canHubungiAdmin = $isFailed;
        $canCancel = ($st === "menunggu");
        $waAdminUrl = $canHubungiAdmin ? buatLinkWhatsAppAdmin($p, $label) : "";
    ?>
    <div class="order-card" data-group="<?= e($filterGroup) ?>">
        <!-- STEPPER (only for non-failed) -->
        <?php if (!$isFailed): ?>
        <div class="oc-stepper">
            <?php foreach ($steps as $i => $stepLabel): ?>
                <?php if ($i > 0): ?>
                    <div class="step-line <?= $i <= $currentStep ? 'done' : '' ?>"></div>
                <?php endif; ?>
                <div class="step <?php
                    if ($i < $currentStep) echo 'done';
                    elseif ($i === $currentStep) echo 'current';
                ?>">
                    <div class="step-dot">
                        <?php if ($i < $currentStep): ?>✓<?php elseif ($i === $currentStep): ?><?= $i + 1 ?><?php else: ?><?= $i + 1 ?><?php endif; ?>
                    </div>
                    <span class="step-label"><?= $stepLabel ?></span>
                </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- HEADER -->
        <div class="oc-header">
            <div>
                <span class="oc-id">Pesanan #<?= e($p["id"]) ?></span>
                <span class="oc-date"> • <?= e($tgl) ?></span>
            </div>
            <span class="oc-badge <?= e($st) ?>"><?= $icon ?> <?= e($label) ?></span>
        </div>

        <!-- BODY -->
        <div class="oc-body">
            <!-- Route -->
            <div class="oc-route">
                <div class="oc-route-line">
                    <div class="oc-dot"></div>
                    <div class="oc-line"></div>
                    <div class="oc-dot dest"></div>
                </div>
                <div class="oc-route-addrs">
                    <div class="oc-addr">
                        <div class="oc-addr-label">Penjemputan</div>
                        <div class="oc-addr-text"><?= e($p["alamat_penjemputan"]) ?></div>
                    </div>
                    <div class="oc-addr">
                        <div class="oc-addr-label">Tujuan</div>
                        <div class="oc-addr-text"><?= e($p["alamat_tujuan"]) ?></div>
                    </div>
                </div>
            </div>

            <!-- Details -->
            <div class="oc-details">
                <div class="oc-detail-item">
                    <span class="oc-detail-label">Kendaraan</span>
                    <span class="oc-detail-value">🚛 <?= e($p["kendaraan"]) ?></span>
                </div>
                <div class="oc-detail-item">
                    <span class="oc-detail-label">Tanggal Angkut</span>
                    <span class="oc-detail-value">📅 <?= e($tglAngkut) ?></span>
                </div>
                <div class="oc-detail-item">
                    <span class="oc-detail-label">Jarak</span>
                    <span class="oc-detail-value"><?= e($p["jarak_km"]) ?> km</span>
                </div>
                <?php if (!empty($p["nama_kurir"])): ?>
                <div class="oc-detail-item">
                    <span class="oc-detail-label">Kurir</span>
                    <span class="oc-detail-value">👤 <?= e($p["nama_kurir"]) ?></span>
                </div>
                <?php endif; ?>
            </div>

            <!-- Price -->
            <div class="oc-price-row">
                <div class="oc-price">
                    <?= rp($p["estimasi_biaya"]) ?>
                    <small>Estimasi Biaya</small>
                </div>
            </div>

            <?php if (!empty($p["catatan"])): ?>
            <div class="oc-catatan">📝 <?= e($p["catatan"]) ?></div>
            <?php endif; ?>

            <?php if ($infoBatal !== null): ?>
            <div class="oc-reason">
                <strong><?= e($infoBatal["label"]) ?> (<?= e($infoBatal["sumber"]) ?>):</strong>
                <?= e($infoBatal["keterangan"]) ?>
            </div>
            <?php endif; ?>

            <?php if (!empty($p["selesai_pada"]) && $st === "selesai"): ?>
            <div class="oc-kurir">
                Diselesaikan pada: <strong><?= e(date("d M Y, H:i", strtotime($p["selesai_pada"]))) ?></strong>
            </div>
            <?php endif; ?>
        </div>

        <!-- ACTIONS -->
        <?php if ($canInvoice || $canCancel || $canHubungiAdmin): ?>
        <div class="oc-actions">
            <?php if ($canInvoice): ?>
            <a href="invoice.php?id=<?= (int)$p["id"] ?>" class="btn-action btn-invoice" target="_blank">
                📄 Lihat Invoice
            </a>
            <?php endif; ?>

            <?php if ($canHubungiAdmin): ?>
            <a href="<?= e($waAdminUrl) ?>"
               class="btn-action"
               style="background:#16a34a;color:#fff;border-color:#16a34a;"
               target="_blank" rel="noopener">
                💬 Hubungi Admin
            </a>
            <?php endif; ?>

            <?php if ($canCancel): ?>
            <button type="button" class="btn-action btn-cancel" onclick="showCancelModal(<?= (int)$p["id"] ?>)">
                ✕ Batalkan Pesanan
            </button>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
    </div>

    <?php endif; ?>
</div>

<!-- CANCEL MODAL -->
<div class="modal-overlay" id="cancelModal">
    <div class="modal-box">
        <div class="modal-icon">⚠️</div>
        <h3>Batalkan Pesanan?</h3>
        <p>Pesanan yang sudah dibatalkan tidak dapat dikembalikan. Yakin ingin membatalkan?</p>
        <form method="POST" action="batalkan.php" id="cancelForm">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <input type="hidden" name="pesanan_id" id="cancelPesananId" value="">
            <div class="modal-actions">
                <button type="button" class="modal-btn cancel-close" onclick="closeCancelModal()">Tidak Jadi</button>
                <button type="submit" class="modal-btn cancel-confirm">Ya, Batalkan</button>
            </div>
        </form>
    </div>
</div>

<script>
// Filter tabs
document.querySelectorAll('.filter-tab').forEach(function(tab) {
    tab.addEventListener('click', function() {
        document.querySelectorAll('.filter-tab').forEach(function(t) { t.classList.remove('active'); });
        this.classList.add('active');

        var filter = this.getAttribute('data-filter');
        document.querySelectorAll('.order-card').forEach(function(card) {
            if (filter === 'semua' || card.getAttribute('data-group') === filter) {
                card.style.display = '';
            } else {
                card.style.display = 'none';
            }
        });
    });
});

// Cancel modal
function showCancelModal(id) {
    document.getElementById('cancelPesananId').value = id;
    document.getElementById('cancelModal').classList.add('show');
}

function closeCancelModal() {
    document.getElementById('cancelModal').classList.remove('show');
}

document.getElementById('cancelModal').addEventListener('click', function(e) {
    if (e.target === this) closeCancelModal();
});
</script>

</body>
</html>
