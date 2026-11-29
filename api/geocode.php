<?php
// ========================================================
// PROXY GEOCODING NOMINATIM UNTUK PETA ANGKUTIN
// Alamat berasal dari tabel pesanan. Script ini hanya menerjemahkan
// alamat asli menjadi koordinat; TIDAK membuat koordinat palsu.
// ========================================================
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");

function balas_geocode($data, $kode = 200) {
    http_response_code($kode);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!isset($_SESSION["user_id"])) {
    balas_geocode(["ok" => false, "pesan" => "Belum login."], 401);
}

// Reverse geocoding: koordinat GPS kurir diterjemahkan menjadi alamat asli
// untuk popup marker. Tetap memakai proxy ini agar User-Agent tetap valid.
if (($_GET["action"] ?? "") === "reverse") {
    $latReverse = filter_var($_GET["lat"] ?? "", FILTER_VALIDATE_FLOAT);
    $lngReverse = filter_var($_GET["lng"] ?? "", FILTER_VALIDATE_FLOAT);

    if (
        $latReverse === false || $lngReverse === false
        || $latReverse < -90 || $latReverse > 90
        || $lngReverse < -180 || $lngReverse > 180
    ) {
        balas_geocode(["ok" => false, "pesan" => "Koordinat tidak valid."], 400);
    }

    if (!isset($_SESSION["geocode_cache"]) || !is_array($_SESSION["geocode_cache"])) {
        $_SESSION["geocode_cache"] = [];
    }

    $kunciReverse = "rev:" . round($latReverse, 4) . ":" . round($lngReverse, 4);

    if (
        isset($_SESSION["geocode_cache"][$kunciReverse])
        && time() - $_SESSION["geocode_cache"][$kunciReverse]["waktu"] < 86400
    ) {
        balas_geocode($_SESSION["geocode_cache"][$kunciReverse]["data"]);
    }

    $urlReverse = "https://nominatim.openstreetmap.org/reverse?"
        . http_build_query([
            "format" => "jsonv2",
            "lat" => $latReverse,
            "lon" => $lngReverse,
            "zoom" => 18,
            "addressdetails" => 1,
            "accept-language" => "id,en"
        ]);

    $responsReverse = minta_nominatim($urlReverse);

    if (
        isset($responsReverse["data"])
        && !empty($responsReverse["data"]["display_name"])
    ) {
        $hasilReverse = [
            "ok" => true,
            "display_name" => (string) $responsReverse["data"]["display_name"]
        ];

        if (count($_SESSION["geocode_cache"]) > 50) {
            array_shift($_SESSION["geocode_cache"]);
        }

        $_SESSION["geocode_cache"][$kunciReverse] = [
            "waktu" => time(),
            "data" => $hasilReverse
        ];

        balas_geocode($hasilReverse);
    }

    balas_geocode(["ok" => false, "pesan" => "Alamat GPS tidak ditemukan."], 404);
}

$alamat = trim((string) ($_GET["q"] ?? ""));
$alamat = preg_replace('/\s+/u', ' ', $alamat);
$panjang = function_exists("mb_strlen") ? mb_strlen($alamat) : strlen($alamat);

if ($alamat === "" || $panjang > 500) {
    balas_geocode(["ok" => false, "pesan" => "Alamat tidak valid."], 400);
}

// Cache per session agar alamat yang sama tidak berulang kali
// meminta ke Nominatim (kebijakan batas 1 permintaan/detik).
if (!isset($_SESSION["geocode_cache"]) || !is_array($_SESSION["geocode_cache"])) {
    $_SESSION["geocode_cache"] = [];
}

$kunciCache = md5($alamat);

if (
    isset($_SESSION["geocode_cache"][$kunciCache])
    && time() - $_SESSION["geocode_cache"][$kunciCache]["waktu"] < 86400
) {
    balas_geocode($_SESSION["geocode_cache"][$kunciCache]["data"]);
}

function kandidat_alamat($alamat) {
    // Buang sufiks negara yang dobel, lalu susun beberapa varian pencarian.
    $pokok = $alamat;

    while (preg_match('/,\s*Indonesia\s*$/iu', $pokok)) {
        $pokok = trim(preg_replace('/,\s*Indonesia\s*$/iu', '', $pokok));
    }

    if ($pokok === "") {
        $pokok = $alamat;
    }

    $kandidat = [$alamat];

    if (!preg_match('/indonesia\s*$/iu', $alamat)) {
        $kandidat[] = $alamat . ", Indonesia";
    }

    $kandidat[] = $pokok . ", Indonesia";

    return array_values(array_unique($kandidat));
}

function cari_nominatim($query) {
    return minta_nominatim(
        "https://nominatim.openstreetmap.org/search?"
        . http_build_query([
            "format" => "jsonv2",
            "limit" => 5,
            "countrycodes" => "id",
            "addressdetails" => 1,
            "accept-language" => "id,en",
            "q" => $query
        ])
    );
}

function minta_nominatim($url) {
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_USERAGENT => "AngkutinDashboard/1.0 (http://localhost/angkutin_baru)",
        CURLOPT_HTTPHEADER => ["Accept: application/json"]
    ]);

    $isi = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $kesalahan = curl_error($curl);
    curl_close($curl);

    if ($isi === false || $status !== 200) {
        return ["error" => $kesalahan !== "" ? $kesalahan : "HTTP " . $status];
    }

    $data = json_decode($isi, true);

    if (!is_array($data)) {
        return ["error" => "Respons Nominatim bukan JSON."];
    }

    return ["data" => $data];
}

$hasil = null;
$pesanError = "";

foreach (kandidat_alamat($alamat) as $indeks => $query) {
    if ($indeks > 0) {
        usleep(1100000); // Nominatim: maksimal 1 permintaan per detik.
    }

    $respons = cari_nominatim($query);

    if (isset($respons["error"])) {
        $pesanError = $respons["error"];
        continue;
    }

    foreach ($respons["data"] as $item) {
        // Nominatim memakai key "lon" (bukan "lng") untuk longitude.
        if (
            !isset($item["lat"], $item["lon"])
            || !is_numeric($item["lat"])
            || !is_numeric($item["lon"])
        ) {
            continue;
        }

        $hasil = [
            "ok" => true,
            "lat" => (float) $item["lat"],
            "lng" => (float) $item["lon"],
            "display_name" => (string) ($item["display_name"] ?? $query),
            "query" => $query
        ];
        break 2;
    }
}

if (!$hasil) {
    $pesan = "Alamat tidak ditemukan di Nominatim: " . $alamat;
    if ($pesanError !== "") {
        $pesan .= " (" . $pesanError . ")";
    }

    balas_geocode(["ok" => false, "pesan" => $pesan], 404);
}

if (count($_SESSION["geocode_cache"]) > 50) {
    array_shift($_SESSION["geocode_cache"]);
}

$_SESSION["geocode_cache"][$kunciCache] = [
    "waktu" => time(),
    "data" => $hasil
];

balas_geocode($hasil);
