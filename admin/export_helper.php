<?php
if (!defined("ANGKUTIN_ADMIN")) {
    http_response_code(403);
    exit("Akses ditolak.");
}

/**
 * Mengoutputkan tabel HTML berformat Excel (.xls) agar kolom, garis tabel,
 * warna header, serta pengelompokan bulanan langsung rapi saat dibuka di Excel.
 */
function kirimExportExcel(string $filename, string $judulLaporan, array $headers, array $grupBulan, array $ringkasanKolom = []): void
{
    header("Content-Type: application/vnd.ms-excel; charset=UTF-8");
    header("Content-Disposition: attachment; filename=" . $filename);
    header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");

    $colSpan = count($headers);
    echo "\xEF\xBB\xBF";
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<style>
    body { font-family: Arial, sans-serif; font-size: 11pt; color: #1e293b; }
    table { border-collapse: collapse; width: 100%; margin-bottom: 16px; }
    th, td { border: 1px solid #cbd5e1; padding: 6px 10px; vertical-align: top; }
    .title-cell { background: #142b49; color: #ffffff; font-size: 14pt; font-weight: bold; padding: 10px; text-align: left; }
    .meta-cell { background: #f1f5f9; color: #475569; font-size: 10pt; padding: 6px 10px; }
    .group-cell { background: #dbeafe; color: #1e3a8a; font-weight: bold; font-size: 11pt; padding: 7px 10px; }
    .col-head { background: #1e3f69; color: #ffffff; font-weight: bold; text-align: left; }
    .num { text-align: right; mso-number-format:"\#\,\#\#0"; }
    .subtotal-row td { background: #f8fafc; font-weight: bold; color: #142b49; }
    .grand-row td { background: #dcfce7; font-weight: bold; color: #166534; font-size: 11.5pt; }
</style>
</head>
<body>
<table>
    <tr><td colspan="<?= $colSpan ?>" class="title-cell"><?= e($judulLaporan) ?></td></tr>
    <tr><td colspan="<?= $colSpan ?>" class="meta-cell">Diekspor pada: <?= e(date("d M Y H:i")) ?> WIB</td></tr>
    <tr><td colspan="<?= $colSpan ?>"></td></tr>
    <?php
    $grandCount = 0;
    $grandTotal = 0.0;
    foreach ($grupBulan as $grup):
        $grandCount += count($grup["rows"]);
        $grandTotal += (float) ($grup["total_biaya"] ?? 0);
    ?>
        <tr>
            <td colspan="<?= $colSpan ?>" class="group-cell">
                Periode: <?= e($grup["label"]) ?> (<?= count($grup["rows"]) ?> pesanan)
            </td>
        </tr>
        <tr>
            <?php foreach ($headers as $h): ?>
                <th class="col-head"><?= e($h) ?></th>
            <?php endforeach; ?>
        </tr>
        <?php foreach ($grup["rows"] as $baris): ?>
            <tr>
                <?php foreach ($baris as $idx => $nilai): ?>
                    <?php $isNum = in_array($idx, $ringkasanKolom["numeric_cols"] ?? [], true); ?>
                    <td class="<?= $isNum ? 'num' : '' ?>"><?= e($nilai) ?></td>
                <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        <?php if (isset($ringkasanKolom["total_col"])): ?>
            <tr class="subtotal-row">
                <td colspan="<?= (int) $ringkasanKolom["total_col"] ?>">
                    Subtotal <?= e($grup["label"]) ?> (<?= count($grup["rows"]) ?> pesanan)
                </td>
                <td class="num"><?= (float) ($grup["total_biaya"] ?? 0) ?></td>
                <?php $sisa = $colSpan - (int) $ringkasanKolom["total_col"] - 1; ?>
                <?php if ($sisa > 0): ?><td colspan="<?= $sisa ?>"></td><?php endif; ?>
            </tr>
        <?php endif; ?>
        <tr><td colspan="<?= $colSpan ?>"></td></tr>
    <?php endforeach; ?>
    <?php if (isset($ringkasanKolom["total_col"])): ?>
        <tr class="grand-row">
            <td colspan="<?= (int) $ringkasanKolom["total_col"] ?>">
                TOTAL KESELURUHAN (<?= $grandCount ?> pesanan)
            </td>
            <td class="num"><?= $grandTotal ?></td>
            <?php $sisa = $colSpan - (int) $ringkasanKolom["total_col"] - 1; ?>
            <?php if ($sisa > 0): ?><td colspan="<?= $sisa ?>"></td><?php endif; ?>
        </tr>
    <?php endif; ?>
</table>
</body>
</html>
    <?php
    exit;
}

/**
 * Mengoutputkan CSV dengan pemisah titik koma (;) dan pengelompokan bulanan
 * agar kolom terpisah rapi di Microsoft Excel regional Indonesia.
 */
function kirimExportCsv(string $filename, string $judulLaporan, array $headers, array $grupBulan, array $ringkasanKolom = []): void
{
    header("Content-Type: text/csv; charset=UTF-8");
    header("Content-Disposition: attachment; filename=" . $filename);
    header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");

    $out = fopen("php://output", "w");
    fwrite($out, "sep=;\r\n");
    fputcsv($out, [$judulLaporan], ";");
    fputcsv($out, ["Diekspor pada", date("d M Y H:i") . " WIB"], ";");
    fputcsv($out, [], ";");

    $grandCount = 0;
    $grandTotal = 0.0;

    foreach ($grupBulan as $grup) {
        $grandCount += count($grup["rows"]);
        $grandTotal += (float) ($grup["total_biaya"] ?? 0);

        fputcsv($out, ["=== PERIODE: " . $grup["label"] . " (" . count($grup["rows"]) . " pesanan) ==="], ";");
        fputcsv($out, $headers, ";");

        foreach ($grup["rows"] as $baris) {
            fputcsv($out, $baris, ";");
        }

        if (isset($ringkasanKolom["total_col"])) {
            $subRow = array_fill(0, count($headers), "");
            $subRow[0] = "Subtotal " . $grup["label"] . " (" . count($grup["rows"]) . " pesanan)";
            $subRow[(int) $ringkasanKolom["total_col"]] = number_format((float) ($grup["total_biaya"] ?? 0), 0, ",", ".");
            fputcsv($out, $subRow, ";");
        }

        fputcsv($out, [], ";");
    }

    if (isset($ringkasanKolom["total_col"])) {
        $grandRow = array_fill(0, count($headers), "");
        $grandRow[0] = "TOTAL KESELURUHAN (" . $grandCount . " pesanan)";
        $grandRow[(int) $ringkasanKolom["total_col"]] = number_format($grandTotal, 0, ",", ".");
        fputcsv($out, $grandRow, ";");
    }

    fclose($out);
    exit;
}

function prosesExportAdmin(mysqli $conn, string $page, string $format): void
{
    require_once __DIR__ . "/../includes/pesanan_otomatis.php";

    if ($page === "penghasilan") {
        $expBulan = isset($_GET["bulan"]) ? (int) $_GET["bulan"] : 0;
        $expTahun = isset($_GET["tahun"]) ? (int) $_GET["tahun"] : 0;
        $expBayar = $_GET["bayar"] ?? "semua";

        $whereExp = ["p.status = 'selesai'"];
        $typesExp = "";
        $paramsExp = [];

        if ($expBulan >= 1 && $expBulan <= 12) {
            $whereExp[] = "MONTH(COALESCE(p.selesai_pada, p.created_at)) = ?";
            $typesExp .= "i";
            $paramsExp[] = $expBulan;
        }
        if ($expTahun > 0) {
            $whereExp[] = "YEAR(COALESCE(p.selesai_pada, p.created_at)) = ?";
            $typesExp .= "i";
            $paramsExp[] = $expTahun;
        }
        if ($expBayar === "diunggah") {
            $whereExp[] = "p.status_pembayaran = 'diunggah'";
        } elseif ($expBayar === "menunggu") {
            $whereExp[] = "p.status_pembayaran <> 'diunggah'";
        }

        $sqlExp = "SELECT
                    p.id, p.nama_pelanggan, pelanggan.username AS username_pelanggan,
                    kurir.username AS username_kurir, p.kendaraan, p.jarak_km,
                    p.tanggal_angkut, COALESCE(p.selesai_pada, p.created_at) AS waktu_selesai,
                    p.estimasi_biaya
                   FROM pesanan p
                   LEFT JOIN users pelanggan ON p.user_id = pelanggan.id
                   LEFT JOIN users kurir ON p.kurir_id = kurir.id
                   WHERE " . implode(" AND ", $whereExp) . "
                   ORDER BY waktu_selesai DESC";

        $stmtExp = mysqli_prepare($conn, $sqlExp);
        if ($typesExp !== "") {
            mysqli_stmt_bind_param($stmtExp, $typesExp, ...$paramsExp);
        }
        mysqli_stmt_execute($stmtExp);
        $resExp = mysqli_stmt_get_result($stmtExp);

        $grupBulan = [];
        while ($row = mysqli_fetch_assoc($resExp)) {
            $ymKey = !empty($row["waktu_selesai"]) ? date("Y-m", strtotime($row["waktu_selesai"])) : "lainnya";
            if (!isset($grupBulan[$ymKey])) {
                $grupBulan[$ymKey] = [
                    "label" => $ymKey === "lainnya" ? "Tanggal Tidak Diketahui" : formatBulanTahun($ymKey),
                    "rows" => [],
                    "total_biaya" => 0.0
                ];
            }
            $grupBulan[$ymKey]["rows"][] = [
                "#" . $row["id"],
                $row["nama_pelanggan"],
                $row["username_pelanggan"] ?? "Akun dihapus",
                $row["username_kurir"] ?? "Kurir dihapus",
                $row["kendaraan"],
                $row["jarak_km"],
                $row["tanggal_angkut"],
                $row["waktu_selesai"],
                (float) $row["estimasi_biaya"]
            ];
            $grupBulan[$ymKey]["total_biaya"] += (float) $row["estimasi_biaya"];
        }
        mysqli_stmt_close($stmtExp);
        mysqli_close($conn);

        $headers = ["ID Pesanan", "Pelanggan", "Username", "Kurir", "Armada", "Jarak (km)", "Tanggal Angkut", "Waktu Selesai", "Pendapatan (Rp)"];
        $ringkasan = ["total_col" => 8, "numeric_cols" => [5, 8]];

        if ($format === "xls") {
            kirimExportExcel("laporan-penghasilan-angkutin.xls", "Laporan Penghasilan Angkutin", $headers, $grupBulan, $ringkasan);
        }
        kirimExportCsv("laporan-penghasilan-angkutin.csv", "Laporan Penghasilan Angkutin", $headers, $grupBulan, $ringkasan);
    }

    if ($page === "pesanan") {
        $prosesValid = ["semua", "menunggu", "terkonfirm", "selesai", "dibatalkan", "ditolak_kurir"];
        $filterProses = $_GET["proses"] ?? "semua";
        if (!in_array($filterProses, $prosesValid, true)) {
            $filterProses = "semua";
        }
        $filterBulan = isset($_GET["bulan"]) ? (int) $_GET["bulan"] : 0;
        $filterTahun = isset($_GET["tahun"]) ? (int) $_GET["tahun"] : 0;
        $cariAkun = trim($_GET["q"] ?? "");

        $where = [];
        $types = "";
        $params = [];

        if ($filterBulan > 0 && $filterBulan <= 12) {
            $where[] = "MONTH(p.created_at) = ?";
            $types .= "i";
            $params[] = $filterBulan;
        }
        if ($filterTahun > 0) {
            $where[] = "YEAR(p.created_at) = ?";
            $types .= "i";
            $params[] = $filterTahun;
        }
        if ($cariAkun !== "") {
            $where[] = "(COALESCE(pelanggan.username, '') LIKE ? OR p.nama_pelanggan LIKE ?)";
            $types .= "ss";
            $like = "%" . $cariAkun . "%";
            $params[] = $like;
            $params[] = $like;
        }
        if ($filterProses === "menunggu") {
            $where[] = "p.status = 'menunggu'";
        } elseif ($filterProses === "terkonfirm") {
            $where[] = "p.status IN ('terkonfirm', 'diproses')";
        } elseif (in_array($filterProses, ["selesai", "dibatalkan", "ditolak_kurir"], true)) {
            $where[] = "p.status = ?";
            $types .= "s";
            $params[] = $filterProses;
        }

        $sql = "SELECT p.*, pelanggan.username AS username_pelanggan, kurir.username AS username_kurir
                FROM pesanan p
                LEFT JOIN users pelanggan ON p.user_id = pelanggan.id
                LEFT JOIN users kurir ON p.kurir_id = kurir.id";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY p.created_at DESC, p.id DESC";

        $stmt = mysqli_prepare($conn, $sql);
        if ($types !== "") {
            mysqli_stmt_bind_param($stmt, $types, ...$params);
        }
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);

        $labelStatus = [
            "menunggu" => "Menunggu",
            "terkonfirm" => "Terkonfirm",
            "diproses" => "Sedang Diproses Kurir",
            "selesai" => "Selesai",
            "dibatalkan" => "Dibatalkan",
            "ditolak_kurir" => "Ditolak Kurir"
        ];

        $grupBulan = [];
        while ($row = mysqli_fetch_assoc($res)) {
            $ymKey = !empty($row["created_at"]) ? date("Y-m", strtotime($row["created_at"])) : "lainnya";
            if (!isset($grupBulan[$ymKey])) {
                $grupBulan[$ymKey] = [
                    "label" => $ymKey === "lainnya" ? "Tanggal Tidak Diketahui" : formatBulanTahun($ymKey),
                    "rows" => [],
                    "total_biaya" => 0.0
                ];
            }

            $st = $row["status"];
            $infoBatal = in_array($st, ["dibatalkan", "ditolak_kurir", "ditolak"], true)
                ? tentukanSumberPembatalan($row)
                : null;
            $statusTeks = $infoBatal ? $infoBatal["label"] : ($labelStatus[$st] ?? $st);
            $ketTeks = $infoBatal ? ($infoBatal["sumber"] . ": " . $infoBatal["keterangan"]) : ($row["catatan"] ?: "-");

            $grupBulan[$ymKey]["rows"][] = [
                "#" . $row["id"],
                $row["nama_pelanggan"],
                $row["username_pelanggan"] ? ("@" . $row["username_pelanggan"]) : "Akun dihapus",
                $row["nomor_whatsapp"],
                $row["kendaraan"],
                $row["jarak_km"],
                $row["alamat_penjemputan"],
                $row["alamat_tujuan"],
                $row["tanggal_angkut"],
                $statusTeks,
                $ketTeks,
                $row["username_kurir"] ?? "Belum ditugaskan",
                (float) $row["estimasi_biaya"]
            ];
            $grupBulan[$ymKey]["total_biaya"] += (float) $row["estimasi_biaya"];
        }
        mysqli_stmt_close($stmt);
        mysqli_close($conn);

        $headers = [
            "ID", "Pelanggan", "Username", "No. WhatsApp", "Armada",
            "Jarak (km)", "Alamat Penjemputan", "Alamat Tujuan",
            "Tanggal Angkut", "Status", "Keterangan / Catatan", "Kurir", "Estimasi Biaya (Rp)"
        ];
        $ringkasan = ["total_col" => 12, "numeric_cols" => [5, 12]];

        if ($format === "xls") {
            kirimExportExcel("daftar-pesanan-angkutin.xls", "Laporan Daftar Pesanan Angkutin", $headers, $grupBulan, $ringkasan);
        }
        kirimExportCsv("daftar-pesanan-angkutin.csv", "Laporan Daftar Pesanan Angkutin", $headers, $grupBulan, $ringkasan);
    }
}
