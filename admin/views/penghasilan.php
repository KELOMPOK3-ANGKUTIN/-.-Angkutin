<?php
if (!defined("ANGKUTIN_ADMIN")) {
    http_response_code(403);
    exit("Akses ditolak.");
}

// Helper format singkat sumbu Y dan label batang agar mudah dibaca
if (!function_exists("formatRupiahSingkat")) {
    function formatRupiahSingkat(float $nilai): string
    {
        if ($nilai <= 0) {
            return "Rp0";
        }
        if ($nilai >= 1000000000) {
            return "Rp" . rtrim(rtrim(number_format($nilai / 1000000000, 1, ",", "."), "0"), ",") . " M";
        }
        if ($nilai >= 1000000) {
            return "Rp" . rtrim(rtrim(number_format($nilai / 1000000, 1, ",", "."), "0"), ",") . " jt";
        }
        if ($nilai >= 1000) {
            return "Rp" . number_format($nilai / 1000, 0, ",", ".") . " rb";
        }
        return "Rp" . number_format($nilai, 0, ",", ".");
    }
}

// Daftar tahun tersedia pada pesanan selesai
$tahunSelesai = [];
$resThSelesai = mysqli_query(
    $conn,
    "SELECT DISTINCT YEAR(COALESCE(selesai_pada, created_at)) AS th
     FROM pesanan
     WHERE status = 'selesai'
     ORDER BY th DESC"
);
if ($resThSelesai) {
    while ($r = mysqli_fetch_assoc($resThSelesai)) {
        if (!empty($r["th"])) {
            $tahunSelesai[] = (int) $r["th"];
        }
    }
}

$filterBulan = isset($_GET["bulan"]) ? (int) $_GET["bulan"] : 0;
if ($filterBulan < 0 || $filterBulan > 12) {
    $filterBulan = 0;
}

$filterTahun = isset($_GET["tahun"]) ? (int) $_GET["tahun"] : 0;
if ($filterTahun < 0) {
    $filterTahun = 0;
}

$filterBayar = $_GET["bayar"] ?? "semua";
if (!in_array($filterBayar, ["semua", "diunggah", "menunggu"], true)) {
    $filterBayar = "semua";
}

$skalaDiagram = $_GET["skala"] ?? "normal";
if (!in_array($skalaDiagram, ["normal", "proporsional"], true)) {
    $skalaDiagram = "normal";
}

$tampilanDiagram = $_GET["tampilan"] ?? ($filterBulan > 0 ? "tanggal" : "bulan");
if (!in_array($tampilanDiagram, ["bulan", "tanggal"], true)) {
    $tampilanDiagram = $filterBulan > 0 ? "tanggal" : "bulan";
}

// Jika user memilih bulan tanpa memilih tahun, gunakan tahun terbaru yg punya data (atau tahun berjalan) untuk diagram harian
$tahunUntukHarian = $filterTahun > 0
    ? $filterTahun
    : (!empty($tahunSelesai) ? $tahunSelesai[0] : (int) date("Y"));

$whereIncome = ["p.status = 'selesai'"];
$typesIncome = "";
$paramsIncome = [];

if ($filterBulan > 0) {
    $whereIncome[] = "MONTH(COALESCE(p.selesai_pada, p.created_at)) = ?";
    $typesIncome .= "i";
    $paramsIncome[] = $filterBulan;
}
if ($filterTahun > 0) {
    $whereIncome[] = "YEAR(COALESCE(p.selesai_pada, p.created_at)) = ?";
    $typesIncome .= "i";
    $paramsIncome[] = $filterTahun;
} elseif ($filterBulan > 0) {
    // Pastikan diagram harian bulan tertentu tidak mencampur lintas tahun
    $whereIncome[] = "YEAR(COALESCE(p.selesai_pada, p.created_at)) = ?";
    $typesIncome .= "i";
    $paramsIncome[] = $tahunUntukHarian;
    $filterTahun = $tahunUntukHarian;
}

if ($filterBayar === "diunggah") {
    $whereIncome[] = "p.status_pembayaran = 'diunggah'";
} elseif ($filterBayar === "menunggu") {
    $whereIncome[] = "p.status_pembayaran <> 'diunggah'";
}

$sqlIncome = "SELECT
                p.id,
                p.nama_pelanggan,
                p.kendaraan,
                p.jarak_km,
                p.estimasi_biaya,
                p.status_pembayaran,
                p.tanggal_angkut,
                p.created_at,
                p.selesai_pada,
                p.bukti_pembayaran,
                p.foto_bukti,
                pelanggan.username AS username_pelanggan,
                kurir.username AS username_kurir
              FROM pesanan p
              LEFT JOIN users pelanggan ON p.user_id = pelanggan.id
              LEFT JOIN users kurir ON p.kurir_id = kurir.id
              WHERE " . implode(" AND ", $whereIncome) . "
              ORDER BY COALESCE(p.selesai_pada, p.created_at) DESC, p.id DESC";

$stmtIncome = mysqli_prepare($conn, $sqlIncome);
$transaksiSelesai = [];
$totalPenghasilan = 0.0;
$totalJarak = 0.0;
$rekapBulan = [];
$rekapHarian = [];
$rekapTanggal = [];
$rekapArmada = [];
$orderTertinggi = null;
$orderTerendah = null;

if ($stmtIncome) {
    if ($typesIncome !== "") {
        mysqli_stmt_bind_param($stmtIncome, $typesIncome, ...$paramsIncome);
    }
    mysqli_stmt_execute($stmtIncome);
    $resIncome = mysqli_stmt_get_result($stmtIncome);
    while ($row = mysqli_fetch_assoc($resIncome)) {
        $transaksiSelesai[] = $row;
        $biaya = (float) $row["estimasi_biaya"];
        $jarak = (float) $row["jarak_km"];
        $totalPenghasilan += $biaya;
        $totalJarak += $jarak;

        if ($orderTertinggi === null || $biaya > (float) $orderTertinggi["estimasi_biaya"]) {
            $orderTertinggi = $row;
        }
        if ($orderTerendah === null || $biaya < (float) $orderTerendah["estimasi_biaya"]) {
            $orderTerendah = $row;
        }

        $tglEfektif = $row["selesai_pada"] ?: $row["created_at"];
        $tsEfektif = strtotime($tglEfektif);
        $ym = date("Y-m", $tsEfektif);
        if (!isset($rekapBulan[$ym])) {
            $rekapBulan[$ym] = [
                "ym" => $ym,
                "label" => formatBulanTahun($ym),
                "short_label" => mb_substr(namaBulanIndo((int) date("n", $tsEfektif)), 0, 3) . " " . date("Y", $tsEfektif),
                "jumlah" => 0,
                "jarak" => 0.0,
                "total" => 0.0
            ];
        }
        $rekapBulan[$ym]["jumlah"]++;
        $rekapBulan[$ym]["jarak"] += $jarak;
        $rekapBulan[$ym]["total"] += $biaya;

        $hariKey = (int) date("j", $tsEfektif);
        if (!isset($rekapHarian[$hariKey])) {
            $rekapHarian[$hariKey] = ["jumlah" => 0, "total" => 0.0];
        }
        $rekapHarian[$hariKey]["jumlah"]++;
        $rekapHarian[$hariKey]["total"] += $biaya;

        $ymdKey = date("Y-m-d", $tsEfektif);
        if (!isset($rekapTanggal[$ymdKey])) {
            $namaBlnSingkat = mb_substr(namaBulanIndo((int) date("n", $tsEfektif)), 0, 3);
            $rekapTanggal[$ymdKey] = [
                "ymd" => $ymdKey,
                "short_label" => date("d", $tsEfektif) . " " . $namaBlnSingkat,
                "full_label" => date("d", $tsEfektif) . " " . namaBulanIndo((int) date("n", $tsEfektif)) . " " . date("Y", $tsEfektif),
                "jumlah" => 0,
                "total" => 0.0
            ];
        }
        $rekapTanggal[$ymdKey]["jumlah"]++;
        $rekapTanggal[$ymdKey]["total"] += $biaya;

        $armada = $row["kendaraan"];
        if (!isset($rekapArmada[$armada])) {
            $rekapArmada[$armada] = ["jumlah" => 0, "total" => 0.0];
        }
        $rekapArmada[$armada]["jumlah"]++;
        $rekapArmada[$armada]["total"] += $biaya;
    }
    mysqli_stmt_close($stmtIncome);
}

$jumlahSelesai = count($transaksiSelesai);
$rataRataOrder = $jumlahSelesai > 0 ? ($totalPenghasilan / $jumlahSelesai) : 0.0;

// Siapkan titik data Diagram:
// - Mode "tanggal": jika bulan spesifik dipilih -> tanggal 1..jumlah hari; jika semua bulan -> seluruh tanggal transaksi aktif
// - Mode "bulan": jika tahun spesifik dipilih -> 12 bulan tahun tsb; jika semua tahun -> seluruh bulan aktif
$diagramPoints = [];
$modeDiagram = ($tampilanDiagram === "tanggal") ? "harian" : "bulanan";
$judulDiagram = "Diagram Penghasilan Bulanan";
$subJudulDiagram = "Perbandingan penghasilan dari pesanan selesai per bulan. Scroll / klik + untuk zoom ke per tanggal.";

if ($modeDiagram === "harian" && $filterBulan > 0) {
    $jumlahHari = (int) date("t", strtotime(sprintf("%04d-%02d-01", $filterTahun, $filterBulan)));
    $namaBln = namaBulanIndo($filterBulan);
    $singkatBln = mb_substr($namaBln, 0, 3);
    $judulDiagram = "Diagram Penghasilan " . $namaBln . " " . $filterTahun . " (Per Tanggal)";
    $subJudulDiagram = "Rincian pemasukan harian dari tanggal 1 sampai " . $jumlahHari . " " . $namaBln . " " . $filterTahun . ".";

    for ($d = 1; $d <= $jumlahHari; $d++) {
        $val = $rekapHarian[$d]["total"] ?? 0.0;
        $cnt = $rekapHarian[$d]["jumlah"] ?? 0;
        $diagramPoints[] = [
            "axis_label" => ($d === 1 || $d % 5 === 0 || $d === $jumlahHari || $cnt > 0) ? (string) $d : "",
            "full_label" => sprintf("%02d %s %d", $d, $namaBln, $filterTahun),
            "short_title" => sprintf("%02d %s", $d, $singkatBln),
            "value" => $val,
            "count" => $cnt,
            "drill_url" => ""
        ];
    }
} elseif ($modeDiagram === "harian") {
    $judulDiagram = "Diagram Penghasilan Per Tanggal";
    $subJudulDiagram = "Rincian pemasukan per tanggal transaksi selesai. Scroll / klik − untuk kembali ke per bulan.";
    ksort($rekapTanggal);
    foreach ($rekapTanggal as $tInfo) {
        $diagramPoints[] = [
            "axis_label" => $tInfo["short_label"],
            "full_label" => $tInfo["full_label"],
            "short_title" => $tInfo["short_label"],
            "value" => $tInfo["total"],
            "count" => $tInfo["jumlah"],
            "drill_url" => ""
        ];
    }
} elseif ($filterTahun > 0 && $filterBulan === 0) {
    $judulDiagram = "Diagram Penghasilan Tahun " . $filterTahun;
    $subJudulDiagram = "Perbandingan pemasukan dari Januari hingga Desember " . $filterTahun . ". Klik batang atau zoom + untuk per tanggal.";
    for ($b = 1; $b <= 12; $b++) {
        $ymKey = sprintf("%04d-%02d", $filterTahun, $b);
        $val = $rekapBulan[$ymKey]["total"] ?? 0.0;
        $cnt = $rekapBulan[$ymKey]["jumlah"] ?? 0;
        $namaBln = namaBulanIndo($b);
        $diagramPoints[] = [
            "axis_label" => mb_substr($namaBln, 0, 3),
            "full_label" => $namaBln . " " . $filterTahun,
            "short_title" => mb_substr($namaBln, 0, 3) . " " . $filterTahun,
            "value" => $val,
            "count" => $cnt,
            "drill_url" => "index.php?" . http_build_query([
                "page" => "penghasilan",
                "bulan" => $b,
                "tahun" => $filterTahun,
                "bayar" => $filterBayar,
                "skala" => $skalaDiagram,
                "tampilan" => "tanggal"
            ])
        ];
    }
} else {
    $bulanKronologis = array_reverse($rekapBulan, true);
    foreach ($bulanKronologis as $ymKey => $bInfo) {
        [$thKey, $blnKey] = explode("-", $ymKey);
        $diagramPoints[] = [
            "axis_label" => $bInfo["short_label"],
            "full_label" => $bInfo["label"],
            "short_title" => $bInfo["short_label"],
            "value" => $bInfo["total"],
            "count" => $bInfo["jumlah"],
            "drill_url" => "index.php?" . http_build_query([
                "page" => "penghasilan",
                "bulan" => (int) $blnKey,
                "tahun" => (int) $thKey,
                "bayar" => $filterBayar,
                "skala" => $skalaDiagram,
                "tampilan" => "tanggal"
            ])
        ];
    }
}

// Hitung metrik pada diagram (rata-rata aktif, tertinggi, terendah aktif)
$aktifPoints = array_values(array_filter($diagramPoints, fn($pt) => $pt["value"] > 0));
$jumlahAktifDiagram = count($aktifPoints);
$rataAktifDiagram = $jumlahAktifDiagram > 0 ? ($totalPenghasilan / $jumlahAktifDiagram) : 0.0;

$diagramTertinggi = null;
$diagramTerendah = null;
foreach ($aktifPoints as $pt) {
    if ($diagramTertinggi === null || $pt["value"] > $diagramTertinggi["value"]) {
        $diagramTertinggi = $pt;
    }
    if ($diagramTerendah === null || $pt["value"] < $diagramTerendah["value"]) {
        $diagramTerendah = $pt;
    }
}

$maxDiagramValue = 0.0;
foreach ($diagramPoints as $pt) {
    if ($pt["value"] > $maxDiagramValue) {
        $maxDiagramValue = $pt["value"];
    }
}
$maxSkala = $maxDiagramValue > 0 ? $maxDiagramValue : 100000.0;

uasort($rekapArmada, fn($a, $b) => $b["total"] <=> $a["total"]);

$exportUrl = "index.php?" . http_build_query([
    "page" => "penghasilan",
    "bulan" => $filterBulan,
    "tahun" => $filterTahun,
    "bayar" => $filterBayar,
    "export" => "csv"
]);

$exportXlsUrl = "index.php?" . http_build_query([
    "page" => "penghasilan",
    "bulan" => $filterBulan,
    "tahun" => $filterTahun,
    "bayar" => $filterBayar,
    "export" => "xls"
]);

$buildSkalaUrl = function (string $skala) use ($filterBulan, $filterTahun, $filterBayar, $tampilanDiagram): string {
    return "index.php?" . http_build_query([
        "page" => "penghasilan",
        "bulan" => $filterBulan,
        "tahun" => $filterTahun,
        "bayar" => $filterBayar,
        "skala" => $skala,
        "tampilan" => $tampilanDiagram
    ]);
};

$buildTampilanUrl = function (string $tampilan) use ($filterBulan, $filterTahun, $filterBayar, $skalaDiagram): string {
    return "index.php?" . http_build_query([
        "page" => "penghasilan",
        "bulan" => $tampilan === "bulan" ? 0 : $filterBulan,
        "tahun" => $filterTahun,
        "bayar" => $filterBayar,
        "skala" => $skalaDiagram,
        "tampilan" => $tampilan
    ]);
};

$periodeLabel = "Semua Periode";
if ($filterBulan > 0 && $filterTahun > 0) {
    $periodeLabel = namaBulanIndo($filterBulan) . " " . $filterTahun;
} elseif ($filterTahun > 0) {
    $periodeLabel = "Tahun " . $filterTahun;
}
?>

<section class="stats-grid stats-5">
    <div class="stat-card accent-green">
        <div class="stat-top">
            <span class="stat-label">Total Penghasilan</span>
            <span class="stat-dot green"></span>
        </div>
        <strong class="stat-value stat-value-money"><?= e(rupiah($totalPenghasilan)) ?></strong>
        <span class="stat-sub"><?= e($periodeLabel) ?></span>
    </div>

    <div class="stat-card accent-blue">
        <div class="stat-top">
            <span class="stat-label">Pesanan Selesai</span>
            <span class="stat-dot blue"></span>
        </div>
        <strong class="stat-value"><?= $jumlahSelesai ?></strong>
        <span class="stat-sub">Total jarak <?= number_format($totalJarak, 1, ",", ".") ?> km</span>
    </div>

    <div class="stat-card accent-amber">
        <div class="stat-top">
            <span class="stat-label">Rata-rata / Pesanan</span>
            <span class="stat-dot amber"></span>
        </div>
        <strong class="stat-value stat-value-money"><?= e(rupiah($rataRataOrder)) ?></strong>
        <span class="stat-sub">Dari <?= $jumlahSelesai ?> order selesai</span>
    </div>

    <div class="stat-card accent-purple">
        <div class="stat-top">
            <span class="stat-label">Tertinggi (Order)</span>
            <span class="stat-dot purple"></span>
        </div>
        <strong class="stat-value stat-value-money">
            <?= $orderTertinggi ? e(rupiah($orderTertinggi["estimasi_biaya"])) : "Rp0" ?>
        </strong>
        <span class="stat-sub">
            <?php if ($orderTertinggi): ?>
                #<?= e($orderTertinggi["id"]) ?> • <?= e($orderTertinggi["nama_pelanggan"]) ?>
            <?php else: ?>
                Belum ada data
            <?php endif; ?>
        </span>
    </div>

    <div class="stat-card accent-red">
        <div class="stat-top">
            <span class="stat-label">Terendah (Order)</span>
            <span class="stat-dot red"></span>
        </div>
        <strong class="stat-value stat-value-money">
            <?= $orderTerendah ? e(rupiah($orderTerendah["estimasi_biaya"])) : "Rp0" ?>
        </strong>
        <span class="stat-sub">
            <?php if ($orderTerendah): ?>
                #<?= e($orderTerendah["id"]) ?> • <?= e($orderTerendah["nama_pelanggan"]) ?>
            <?php else: ?>
                Belum ada data
            <?php endif; ?>
        </span>
    </div>
</section>

<section class="panel no-print">
    <div class="panel-header">
        <div>
            <h2>Atur Periode Penghasilan &amp; Ekspor</h2>
            <p>Pilih bulan tertentu (misal November) untuk melihat diagram harian bulan tersebut, atau pilih Semua Bulan untuk perbandingan antar bulan.</p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <a href="<?= e($exportXlsUrl) ?>" class="btn btn-success">Export Excel (Tabel)</a>
            <a href="<?= e($exportUrl) ?>" class="btn btn-outline">Export CSV</a>
            <button type="button" class="btn btn-outline" onclick="window.print()">Cetak Laporan</button>
        </div>
    </div>

    <form class="filter-bar" method="GET" action="index.php" style="grid-template-columns:1fr 1fr 1fr auto;">
        <input type="hidden" name="page" value="penghasilan">
        <input type="hidden" name="skala" value="<?= e($skalaDiagram) ?>">

        <div class="filter-field">
            <label for="penghasilanBulan">Bulan (Tanggal Selesai)</label>
            <select id="penghasilanBulan" name="bulan" class="select-control" onchange="this.form.submit()">
                <option value="0">Semua Bulan (Perbandingan Bulanan)</option>
                <?php for ($b = 1; $b <= 12; $b++): ?>
                    <option value="<?= $b ?>" <?= $filterBulan === $b ? "selected" : "" ?>>
                        <?= e(namaBulanIndo($b)) ?>
                    </option>
                <?php endfor; ?>
            </select>
        </div>

        <div class="filter-field">
            <label for="penghasilanTahun">Tahun (Tanggal Selesai)</label>
            <select id="penghasilanTahun" name="tahun" class="select-control" onchange="this.form.submit()">
                <option value="0">Semua Tahun</option>
                <?php foreach ($tahunSelesai as $th): ?>
                    <option value="<?= $th ?>" <?= $filterTahun === $th ? "selected" : "" ?>>
                        <?= $th ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="filter-field">
            <label for="penghasilanBayar">Status Bukti Bayar</label>
            <select id="penghasilanBayar" name="bayar" class="select-control" onchange="this.form.submit()">
                <option value="semua" <?= $filterBayar === "semua" ? "selected" : "" ?>>Semua Pesanan Selesai</option>
                <option value="diunggah" <?= $filterBayar === "diunggah" ? "selected" : "" ?>>Bukti Bayar Diunggah</option>
                <option value="menunggu" <?= $filterBayar === "menunggu" ? "selected" : "" ?>>Tanpa Bukti Sistem</option>
            </select>
        </div>

        <div class="filter-actions">
            <button type="submit" class="btn btn-blue">Tampilkan</button>
            <a href="index.php?page=penghasilan" class="btn btn-outline">Reset</a>
        </div>
    </form>
</section>

<section class="two-col-grid">
    <div class="panel" style="margin-bottom:0;" id="diagram-penghasilan">
        <div class="panel-header" style="margin-bottom:8px;">
            <div>
                <h2 id="diagramJudul"><?= e($judulDiagram) ?></h2>
                <p id="diagramSubJudul"><?= e($subJudulDiagram) ?></p>
            </div>
            <div class="chart-controls-inline no-print" style="display:flex;gap:8px;flex-wrap:wrap;">
                <div class="scale-toggle" title="Perbesar/Perkecil tampilan diagram: Per Bulan atau Per Tanggal">
                    <button type="button"
                            id="zoomOutBulanBtn"
                            class="scale-btn <?= $tampilanDiagram === 'bulan' ? 'active' : '' ?>"
                            onclick="setModeDiagram('bulan')">− Per Bulan</button>
                    <button type="button"
                            id="zoomInTanggalBtn"
                            class="scale-btn <?= $tampilanDiagram === 'tanggal' ? 'active' : '' ?>"
                            onclick="setModeDiagram('tanggal')">+ Per Tanggal</button>
                </div>
            </div>
        </div>

        <?php if (empty($diagramPoints) || $maxDiagramValue <= 0): ?>
            <div class="empty-state">
                <strong>Belum ada penghasilan pada periode ini</strong>
                <p>Pilih bulan atau tahun lain untuk melihat diagram penghasilan.</p>
            </div>
        <?php else: ?>
            <div class="chart-legend">
                <span class="legend-item">
                    <span class="legend-swatch" style="background:#2463eb;"></span> Penghasilan
                </span>
                <span class="legend-item">
                    <span class="legend-swatch" style="background:#16a34a;"></span> Tertinggi
                </span>
                <span class="legend-item">
                    <span class="legend-line"></span> Rata-rata aktif (<?= e(formatRupiahSingkat($rataAktifDiagram)) ?>)
                </span>
            </div>

            <?php
                $svgW = 760;
                $svgH = 290;
                $padL = 78;
                $padR = 18;
                $padT = 28;
                $padB = 42;
                $plotW = $svgW - $padL - $padR;
                $plotH = $svgH - $padT - $padB;
                $nPts = count($diagramPoints);
                $stepW = $plotW / max(1, $nPts);
                $barW = min(46, max(10, $stepW * 0.58));

                $calcRatio = function (float $val) use ($maxSkala, $skalaDiagram): float {
                    if ($val <= 0 || $maxSkala <= 0) return 0.0;
                    if ($skalaDiagram === "proporsional") {
                        return sqrt($val) / sqrt($maxSkala);
                    }
                    return $val / $maxSkala;
                };

                $avgRatio = $calcRatio($rataAktifDiagram);
                $avgY = $padT + $plotH - ($avgRatio * $plotH);
            ?>

            <div class="svg-chart-wrap">
                <svg class="svg-chart" viewBox="0 0 <?= $svgW ?> <?= $svgH ?>" role="img" aria-label="<?= e($judulDiagram) ?>">
                    <defs>
                        <linearGradient id="barBlue" x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" stop-color="#3b82f6"/>
                            <stop offset="100%" stop-color="#142b49"/>
                        </linearGradient>
                        <linearGradient id="barGreen" x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" stop-color="#22c55e"/>
                            <stop offset="100%" stop-color="#15803d"/>
                        </linearGradient>
                    </defs>

                    <?php for ($g = 0; $g <= 4; $g++): ?>
                        <?php
                            $frac = $g / 4;
                            $yGrid = $padT + $plotH - ($frac * $plotH);
                            $tickVal = ($skalaDiagram === "proporsional")
                                ? pow($frac, 2) * $maxSkala
                                : $frac * $maxSkala;
                        ?>
                        <line x1="<?= $padL ?>" y1="<?= round($yGrid, 1) ?>"
                              x2="<?= $svgW - $padR ?>" y2="<?= round($yGrid, 1) ?>"
                              stroke="<?= $g === 0 ? '#cbd5e1' : '#e8edf5' ?>"
                              stroke-dasharray="<?= $g === 0 ? '0' : '4 4' ?>"
                              stroke-width="1"/>
                        <text x="<?= $padL - 10 ?>" y="<?= round($yGrid + 4, 1) ?>"
                              text-anchor="end" font-size="11" font-weight="600" fill="#64748b">
                            <?= e(formatRupiahSingkat($tickVal)) ?>
                        </text>
                    <?php endfor; ?>

                    <!-- Garis Rata-rata -->
                    <?php if ($rataAktifDiagram > 0): ?>
                        <line x1="<?= $padL ?>" y1="<?= round($avgY, 1) ?>"
                              x2="<?= $svgW - $padR ?>" y2="<?= round($avgY, 1) ?>"
                              stroke="#ff9d35" stroke-width="2" stroke-dasharray="6 4"/>
                    <?php endif; ?>

                    <!-- Batang Diagram -->
                    <?php foreach ($diagramPoints as $idx => $pt): ?>
                        <?php
                            $cx = $padL + ($idx * $stepW) + ($stepW / 2);
                            $xBar = $cx - ($barW / 2);
                            $val = $pt["value"];
                            $ratio = $calcRatio($val);
                            $barH = $val > 0 ? max(8.0, $ratio * $plotH) : 3.0;
                            $yBar = $padT + $plotH - $barH;
                            $isMax = ($diagramTertinggi !== null && $val > 0 && abs($val - $diagramTertinggi["value"]) < 0.01);
                            $fillBar = $val <= 0 ? "#e2e8f0" : ($isMax ? "url(#barGreen)" : "url(#barBlue)");
                            $avgPt = $pt["count"] > 0 ? ($val / $pt["count"]) : 0;
                        ?>
                        <g class="svg-bar-group"
                           data-label="<?= e($pt["full_label"]) ?>"
                           data-total="<?= e(rupiah($val)) ?>"
                           data-count="<?= (int) $pt["count"] ?>"
                           data-avg="<?= e(rupiah($avgPt)) ?>"
                           data-drill="<?= e($pt["drill_url"] ?? '') ?>"
                           style="cursor:pointer;">
                            <!-- Area hover tak terlihat agar mudah diarahkan -->
                            <rect x="<?= round($padL + ($idx * $stepW), 1) ?>" y="<?= $padT ?>"
                                  width="<?= round($stepW, 1) ?>" height="<?= $plotH ?>"
                                  fill="transparent"/>

                            <rect x="<?= round($xBar, 1) ?>" y="<?= round($yBar, 1) ?>"
                                  width="<?= round($barW, 1) ?>" height="<?= round($barH, 1) ?>"
                                  rx="<?= $val > 0 ? 5 : 1 ?>"
                                  fill="<?= $fillBar ?>"/>

                            <?php if ($val > 0 && ($nPts <= 14 || $pt["count"] > 0)): ?>
                                <text x="<?= round($cx, 1) ?>" y="<?= round($yBar - 6, 1) ?>"
                                      text-anchor="middle" font-size="10.5" font-weight="700"
                                      fill="<?= $isMax ? '#15803d' : '#142b49' ?>">
                                    <?= e(formatRupiahSingkat($val)) ?>
                                </text>
                            <?php endif; ?>

                            <?php if ($pt["axis_label"] !== ""): ?>
                                <text x="<?= round($cx, 1) ?>" y="<?= $svgH - 16 ?>"
                                      text-anchor="middle" font-size="11" font-weight="700"
                                      fill="<?= $val > 0 ? '#1e293b' : '#94a3b8' ?>">
                                    <?= e($pt["axis_label"]) ?>
                                </text>
                            <?php endif; ?>
                        </g>
                    <?php endforeach; ?>
                </svg>
            </div>

            <div class="chart-detail-grid">
                <div class="chart-detail-box">
                    <span>Total Periode</span>
                    <strong><?= e(rupiah($totalPenghasilan)) ?></strong>
                    <small><?= $jumlahSelesai ?> pesanan • <?= $jumlahAktifDiagram ?> <?= $modeDiagram === "harian" ? "hari aktif" : "bulan aktif" ?></small>
                </div>
                <div class="chart-detail-box">
                    <span>Rata-rata <?= $modeDiagram === "harian" ? "Hari Aktif" : "Bulan Aktif" ?></span>
                    <strong><?= e(rupiah($rataAktifDiagram)) ?></strong>
                    <small>Rata-rata/order: <?= e(rupiah($rataRataOrder)) ?></small>
                </div>
                <div class="chart-detail-box">
                    <span>Tertinggi (Diagram)</span>
                    <strong style="color:var(--green);">
                        <?= $diagramTertinggi ? e(rupiah($diagramTertinggi["value"])) : "Rp0" ?>
                    </strong>
                    <small>
                        <?= $diagramTertinggi ? e($diagramTertinggi["short_title"] . " (" . $diagramTertinggi["count"] . " pesanan)") : "-" ?>
                    </small>
                </div>
                <div class="chart-detail-box">
                    <span>Terendah (Aktif)</span>
                    <strong style="color:var(--amber);">
                        <?= $diagramTerendah ? e(rupiah($diagramTerendah["value"])) : "Rp0" ?>
                    </strong>
                    <small>
                        <?= $diagramTerendah ? e($diagramTerendah["short_title"] . " (" . $diagramTerendah["count"] . " pesanan)") : "-" ?>
                    </small>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <div class="panel" style="margin-bottom:0;">
        <div class="panel-header">
            <div>
                <h2>Kontribusi per Armada</h2>
                <p>Distribusi pendapatan selesai berdasarkan jenis armada.</p>
            </div>
        </div>
        <?php if (empty($rekapArmada)): ?>
            <div class="empty-state">
                <strong>Belum ada data armada</strong>
            </div>
        <?php else: ?>
            <div class="armada-list">
                <?php foreach ($rekapArmada as $namaArmada => $info): ?>
                    <?php
                        $pctArmada = $totalPenghasilan > 0 ? round(($info["total"] / $totalPenghasilan) * 100, 1) : 0;
                        $rataArmada = $info["jumlah"] > 0 ? ($info["total"] / $info["jumlah"]) : 0;
                    ?>
                    <div>
                        <div class="armada-item-top">
                            <span><?= e($namaArmada) ?> (<?= $info["jumlah"] ?>x)</span>
                            <span><?= e(rupiah($info["total"])) ?> (<?= $pctArmada ?>%)</span>
                        </div>
                        <div class="bar-track">
                            <div class="bar-fill blue" style="width:<?= $pctArmada ?>%;"></div>
                        </div>
                        <div class="muted-text" style="font-size:11.5px;margin-top:3px;">
                            Rata-rata per trip: <?= e(rupiah($rataArmada)) ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="panel">
    <div class="panel-header">
        <div>
            <h2>Rekap Penghasilan per Bulan &amp; Tahun</h2>
            <p>Klik nama bulan untuk melihat diagram harian bulan tersebut.</p>
        </div>
    </div>

    <div class="table-wrapper" style="margin-bottom:22px;">
        <table class="table-compact">
            <thead>
                <tr>
                    <th>Periode (Bulan &amp; Tahun)</th>
                    <th>Pesanan Selesai</th>
                    <th>Total Jarak</th>
                    <th>Rata-rata / Pesanan</th>
                    <th>Total Penghasilan</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($rekapBulan)): ?>
                    <tr>
                        <td colspan="5" class="muted-text" style="text-align:center;padding:24px;">
                            Belum ada rekap penghasilan pada filter yang dipilih.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($rekapBulan as $rb): ?>
                        <?php
                            [$thKey, $blnKey] = explode("-", $rb["ym"]);
                            $urlBulan = "index.php?" . http_build_query([
                                "page" => "penghasilan",
                                "bulan" => (int) $blnKey,
                                "tahun" => (int) $thKey,
                                "bayar" => $filterBayar,
                                "skala" => $skalaDiagram
                            ]);
                            $rataBln = $rb["jumlah"] > 0 ? ($rb["total"] / $rb["jumlah"]) : 0;
                        ?>
                        <tr>
                            <td>
                                <a href="<?= e($urlBulan) ?>" style="font-weight:800;">
                                    <?= e($rb["label"]) ?>
                                </a>
                            </td>
                            <td><?= $rb["jumlah"] ?> pesanan</td>
                            <td><?= number_format($rb["jarak"], 1, ",", ".") ?> km</td>
                            <td><?= e(rupiah($rataBln)) ?></td>
                            <td><strong style="color:var(--green);"><?= e(rupiah($rb["total"])) ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                    <tr class="table-total-row">
                        <td>TOTAL</td>
                        <td><?= $jumlahSelesai ?> pesanan</td>
                        <td><?= number_format($totalJarak, 1, ",", ".") ?> km</td>
                        <td><?= e(rupiah($rataRataOrder)) ?></td>
                        <td style="color:var(--green);"><?= e(rupiah($totalPenghasilan)) ?></td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <div class="panel-header">
        <div>
            <h2>Rincian Transaksi Pesanan Selesai</h2>
            <p>Daftar lengkap setiap pesanan selesai yang membentuk total penghasilan di atas.</p>
        </div>
        <span class="pill-tag"><?= $jumlahSelesai ?> transaksi</span>
    </div>

    <div class="table-wrapper">
        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Waktu Selesai</th>
                    <th>Pelanggan</th>
                    <th>Kurir</th>
                    <th>Armada &amp; Jarak</th>
                    <th>Status Bayar</th>
                    <th>Pendapatan</th>
                    <th class="no-print">Bukti</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($transaksiSelesai)): ?>
                    <tr>
                        <td colspan="8">
                            <div class="empty-state">
                                <strong>Belum ada pesanan yang selesai</strong>
                                <p>Penghasilan akan muncul otomatis setelah kurir menyelesaikan pesanan.</p>
                            </div>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($transaksiSelesai as $tr): ?>
                        <?php
                            $waktuSelesai = $tr["selesai_pada"] ?: $tr["created_at"];
                            $buktiAda = ($tr["status_pembayaran"] === "diunggah" || !empty($tr["bukti_pembayaran"]));
                        ?>
                        <tr>
                            <td><strong>#<?= e($tr["id"]) ?></strong></td>
                            <td>
                                <?= e(date("d M Y H:i", strtotime($waktuSelesai))) ?><br>
                                <span class="muted-text">Angkut: <?= e($tr["tanggal_angkut"]) ?></span>
                            </td>
                            <td>
                                <strong><?= e($tr["nama_pelanggan"]) ?></strong><br>
                                <span class="muted-text">
                                    <?= !empty($tr["username_pelanggan"]) ? "@" . e($tr["username_pelanggan"]) : "Akun dihapus" ?>
                                </span>
                            </td>
                            <td><?= e($tr["username_kurir"] ?? "Kurir dihapus") ?></td>
                            <td><?= e($tr["kendaraan"]) ?> • <?= e($tr["jarak_km"]) ?> km</td>
                            <td>
                                <span class="badge <?= $buktiAda ? 'badge-selesai' : 'badge-menunggu' ?>">
                                    <?= $buktiAda ? "Bukti Diunggah" : "Tanpa Bukti Sistem" ?>
                                </span>
                            </td>
                            <td><strong style="color:var(--green);"><?= e(rupiah($tr["estimasi_biaya"])) ?></strong></td>
                            <td class="no-print">
                                <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                    <?php if (!empty($tr["bukti_pembayaran"])): ?>
                                        <button type="button" class="btn btn-sm btn-outline"
                                                onclick="bukaLightbox('../<?= e($tr['bukti_pembayaran']) ?>', 'Bukti Bayar #<?= e($tr['id']) ?>')">
                                            Bayar
                                        </button>
                                    <?php endif; ?>
                                    <?php if (!empty($tr["foto_bukti"])): ?>
                                        <button type="button" class="btn btn-sm btn-outline"
                                                onclick="bukaLightbox('../<?= e($tr['foto_bukti']) ?>', 'Bukti Kurir #<?= e($tr['id']) ?>')">
                                            Kurir
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <tr class="table-total-row">
                        <td colspan="6">TOTAL PENGHASILAN (<?= $jumlahSelesai ?> TRANSAKSI)</td>
                        <td style="color:var(--green);"><?= e(rupiah($totalPenghasilan)) ?></td>
                        <td class="no-print"></td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<div class="chart-tooltip" id="chartTooltip" role="status" aria-hidden="true"></div>

<?php
    // Siapkan dataset kedua mode (bulan & tanggal) untuk switch cepat tanpa reload halaman.
    $ptsBulanJs = [];
    if ($filterTahun > 0 && $filterBulan === 0) {
        for ($b = 1; $b <= 12; $b++) {
            $ymKey = sprintf("%04d-%02d", $filterTahun, $b);
            $val = $rekapBulan[$ymKey]["total"] ?? 0.0;
            $cnt = $rekapBulan[$ymKey]["jumlah"] ?? 0;
            $namaBln = namaBulanIndo($b);
            $ptsBulanJs[] = [
                "axis_label" => mb_substr($namaBln, 0, 3),
                "full_label" => $namaBln . " " . $filterTahun,
                "short_title" => mb_substr($namaBln, 0, 3) . " " . $filterTahun,
                "value" => (float) $val,
                "count" => (int) $cnt
            ];
        }
    } else {
        foreach (array_reverse($rekapBulan, true) as $bInfo) {
            $ptsBulanJs[] = [
                "axis_label" => $bInfo["short_label"],
                "full_label" => $bInfo["label"],
                "short_title" => $bInfo["short_label"],
                "value" => (float) $bInfo["total"],
                "count" => (int) $bInfo["jumlah"]
            ];
        }
    }

    $ptsTanggalJs = [];
    if ($filterBulan > 0) {
        $jumlahHariJs = (int) date("t", strtotime(sprintf("%04d-%02d-01", $filterTahun, $filterBulan)));
        $namaBlnJs = namaBulanIndo($filterBulan);
        $singkatBlnJs = mb_substr($namaBlnJs, 0, 3);
        for ($d = 1; $d <= $jumlahHariJs; $d++) {
            $val = $rekapHarian[$d]["total"] ?? 0.0;
            $cnt = $rekapHarian[$d]["jumlah"] ?? 0;
            $ptsTanggalJs[] = [
                "axis_label" => ($d === 1 || $d % 5 === 0 || $d === $jumlahHariJs || $cnt > 0) ? (string) $d : "",
                "full_label" => sprintf("%02d %s %d", $d, $namaBlnJs, $filterTahun),
                "short_title" => sprintf("%02d %s", $d, $singkatBlnJs),
                "value" => (float) $val,
                "count" => (int) $cnt
            ];
        }
    } else {
        $rekapTglSorted = $rekapTanggal;
        ksort($rekapTglSorted);
        foreach ($rekapTglSorted as $tInfo) {
            $ptsTanggalJs[] = [
                "axis_label" => $tInfo["short_label"],
                "full_label" => $tInfo["full_label"],
                "short_title" => $tInfo["short_label"],
                "value" => (float) $tInfo["total"],
                "count" => (int) $tInfo["jumlah"]
            ];
        }
    }
?>
<script>
(function () {
    const tooltip = document.getElementById("chartTooltip");
    const svgEl = document.querySelector(".svg-chart");
    const chartWrap = document.querySelector(".svg-chart-wrap");
    const zoomInBtn = document.getElementById("zoomInTanggalBtn");
    const zoomOutBtn = document.getElementById("zoomOutBulanBtn");
    const judulEl = document.getElementById("diagramJudul");
    const subJudulEl = document.getElementById("diagramSubJudul");
    const skalaMode = <?= json_encode($skalaDiagram) ?>;
    let modeSaatIni = <?= json_encode($tampilanDiagram) ?>;

    const datasets = {
        bulan: <?= json_encode($ptsBulanJs, JSON_UNESCAPED_UNICODE) ?>,
        tanggal: <?= json_encode($ptsTanggalJs, JSON_UNESCAPED_UNICODE) ?>
    };

    function formatRp(n) {
        return "Rp" + Math.round(n).toLocaleString("id-ID");
    }

    function formatSingkat(n) {
        if (n <= 0) return "Rp0";
        if (n >= 1e9) return "Rp" + (n / 1e9).toFixed(1).replace(".", ",").replace(/,0$/, "") + " M";
        if (n >= 1e6) return "Rp" + (n / 1e6).toFixed(1).replace(".", ",").replace(/,0$/, "") + " jt";
        if (n >= 1e3) return "Rp" + Math.round(n / 1e3).toLocaleString("id-ID") + " rb";
        return "Rp" + Math.round(n).toLocaleString("id-ID");
    }

    function bindTooltip() {
        if (!tooltip) return;
        document.querySelectorAll(".svg-bar-group").forEach(function (g) {
            g.addEventListener("mouseenter", function () {
                const label = g.getAttribute("data-label") || "";
                const total = g.getAttribute("data-total") || "Rp0";
                const count = g.getAttribute("data-count") || "0";
                const avg = g.getAttribute("data-avg") || "Rp0";
                tooltip.innerHTML =
                    "<strong>" + label + "</strong><br>" +
                    "Penghasilan: <strong>" + total + "</strong><br>" +
                    "Pesanan selesai: " + count + "<br>" +
                    "Rata-rata/pesanan: " + avg;
                tooltip.classList.add("show");
                tooltip.setAttribute("aria-hidden", "false");
            });

            g.addEventListener("mousemove", function (e) {
                const offset = 14;
                let x = e.clientX + offset;
                let y = e.clientY - 12;
                if (x + 230 > window.innerWidth) x = e.clientX - 220;
                tooltip.style.left = x + "px";
                tooltip.style.top = y + "px";
            });

            g.addEventListener("mouseleave", function () {
                tooltip.classList.remove("show");
                tooltip.setAttribute("aria-hidden", "true");
            });
        });
    }

    function renderDiagram(mode) {
        const pts = datasets[mode] || [];
        if (!svgEl || !pts.length) return;

        const svgW = 760, svgH = 290, padL = 78, padR = 18, padT = 28, padB = 42;
        const plotW = svgW - padL - padR;
        const plotH = svgH - padT - padB;
        const stepW = plotW / Math.max(1, pts.length);
        const barW = Math.min(46, Math.max(10, stepW * 0.58));

        let maxVal = 0;
        let sumVal = 0;
        let activeCount = 0;
        pts.forEach(function (p) {
            if (p.value > maxVal) maxVal = p.value;
            if (p.value > 0) { sumVal += p.value; activeCount++; }
        });
        const maxSkala = maxVal > 0 ? maxVal : 100000;
        const avgAktif = activeCount > 0 ? sumVal / activeCount : 0;

        function calcRatio(v) {
            if (v <= 0 || maxSkala <= 0) return 0;
            return skalaMode === "proporsional" ? Math.sqrt(v) / Math.sqrt(maxSkala) : v / maxSkala;
        }

        let html = '<defs>' +
            '<linearGradient id="barBlue" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="#3b82f6"/><stop offset="100%" stop-color="#142b49"/></linearGradient>' +
            '<linearGradient id="barGreen" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="#22c55e"/><stop offset="100%" stop-color="#15803d"/></linearGradient>' +
            '</defs>';

        for (let g = 0; g <= 4; g++) {
            const frac = g / 4;
            const yGrid = (padT + plotH - frac * plotH).toFixed(1);
            const tickVal = skalaMode === "proporsional" ? Math.pow(frac, 2) * maxSkala : frac * maxSkala;
            html += '<line x1="' + padL + '" y1="' + yGrid + '" x2="' + (svgW - padR) + '" y2="' + yGrid + '" stroke="' + (g === 0 ? '#cbd5e1' : '#e8edf5') + '" stroke-dasharray="' + (g === 0 ? '0' : '4 4') + '" stroke-width="1"/>';
            html += '<text x="' + (padL - 10) + '" y="' + (parseFloat(yGrid) + 4).toFixed(1) + '" text-anchor="end" font-size="11" font-weight="600" fill="#64748b">' + formatSingkat(tickVal) + '</text>';
        }

        if (avgAktif > 0) {
            const avgY = (padT + plotH - calcRatio(avgAktif) * plotH).toFixed(1);
            html += '<line x1="' + padL + '" y1="' + avgY + '" x2="' + (svgW - padR) + '" y2="' + avgY + '" stroke="#ff9d35" stroke-width="2" stroke-dasharray="6 4"/>';
        }

        pts.forEach(function (pt, idx) {
            const cx = padL + idx * stepW + stepW / 2;
            const xBar = cx - barW / 2;
            const val = pt.value;
            const barH = val > 0 ? Math.max(8, calcRatio(val) * plotH) : 3;
            const yBar = padT + plotH - barH;
            const isMax = maxVal > 0 && val > 0 && Math.abs(val - maxVal) < 0.01;
            const fillBar = val <= 0 ? "#e2e8f0" : (isMax ? "url(#barGreen)" : "url(#barBlue)");
            const avgPt = pt.count > 0 ? val / pt.count : 0;

            html += '<g class="svg-bar-group" data-label="' + pt.full_label.replace(/"/g, "&quot;") + '" data-total="' + formatRp(val) + '" data-count="' + pt.count + '" data-avg="' + formatRp(avgPt) + '" style="cursor:pointer;">';
            html += '<rect x="' + (padL + idx * stepW).toFixed(1) + '" y="' + padT + '" width="' + stepW.toFixed(1) + '" height="' + plotH + '" fill="transparent"/>';
            html += '<rect x="' + xBar.toFixed(1) + '" y="' + yBar.toFixed(1) + '" width="' + barW.toFixed(1) + '" height="' + barH.toFixed(1) + '" rx="' + (val > 0 ? 5 : 1) + '" fill="' + fillBar + '"/>';
            if (val > 0 && (pts.length <= 14 || pt.count > 0)) {
                html += '<text x="' + cx.toFixed(1) + '" y="' + (yBar - 6).toFixed(1) + '" text-anchor="middle" font-size="10.5" font-weight="700" fill="' + (isMax ? '#15803d' : '#142b49') + '">' + formatSingkat(val) + '</text>';
            }
            if (pt.axis_label) {
                html += '<text x="' + cx.toFixed(1) + '" y="' + (svgH - 16) + '" text-anchor="middle" font-size="11" font-weight="700" fill="' + (val > 0 ? '#1e293b' : '#94a3b8') + '">' + pt.axis_label + '</text>';
            }
            html += '</g>';
        });

        svgEl.innerHTML = html;
        bindTooltip();
    }

    window.setModeDiagram = function (mode) {
        if (mode !== "bulan" && mode !== "tanggal") return;
        modeSaatIni = mode;
        if (zoomOutBtn) zoomOutBtn.classList.toggle("active", mode === "bulan");
        if (zoomInBtn) zoomInBtn.classList.toggle("active", mode === "tanggal");
        if (judulEl) judulEl.textContent = mode === "tanggal" ? "Diagram Penghasilan Per Tanggal" : "Diagram Penghasilan Bulanan";
        if (subJudulEl) subJudulEl.textContent = mode === "tanggal"
            ? "Rincian pemasukan per tanggal transaksi selesai. Klik − Per Bulan atau Ctrl+Scroll untuk memperkecil."
            : "Perbandingan penghasilan dari pesanan selesai per bulan. Klik + Per Tanggal atau Ctrl+Scroll untuk memperbesar.";
        renderDiagram(mode);
    };

    bindTooltip();

    // Ctrl + Scroll (atau pinch zoom) di area diagram mengganti tampilan tanpa reload & tanpa scroll ke atas.
    if (chartWrap) {
        chartWrap.addEventListener("wheel", function (e) {
            if (!e.ctrlKey) return;
            e.preventDefault();
            if (e.deltaY < 0 && modeSaatIni === "bulan") {
                window.setModeDiagram("tanggal");
            } else if (e.deltaY > 0 && modeSaatIni === "tanggal") {
                window.setModeDiagram("bulan");
            }
        }, { passive: false });
    }
})();
</script>
