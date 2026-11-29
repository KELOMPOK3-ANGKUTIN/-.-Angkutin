<?php
/**
 * Sumber Favicon tunggal untuk seluruh halaman website Angkutin.
 * Menghitung URL relatif terhadap root web secara otomatis agar bekerja
 * dari halaman utama maupun subfolder (admin/, kurir/, auth/, pesanan/).
 */
$docRoot = str_replace("\\", "/", rtrim((string) ($_SERVER["DOCUMENT_ROOT"] ?? ""), "/\\"));
$projectRoot = str_replace("\\", "/", realpath(__DIR__ . "/..") ?: dirname(__DIR__));

$baseUrl = "";
if ($docRoot !== "" && stripos($projectRoot, $docRoot) === 0) {
    $baseUrl = substr($projectRoot, strlen($docRoot));
}
$baseUrl = "/" . trim($baseUrl, "/");
if ($baseUrl === "/") {
    $baseUrl = "";
}

$faviconUrl = htmlspecialchars($baseUrl . "/Gambar/Logo_Usaha.png?v=20261128", ENT_QUOTES, "UTF-8");
?>
<link rel="icon" type="image/png" href="<?= $faviconUrl ?>">
<link rel="shortcut icon" type="image/png" href="<?= $faviconUrl ?>">
<link rel="apple-touch-icon" href="<?= $faviconUrl ?>">
