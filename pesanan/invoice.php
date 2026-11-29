<?php
session_start();

$role = $_SESSION["role"] ?? "";
if (!isset($_SESSION["user_id"]) || !in_array($role, ["pelanggan", "admin"], true)) {
    header("Location: ../auth/Form%20login.php");
    exit;
}

require_once "../koneksi.php";
require_once "../includes/pesanan_otomatis.php";

// Sinkronkan status kedaluwarsa (WIB) sebelum membaca invoice.
prosesPesananKedaluwarsa($conn);

$user_id = (int) $_SESSION["user_id"];
$pesanan_id = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$pesanan_id) {
    http_response_code(400);
    exit("ID pesanan tidak valid.");
}

if ($role === "admin") {
    $sql = "SELECT p.*, u_kurir.username AS nama_kurir
            FROM pesanan p
            LEFT JOIN users u_kurir ON p.kurir_id = u_kurir.id
            WHERE p.id = ?
            LIMIT 1";
    $stmt = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param($stmt, "i", $pesanan_id);
} else {
    $sql = "SELECT p.*, u_kurir.username AS nama_kurir
            FROM pesanan p
            LEFT JOIN users u_kurir ON p.kurir_id = u_kurir.id
            WHERE p.id = ? AND p.user_id = ?
            LIMIT 1";
    $stmt = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param($stmt, "ii", $pesanan_id, $user_id);
}

mysqli_stmt_execute($stmt);
$p = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);

if (!$p) {
    http_response_code(404);
    exit("Pesanan tidak ditemukan atau Anda tidak memiliki akses ke invoice ini.");
}

$statusBoleh = ["terkonfirm", "diproses", "selesai", "dibatalkan", "ditolak_kurir", "ditolak"];
if (!in_array($p["status"], $statusBoleh, true)) {
    http_response_code(403);
    exit("Invoice belum tersedia untuk status pesanan ini.");
}

mysqli_close($conn);

function e($v) { return htmlspecialchars((string) $v, ENT_QUOTES, "UTF-8"); }
function rp($v) { return "Rp" . number_format((float) $v, 0, ",", "."); }

$tglPesan = date("d F Y", strtotime($p["created_at"]));
$tglAngkut = date("d F Y", strtotime($p["tanggal_angkut"]));
$nomorInvoice = "INV-" . str_pad($p["id"], 5, "0", STR_PAD_LEFT);

$infoBatal = in_array($p["status"], ["dibatalkan", "ditolak_kurir", "ditolak"], true)
    ? tentukanSumberPembatalan($p)
    : null;

$statusLabel = [
    "terkonfirm" => "Terkonfirmasi",
    "diproses"   => "Sedang Diproses",
    "selesai"    => "Selesai"
];
$statusText = $infoBatal ? $infoBatal["label"] : ($statusLabel[$p["status"]] ?? $p["status"]);
$statusBadgeClass = $infoBatal ? ($infoBatal["kategori"] === "gagal_sistem" ? "gagal" : "dibatalkan") : $p["status"];

$pembayaranLabel = [
    "diunggah"    => "Sudah Diunggah",
    "terverifikasi" => "Terverifikasi",
    "belum"       => "Belum Dibayar"
];
$pembayaranText = $pembayaranLabel[$p["status_pembayaran"] ?? "belum"] ?? ($p["status_pembayaran"] ?? "Belum Dibayar");
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Invoice <?= e($nomorInvoice) ?> — Angkutin</title>
<?php require __DIR__ . "/../includes/favicon.php"; ?>
<style>
@import url('https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap');

* { box-sizing: border-box; margin: 0; padding: 0; }

body {
    font-family: "DM Sans", Arial, sans-serif;
    background: #f0f2f5;
    color: #1e293b;
    line-height: 1.6;
}

.invoice-wrapper {
    max-width: 800px;
    margin: 30px auto;
    padding: 0 16px;
}

.no-print-bar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 20px;
    gap: 12px;
    flex-wrap: wrap;
}

.no-print-bar a {
    color: #2463eb;
    text-decoration: none;
    font-weight: 600;
    font-size: 14px;
}

.btn-print {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 11px 24px;
    background: #142b49;
    color: #fff;
    border: none;
    border-radius: 10px;
    font-weight: 700;
    font-size: 14px;
    cursor: pointer;
    transition: background .2s;
}
.btn-print:hover { background: #1e3a5f; }

.invoice-page {
    background: #fff;
    border-radius: 16px;
    box-shadow: 0 8px 40px rgba(20,43,73,0.08);
    overflow: hidden;
}

/* ===== HEADER ===== */
.inv-header {
    background: linear-gradient(135deg, #142b49 0%, #1e3a5f 100%);
    color: #fff;
    padding: 36px 40px 30px;
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 20px;
    flex-wrap: wrap;
}

.inv-brand {
    display: flex;
    align-items: center;
    gap: 14px;
}

.inv-brand img {
    width: 52px;
    height: 52px;
    object-fit: contain;
    border-radius: 12px;
    background: rgba(255,255,255,0.15);
    padding: 4px;
}

.inv-brand-text h2 {
    font-size: 24px;
    font-weight: 800;
    letter-spacing: -0.5px;
}

.inv-brand-text h2 span { color: #ff9d35; }

.inv-brand-text p {
    font-size: 12px;
    color: rgba(255,255,255,0.7);
    margin-top: 2px;
}

.inv-meta {
    text-align: right;
}

.inv-meta .inv-number {
    font-size: 20px;
    font-weight: 800;
    letter-spacing: 1px;
}

.inv-meta .inv-date {
    font-size: 13px;
    color: rgba(255,255,255,0.7);
    margin-top: 4px;
}

/* ===== STATUS RIBBON ===== */
.inv-status-ribbon {
    display: flex;
    justify-content: center;
    padding: 12px 40px;
    background: #f0f5ff;
    border-bottom: 1px solid #e2e8f0;
}

.inv-status-badge {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 8px 20px;
    border-radius: 20px;
    font-size: 13px;
    font-weight: 700;
}
.inv-status-badge.terkonfirm { background: #dbeafe; color: #1d4ed8; }
.inv-status-badge.diproses { background: #fef3c7; color: #92400e; }
.inv-status-badge.selesai { background: #d1fae5; color: #065f46; }
.inv-status-badge.dibatalkan,
.inv-status-badge.gagal { background: #fee2e2; color: #991b1b; }

.inv-cancel-box {
    background: #fef2f2;
    border: 1px solid #fecaca;
    border-left: 4px solid #dc2626;
    border-radius: 10px;
    padding: 14px 18px;
    font-size: 13px;
    color: #7f1d1d;
    margin-bottom: 24px;
}
.inv-cancel-box strong { display: block; margin-bottom: 4px; font-size: 13.5px; }

/* ===== BODY ===== */
.inv-body { padding: 32px 40px; }

.inv-section-title {
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 2px;
    color: #94a3b8;
    text-transform: uppercase;
    margin-bottom: 14px;
    padding-bottom: 8px;
    border-bottom: 2px solid #f1f5f9;
}

.inv-info-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 20px 40px;
    margin-bottom: 28px;
}

.inv-info-item label {
    display: block;
    font-size: 11px;
    color: #94a3b8;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    margin-bottom: 4px;
}

.inv-info-item span {
    font-size: 14px;
    font-weight: 600;
    color: #1e293b;
    display: block;
}

/* ===== ROUTE CARD ===== */
.inv-route {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    padding: 20px 24px;
    margin-bottom: 28px;
}

.inv-route-row {
    display: flex;
    align-items: flex-start;
    gap: 16px;
    position: relative;
}

.inv-route-icon {
    width: 36px;
    height: 36px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 16px;
    flex-shrink: 0;
}
.inv-route-icon.pickup { background: #dbeafe; color: #2463eb; }
.inv-route-icon.dest { background: #fce7f3; color: #db2777; }

.inv-route-text p {
    font-size: 14px;
    font-weight: 600;
    color: #1e293b;
}
.inv-route-text small {
    font-size: 11px;
    color: #94a3b8;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.inv-route-divider {
    height: 24px;
    width: 2px;
    background: #cbd5e1;
    margin: 4px 0 4px 17px;
    border-radius: 1px;
}

.inv-route-distance {
    text-align: center;
    margin-top: 16px;
    padding-top: 14px;
    border-top: 1px dashed #cbd5e1;
    font-size: 13px;
    color: #64748b;
}
.inv-route-distance strong { color: #1e293b; }

/* ===== PRICING TABLE ===== */
.inv-pricing {
    margin-bottom: 28px;
}

.inv-pricing table {
    width: 100%;
    border-collapse: collapse;
}

.inv-pricing th {
    text-align: left;
    font-size: 11px;
    font-weight: 700;
    color: #94a3b8;
    text-transform: uppercase;
    letter-spacing: 1px;
    padding: 10px 0;
    border-bottom: 2px solid #f1f5f9;
}

.inv-pricing th:last-child { text-align: right; }

.inv-pricing td {
    padding: 14px 0;
    font-size: 14px;
    border-bottom: 1px solid #f1f5f9;
}

.inv-pricing td:last-child {
    text-align: right;
    font-weight: 700;
}

.inv-pricing .total-row td {
    border-bottom: none;
    padding-top: 16px;
    font-size: 18px;
    font-weight: 800;
    color: #142b49;
}

/* ===== CATATAN ===== */
.inv-notes {
    background: #fffbeb;
    border: 1px solid #fde68a;
    border-radius: 10px;
    padding: 14px 18px;
    font-size: 13px;
    color: #92400e;
    margin-bottom: 28px;
}
.inv-notes strong { display: block; margin-bottom: 4px; }

/* ===== PAYMENT STATUS ===== */
.inv-payment-status {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 14px 18px;
    background: #f0fdf4;
    border: 1px solid #bbf7d0;
    border-radius: 10px;
    margin-bottom: 28px;
    font-size: 13px;
    font-weight: 600;
    color: #166534;
}

/* ===== FOOTER ===== */
.inv-footer {
    background: #f8fafc;
    border-top: 1px solid #e2e8f0;
    padding: 24px 40px;
    text-align: center;
}

.inv-footer p {
    font-size: 13px;
    color: #64748b;
    margin-bottom: 4px;
}

.inv-footer .thank-you {
    font-size: 16px;
    font-weight: 700;
    color: #142b49;
    margin-bottom: 8px;
}

.inv-footer small {
    font-size: 11px;
    color: #94a3b8;
}

/* ===== PRINT ===== */
@media print {
    body { background: #fff; }
    .no-print-bar { display: none !important; }
    .invoice-wrapper { margin: 0; padding: 0; max-width: none; }
    .invoice-page { box-shadow: none; border-radius: 0; }
    .inv-header { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .inv-status-ribbon { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .inv-route { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .inv-notes { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .inv-payment-status { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .inv-status-badge { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
}

@media (max-width: 600px) {
    .inv-header { padding: 24px 20px; flex-direction: column; }
    .inv-meta { text-align: left; }
    .inv-body { padding: 24px 20px; }
    .inv-info-grid { grid-template-columns: 1fr; gap: 14px; }
    .inv-footer { padding: 20px; }
}
</style>
</head>
<body>

<div class="invoice-wrapper">
    <div class="no-print-bar">
        <a href="<?= $role === 'admin' ? '../admin/index.php?page=pesanan' : 'saya.php' ?>">
            ← Kembali ke <?= $role === 'admin' ? 'Dashboard Admin' : 'Pesanan Saya' ?>
        </a>
        <button class="btn-print" onclick="window.print()">
            🖨️ Cetak / Unduh PDF
        </button>
    </div>

    <div class="invoice-page">
        <!-- HEADER -->
        <div class="inv-header">
            <div class="inv-brand">
                <img src="../Gambar/Logo_Usaha.png" alt="Logo Angkutin">
                <div class="inv-brand-text">
                    <h2>Angkut<span>in.</span></h2>
                    <p>Jasa Angkut Barang Terpercaya</p>
                </div>
            </div>
            <div class="inv-meta">
                <div class="inv-number"><?= e($nomorInvoice) ?></div>
                <div class="inv-date">Tanggal: <?= e($tglPesan) ?></div>
            </div>
        </div>

        <!-- STATUS -->
        <div class="inv-status-ribbon">
            <span class="inv-status-badge <?= e($statusBadgeClass) ?>">
                <?php
                $statusIcon = ["terkonfirm" => "✓", "diproses" => "⟳", "selesai" => "✅", "gagal" => "⚠️", "dibatalkan" => "✕"];
                echo ($statusIcon[$statusBadgeClass] ?? "") . " " . e($statusText);
                ?>
            </span>
        </div>

        <div class="inv-body">
            <?php if ($infoBatal !== null): ?>
            <div class="inv-cancel-box">
                <strong><?= e($infoBatal["label"]) ?> — Sumber: <?= e($infoBatal["sumber"]) ?></strong>
                <?= e($infoBatal["keterangan"]) ?>
            </div>
            <?php endif; ?>
            <!-- INFO PELANGGAN & PESANAN -->
            <div class="inv-section-title">Informasi Pelanggan & Pesanan</div>
            <div class="inv-info-grid">
                <div class="inv-info-item">
                    <label>Nama Pelanggan</label>
                    <span><?= e($p["nama_pelanggan"]) ?></span>
                </div>
                <div class="inv-info-item">
                    <label>Nomor WhatsApp</label>
                    <span><?= e($p["nomor_whatsapp"]) ?></span>
                </div>
                <div class="inv-info-item">
                    <label>Tanggal Angkut</label>
                    <span>📅 <?= e($tglAngkut) ?></span>
                </div>
                <div class="inv-info-item">
                    <label>Kendaraan</label>
                    <span>🚛 <?= e($p["kendaraan"]) ?></span>
                </div>
                <?php if (!empty($p["nama_kurir"])): ?>
                <div class="inv-info-item">
                    <label>Kurir</label>
                    <span>👤 <?= e($p["nama_kurir"]) ?></span>
                </div>
                <?php endif; ?>
                <?php if (!empty($p["selesai_pada"])): ?>
                <div class="inv-info-item">
                    <label>Selesai Pada</label>
                    <span><?= e(date("d F Y, H:i", strtotime($p["selesai_pada"]))) ?></span>
                </div>
                <?php endif; ?>
            </div>

            <!-- RUTE -->
            <div class="inv-section-title">Detail Rute</div>
            <div class="inv-route">
                <div class="inv-route-row">
                    <div class="inv-route-icon pickup">📍</div>
                    <div class="inv-route-text">
                        <small>Alamat Penjemputan</small>
                        <p><?= e($p["alamat_penjemputan"]) ?></p>
                    </div>
                </div>
                <div class="inv-route-divider"></div>
                <div class="inv-route-row">
                    <div class="inv-route-icon dest">📌</div>
                    <div class="inv-route-text">
                        <small>Alamat Tujuan</small>
                        <p><?= e($p["alamat_tujuan"]) ?></p>
                    </div>
                </div>
                <div class="inv-route-distance">
                    Jarak tempuh: <strong><?= e($p["jarak_km"]) ?> km</strong>
                </div>
            </div>

            <!-- RINCIAN BIAYA -->
            <div class="inv-section-title">Rincian Biaya</div>
            <div class="inv-pricing">
                <table>
                    <thead>
                        <tr>
                            <th>Deskripsi</th>
                            <th>Jumlah</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>Jasa angkut barang — <?= e($p["kendaraan"]) ?></td>
                            <td><?= rp($p["estimasi_biaya"]) ?></td>
                        </tr>
                        <tr>
                            <td>Jarak tempuh: <?= e($p["jarak_km"]) ?> km</td>
                            <td>—</td>
                        </tr>
                        <tr class="total-row">
                            <td>Total Pembayaran</td>
                            <td><?= rp($p["estimasi_biaya"]) ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <?php if (!empty($p["catatan"])): ?>
            <div class="inv-notes">
                <strong>📝 Catatan Barang:</strong>
                <?= e($p["catatan"]) ?>
            </div>
            <?php endif; ?>

            <!-- STATUS PEMBAYARAN -->
            <div class="inv-payment-status">
                💳 Status Pembayaran: <?= e($pembayaranText) ?>
            </div>
        </div>

        <!-- FOOTER -->
        <div class="inv-footer">
            <p class="thank-you">Terima kasih telah menggunakan layanan Angkutin! 🙏</p>
            <p>Jika ada pertanyaan, hubungi kami melalui WhatsApp.</p>
            <small>Dokumen ini dibuat secara otomatis oleh sistem Angkutin • <?= e($nomorInvoice) ?></small>
        </div>
    </div>
</div>

</body>
</html>
