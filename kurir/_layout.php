<?php
// ========================================================
// Layout bersama Dashboard Kurir (sidebar + konten).
// ========================================================
function kurir_icon($nama) {
    $ikon = [
        "tugas" => '<path d="M9 6h11M9 12h11M9 18h11"></path>'
            . '<circle cx="4" cy="6" r="1"></circle>'
            . '<circle cx="4" cy="12" r="1"></circle>'
            . '<circle cx="4" cy="18" r="1"></circle>',
        "status" => '<rect x="5" y="4" width="14" height="17" rx="2"></rect>'
            . '<path d="M9 4V3h6v1"></path>'
            . '<path d="M9 12l2 2 4-4"></path>',
        "selesai" => '<circle cx="12" cy="12" r="9"></circle>'
            . '<path d="M9 12l2 2 4-4"></path>',
        "home" => '<path d="M3 10.5L12 3l9 7.5"></path>'
            . '<path d="M5 9.5V20h5v-6h4v6h5V9.5"></path>',
        "logout" => '<path d="M15 4h5v5"></path>'
            . '<path d="M20 4l-9 9"></path>'
            . '<path d="M19 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1h5"></path>',
        "menu" => '<path d="M4 7h16M4 12h16M4 17h16"></path>',
        "close" => '<path d="M6 6l12 12M18 6L6 18"></path>',
        "phone" => '<path d="M6.6 3h3l1.5 4-2 1.4a12 12 0 0 0 5.5 5.5l1.4-2 4 1.5v3a2 2 0 0 1-2.2 2A16 16 0 0 1 4.6 5.2 2 2 0 0 1 6.6 3z"></path>'
    ];

    return '<svg class="ikon" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
        . 'stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" '
        . 'aria-hidden="true">' . ($ikon[$nama] ?? "") . '</svg>';
}

function kurir_header($active, $judul = "Dashboard Kurir", $extraHead = "") {
    global $user;

    $menu = [
        ["tugas", "Daftar Tugas", "index.php?view=tugas", "tugas"],
        ["dijalankan", "Tugas yang Dijalankan", "index.php?view=dijalankan", "status"],
        ["selesai", "Pesanan Selesai", "index.php?view=selesai", "selesai"]
    ];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Halaman kurir Angkutin untuk mengelola tugas pengangkutan.">
    <title><?= e($judul) ?> - Angkutin</title>

    <?php require __DIR__ . "/../includes/favicon.php"; ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/kurir.css?v=20261128a">
    <?= $extraHead ?>
</head>
<body>

<div class="kurir-shell">

    <aside class="sidebar" aria-label="Menu utama kurir">
        <div class="sidebar-brand">
            <span class="brand-logo">
                <img
                    src="../Gambar/Logo_Usaha.png"
                    alt="Logo Angkutin"
                    width="40"
                    height="40">
            </span>
            <span class="brand-copy">
                <strong>Angkut<span>in.</span></strong>
                <small>Panel Kurir</small>
            </span>
            <button
                class="sidebar-close"
                type="button"
                aria-label="Tutup menu">
                <?= kurir_icon("close") ?>
            </button>
        </div>

        <p class="sidebar-label">Menu Kurir</p>

        <nav class="sidebar-nav" aria-label="Menu kurir">
            <?php foreach ($menu as $item): ?>
                <a href="<?= e($item[2]) ?>"
                   data-menu="<?= e($item[0]) ?>"
                   class="<?= $active === $item[0] ? "active" : "" ?>">
                    <span class="menu-icon"><?= kurir_icon($item[3]) ?></span>
                    <span><?= e($item[1]) ?></span>
                </a>
            <?php endforeach; ?>
        </nav>

        <div class="sidebar-footer">
            <?php
                $fotoKurir = (!empty($user["foto_profil"]) && is_file(__DIR__ . "/../" . $user["foto_profil"]))
                    ? "../" . $user["foto_profil"]
                    : "";
            ?>
            <a href="../profil.php" class="kurir-profile-box" title="Buka Profil Saya">
                <div class="kurir-avatar">
                    <?php if ($fotoKurir !== ""): ?>
                        <img src="<?= e($fotoKurir) ?>" alt="Foto profil <?= e($user["username"]) ?>">
                    <?php else: ?>
                        <?= e(mb_strtoupper(mb_substr($user["username"], 0, 1, "UTF-8"), "UTF-8")) ?>
                    <?php endif; ?>
                </div>
                <div class="kurir-profile-info">
                    <strong><?= e($user["username"]) ?></strong>
                    <span>Kurir Aktif · Lihat Profil</span>
                </div>
            </a>

            <a class="sidebar-btn" href="../Halaman_utama.php">
                <span class="menu-icon"><?= kurir_icon("home") ?></span>
                <span>Halaman Utama</span>
            </a>

            <a class="logout-link"
               href="../auth/logout.php"
               onclick="return confirm('Yakin ingin logout dari Angkutin?');">
                <span class="menu-icon"><?= kurir_icon("logout") ?></span>
                <span>Logout</span>
            </a>
        </div>
    </aside>

    <div class="sidebar-overlay" aria-hidden="true"></div>

    <div class="kurir-main">
        <header class="topbar">
            <button
                class="sidebar-toggle"
                type="button"
                aria-label="Buka menu"
                aria-expanded="false">
                <?= kurir_icon("menu") ?>
            </button>

            <div>
                <h1><?= e($judul) ?></h1>
                <p>Kelola tugas pengangkutan, rute, dan live tracking pengiriman.</p>
            </div>
            <span class="role-badge">Kurir Angkutin</span>
        </header>

        <main class="content">
<?php
}

function kurir_footer($extraScripts = "") {
?>
        </main>
    </div>
</div>

<script src="../assets/js/kurir_ui.js?v=20261127a"></script>
<?= $extraScripts ?>
</body>
</html>
<?php
}
