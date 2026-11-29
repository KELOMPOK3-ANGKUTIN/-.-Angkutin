<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: auth/Form%20login.php'); exit;
}
require_once __DIR__ . '/koneksi.php';
$userId = (int) $_SESSION['user_id'];
$role = $_SESSION['role'] ?? 'pelanggan';
$pesan = ''; $jenisPesan = 'success';

function h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function redirectProfil() { header('Location: profil.php'); exit; }

if (empty($_SESSION['csrf_profil'])) $_SESSION['csrf_profil'] = bin2hex(random_bytes(32));

// Ambil data akun
$stmt = mysqli_prepare($conn, 'SELECT id, username, email, password, role, bio, foto_profil FROM users WHERE id = ? LIMIT 1');
mysqli_stmt_bind_param($stmt, 'i', $userId);
mysqli_stmt_execute($stmt);
$akun = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);
if (!$akun) { $_SESSION = []; session_destroy(); header('Location: auth/Form%20login.php'); exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_profil'], $_POST['csrf_token'] ?? '')) {
        $pesan = 'Permintaan tidak valid. Muat ulang halaman lalu coba lagi.'; $jenisPesan = 'error';
    } else {
        $aksi = $_POST['aksi'] ?? '';
        try {
            if ($aksi === 'profil') {
                $username = trim($_POST['username'] ?? '');
                $email = trim($_POST['email'] ?? '');
                $bio = trim($_POST['bio'] ?? '');
                if ($username === '' || mb_strlen($username) > 50) throw new Exception('Username wajib diisi dan maksimal 50 karakter.');
                if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) throw new Exception('Format email tidak valid.');
                if (mb_strlen($bio) > 160) throw new Exception('Bio maksimal 160 karakter.');

                $cek = mysqli_prepare($conn, 'SELECT id FROM users WHERE (username = ? OR email = ?) AND id <> ? LIMIT 1');
                mysqli_stmt_bind_param($cek, 'ssi', $username, $email, $userId);
                mysqli_stmt_execute($cek); $duplikat = mysqli_fetch_assoc(mysqli_stmt_get_result($cek)); mysqli_stmt_close($cek);
                if ($duplikat) throw new Exception('Username atau email sudah digunakan akun lain.');

                $fotoBaru = $akun['foto_profil'] ?? null;
                if (isset($_FILES['foto_profil']) && $_FILES['foto_profil']['error'] !== UPLOAD_ERR_NO_FILE) {
                    if ($_FILES['foto_profil']['error'] !== UPLOAD_ERR_OK) throw new Exception('Upload foto gagal. Coba lagi.');
                    if ($_FILES['foto_profil']['size'] > 3 * 1024 * 1024) throw new Exception('Ukuran foto maksimal 3 MB.');
                    $finfo = new finfo(FILEINFO_MIME_TYPE); $mime = $finfo->file($_FILES['foto_profil']['tmp_name']);
                    $exts = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp'];
                    if (!isset($exts[$mime])) throw new Exception('Foto harus berformat JPG, PNG, atau WEBP.');
                    $folder = __DIR__ . '/uploads/foto_profil';
                    if (!is_dir($folder) && !mkdir($folder, 0755, true)) throw new Exception('Folder foto profil tidak dapat dibuat.');
                    $namaFile = bin2hex(random_bytes(16)) . '.' . $exts[$mime];
                    if (!move_uploaded_file($_FILES['foto_profil']['tmp_name'], $folder . '/' . $namaFile)) throw new Exception('Foto gagal disimpan.');
                    $fotoBaru = 'uploads/foto_profil/' . $namaFile;
                }
                $up = mysqli_prepare($conn, 'UPDATE users SET username = ?, email = ?, bio = ?, foto_profil = ? WHERE id = ?');
                mysqli_stmt_bind_param($up, 'ssssi', $username, $email, $bio, $fotoBaru, $userId);
                mysqli_stmt_execute($up); mysqli_stmt_close($up);
                $_SESSION['username'] = $username; $_SESSION['email'] = $email;
                $_SESSION['flash_profil'] = 'Profil berhasil diperbarui.'; redirectProfil();
            } elseif ($aksi === 'password') {
                $lama = $_POST['password_lama'] ?? ''; $baru = $_POST['password_baru'] ?? ''; $konfirmasi = $_POST['konfirmasi_password'] ?? '';
                if (!password_verify($lama, $akun['password'])) throw new Exception('Password saat ini tidak sesuai.');
                if (strlen($baru) < 8) throw new Exception('Password baru minimal 8 karakter.');
                if ($baru !== $konfirmasi) throw new Exception('Konfirmasi password tidak sama.');
                $hash = password_hash($baru, PASSWORD_DEFAULT);
                $up = mysqli_prepare($conn, 'UPDATE users SET password = ? WHERE id = ?');
                mysqli_stmt_bind_param($up, 'si', $hash, $userId); mysqli_stmt_execute($up); mysqli_stmt_close($up);
                $_SESSION['flash_profil'] = 'Password berhasil diganti.'; redirectProfil();
            }
        } catch (Throwable $e) { $pesan = $e->getMessage(); $jenisPesan = 'error'; }
    }
}
if (!empty($_SESSION['flash_profil'])) { $pesan = $_SESSION['flash_profil']; unset($_SESSION['flash_profil']); }

// Refresh data setelah kemungkinan perubahan
$stmt = mysqli_prepare($conn, 'SELECT username, email, role, bio, foto_profil FROM users WHERE id = ? LIMIT 1');
mysqli_stmt_bind_param($stmt, 'i', $userId); mysqli_stmt_execute($stmt);
$profil = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)); mysqli_stmt_close($stmt);

$riwayat = [];
if ($role === 'pelanggan') {
    $q = mysqli_prepare($conn, 'SELECT id, kendaraan, alamat_penjemputan, alamat_tujuan, tanggal_angkut, estimasi_biaya, status, created_at FROM pesanan WHERE user_id = ? ORDER BY created_at DESC LIMIT 30');
    mysqli_stmt_bind_param($q, 'i', $userId); mysqli_stmt_execute($q); $res = mysqli_stmt_get_result($q);
    while ($r = mysqli_fetch_assoc($res)) $riwayat[] = $r;
    mysqli_stmt_close($q);
}
$foto = !empty($profil['foto_profil']) ? $profil['foto_profil'] : '';
$inisial = strtoupper(mb_substr($profil['username'] ?? 'A', 0, 1));
$labelStatus = ['menunggu'=>'Menunggu','terkonfirm'=>'Terkonfirmasi','diproses'=>'Diproses','selesai'=>'Selesai','dibatalkan'=>'Dibatalkan','ditolak_kurir'=>'Ditolak kurir'];
?>
<!DOCTYPE html>
<html lang="id"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Profil Saya - Angkutin</title>
<?php require __DIR__ . "/includes/favicon.php"; ?>
<style>
:root{--navy:#142b49;--blue:#2d6cdf;--ink:#182538;--muted:#718096;--line:#e8edf4;--bg:#f4f7fb;--white:#fff;--pink:#ff4d79;}
*{box-sizing:border-box}body{margin:0;background:var(--bg);font-family:Inter,Segoe UI,Arial,sans-serif;color:var(--ink)}a{text-decoration:none;color:inherit}
.topbar{height:70px;background:#fff;border-bottom:1px solid var(--line);display:flex;align-items:center;justify-content:space-between;padding:0 max(5%,calc((100% - 1120px)/2));position:sticky;top:0;z-index:5}
.brand{font-size:23px;font-weight:850;color:var(--navy);letter-spacing:-1px}.brand span{color:var(--blue)}.top-actions{display:flex;align-items:center;gap:10px}.top-actions a{padding:10px 15px;border-radius:11px;font-weight:700;font-size:13px;background:#f0f4fa;color:var(--navy)}
.wrap{max-width:1060px;margin:34px auto;padding:0 20px}.heading{margin:0 0 20px}.heading h1{font-size:27px;margin:0 0 6px;letter-spacing:-.7px}.heading p{margin:0;color:var(--muted);font-size:14px}
.layout{display:grid;grid-template-columns:270px 1fr;gap:22px;align-items:start}.card{background:var(--white);border:1px solid var(--line);border-radius:20px;box-shadow:0 8px 30px #203a5b0a;overflow:hidden}.side{padding:24px 18px}.userbox{text-align:center;padding:10px 8px 22px;border-bottom:1px solid var(--line)}.avatar{width:104px;height:104px;border-radius:50%;object-fit:cover;border:4px solid #edf3ff;display:flex;align-items:center;justify-content:center;margin:0 auto 13px;background:linear-gradient(135deg,#dceaff,#e9e2ff);font-size:36px;font-weight:850;color:var(--navy)}.userbox h2{font-size:18px;margin:0 0 5px}.handle{color:var(--muted);font-size:13px}.bio{color:#58677b;font-size:13px;line-height:1.5;margin:10px 0 0;white-space:pre-wrap;overflow-wrap:anywhere}.menu{padding-top:16px;display:grid;gap:6px}.menu button{border:0;background:transparent;text-align:left;padding:13px 14px;border-radius:12px;font-size:14px;font-weight:700;color:#5c6a7d;cursor:pointer;display:flex;gap:11px;align-items:center}.menu button.active,.menu button:hover{background:#edf4ff;color:var(--blue)}.menu .ico{width:22px;text-align:center;font-size:17px}
.content{padding:28px}.panel{display:none}.panel.active{display:block}.panel h2{font-size:20px;margin:0 0 5px}.sub{color:var(--muted);font-size:13px;margin:0 0 23px}.formgrid{display:grid;grid-template-columns:1fr 1fr;gap:17px}.field{display:flex;flex-direction:column;gap:7px}.field.full{grid-column:1/-1}.field label{font-size:13px;font-weight:750;color:#40516a}.field input,.field textarea{width:100%;border:1px solid #dce4ef;border-radius:11px;padding:12px 13px;font:inherit;font-size:14px;outline:none;background:#fbfcfe}.field input:focus,.field textarea:focus{border-color:#80aaf5;box-shadow:0 0 0 3px #2d6cdf14}.field textarea{resize:vertical;min-height:90px}.hint{font-size:11px;color:var(--muted)}.save{border:0;border-radius:11px;padding:12px 19px;background:var(--blue);color:#fff;font-weight:800;cursor:pointer;margin-top:20px}.save:hover{background:#1d55b8}.photo-row{display:flex;align-items:center;gap:18px;margin-bottom:22px}.photo-row .avatar{margin:0;width:82px;height:82px;font-size:28px}.notice{padding:12px 15px;border-radius:12px;margin-bottom:18px;font-size:13px;font-weight:650;background:#e8f8ef;color:#177245}.notice.error{background:#fff0f0;color:#b42318}.orders{display:grid;gap:12px}.order{border:1px solid var(--line);border-radius:14px;padding:16px}.orderhead{display:flex;justify-content:space-between;gap:10px;align-items:center}.order strong{font-size:14px}.pill{font-size:11px;font-weight:800;border-radius:30px;padding:6px 10px;background:#eef3fa;color:#42546b}.pill.selesai{background:#e7f8ee;color:#16804a}.pill.diproses,.pill.terkonfirm{background:#eaf2ff;color:#2862c7}.pill.dibatalkan,.pill.ditolak_kurir{background:#fff0f0;color:#c23a3a}.order p{font-size:12px;color:#68778b;margin:9px 0 0;line-height:1.5}.orderfoot{display:flex;justify-content:space-between;gap:10px;margin-top:12px;font-size:12px;font-weight:750}.orderfoot a{color:var(--blue)}.empty{text-align:center;padding:35px 15px;color:var(--muted);border:1px dashed #d7e0ec;border-radius:14px}.empty b{display:block;color:var(--ink);margin-bottom:6px}.security-note{background:#f3f7ff;border:1px solid #e2ebfb;padding:14px;border-radius:12px;color:#536782;font-size:12px;line-height:1.6;margin-top:17px}
@media(max-width:760px){.wrap{margin:22px auto}.layout{grid-template-columns:1fr}.side{padding:17px}.userbox{display:flex;align-items:center;text-align:left;gap:14px;padding:0 0 15px}.userbox .avatar{width:66px;height:66px;margin:0;font-size:24px;flex-shrink:0}.userbox h2{font-size:16px}.bio{margin:4px 0 0}.menu{grid-template-columns:repeat(3,1fr);gap:5px}.menu button{justify-content:center;flex-direction:column;gap:4px;padding:10px 4px;font-size:11px}.content{padding:20px}.formgrid{grid-template-columns:1fr}.field.full{grid-column:auto}.topbar{padding:0 18px}.top-actions a{padding:9px 10px;font-size:12px}}
</style></head><body>
<header class="topbar"><a class="brand" href="Halaman_utama.php">Angkut<span>in.</span></a><div class="top-actions"><a href="Halaman_utama.php">← Halaman utama</a><?php if($role==='pelanggan'): ?><a href="pesanan/saya.php">Pesanan saya</a><?php endif; ?></div></header>
<main class="wrap"><div class="heading"><h1>Profil Saya</h1><p>Atur informasi akun dan pantau aktivitas Angkutin kamu.</p></div>
<?php if($pesan): ?><div class="notice <?= $jenisPesan==='error'?'error':'' ?>"><?=h($pesan)?></div><?php endif; ?>
<div class="layout"><aside class="card side"><div class="userbox"><?php if($foto): ?><img class="avatar" src="<?=h($foto)?>" alt="Foto profil"><?php else: ?><div class="avatar"><?=h($inisial)?></div><?php endif; ?><div><h2><?=h($profil['username'])?></h2><div class="handle">@<?=h($profil['username'])?></div><?php if($profil['bio']): ?><p class="bio"><?=h($profil['bio'])?></p><?php endif; ?></div></div>
<nav class="menu"><button class="active" data-panel="edit"><span class="ico">✦</span>Edit profil</button><?php if($role==='pelanggan'): ?><button data-panel="riwayat"><span class="ico">▤</span>Riwayat pesanan</button><?php endif; ?><button data-panel="password"><span class="ico">♧</span>Ganti password</button></nav></aside>
<section class="card content">
<div class="panel active" id="panel-edit"><h2>Edit profil</h2><p class="sub">Perbarui foto, username, bio, dan email akunmu.</p>
<form method="POST" enctype="multipart/form-data"><input type="hidden" name="csrf_token" value="<?=h($_SESSION['csrf_profil'])?>"><input type="hidden" name="aksi" value="profil">
<div class="photo-row"><?php if($foto): ?><img class="avatar" src="<?=h($foto)?>" alt="Foto profil saat ini"><?php else: ?><div class="avatar"><?=h($inisial)?></div><?php endif; ?><div class="field"><label for="foto_profil">Foto profil</label><input id="foto_profil" type="file" name="foto_profil" accept="image/jpeg,image/png,image/webp"><span class="hint">JPG, PNG, WEBP · maksimal 3 MB</span></div></div>
<div class="formgrid"><div class="field"><label for="username">Username</label><input id="username" name="username" maxlength="50" value="<?=h($profil['username'])?>" required></div><div class="field"><label for="email">Email</label><input id="email" type="email" name="email" maxlength="100" value="<?=h($profil['email'])?>" required></div><div class="field full"><label for="bio">Bio profil</label><textarea id="bio" name="bio" maxlength="160" placeholder="Ceritakan sedikit tentang dirimu..."><?=h($profil['bio'] ?? '')?></textarea><span class="hint">Maksimal 160 karakter.</span></div></div><button class="save" type="submit">Simpan perubahan</button></form></div>
<?php if($role==='pelanggan'): ?><div class="panel" id="panel-riwayat"><h2>Riwayat pesanan</h2><p class="sub">Semua aktivitas pemesanan Angkutin kamu.</p><div class="orders"><?php if(!$riwayat): ?><div class="empty"><b>Belum ada pesanan</b>Pesanan yang kamu buat akan muncul di sini.</div><?php else: foreach($riwayat as $r): $st=$r['status']; ?><article class="order"><div class="orderhead"><strong>Pesanan #<?= (int)$r['id'] ?> · <?=h($r['kendaraan'])?></strong><span class="pill <?=h($st)?>"><?=h($labelStatus[$st] ?? ucfirst($st))?></span></div><p>📍 <?=h($r['alamat_penjemputan'])?><br>⌖ <?=h($r['alamat_tujuan'])?><br>📅 <?=h(date('d M Y', strtotime($r['tanggal_angkut'])))?></p><div class="orderfoot"><span>Rp<?=number_format((float)$r['estimasi_biaya'],0,',','.')?></span><a href="pesanan/invoice.php?id=<?=(int)$r['id']?>">Lihat invoice →</a></div></article><?php endforeach; endif; ?></div></div><?php endif; ?>
<div class="panel" id="panel-password"><h2>Keamanan akun</h2><p class="sub">Gunakan password yang kuat dan jangan bagikan kepada siapa pun.</p><form method="POST"><input type="hidden" name="csrf_token" value="<?=h($_SESSION['csrf_profil'])?>"><input type="hidden" name="aksi" value="password"><div class="formgrid"><div class="field full"><label for="password_lama">Password saat ini</label><input id="password_lama" type="password" name="password_lama" autocomplete="current-password" required></div><div class="field"><label for="password_baru">Password baru</label><input id="password_baru" type="password" name="password_baru" minlength="8" autocomplete="new-password" required></div><div class="field"><label for="konfirmasi_password">Konfirmasi password baru</label><input id="konfirmasi_password" type="password" name="konfirmasi_password" minlength="8" autocomplete="new-password" required></div></div><button class="save" type="submit">Ganti password</button></form><div class="security-note">Password baru minimal 8 karakter. Password disimpan menggunakan password hashing, bukan teks biasa.</div></div>
</section></div></main>
<script>
document.querySelectorAll('.menu button').forEach(btn=>btn.addEventListener('click',()=>{document.querySelectorAll('.menu button').forEach(b=>b.classList.remove('active'));document.querySelectorAll('.panel').forEach(p=>p.classList.remove('active'));btn.classList.add('active');document.getElementById('panel-'+btn.dataset.panel).classList.add('active')}));
</script></body></html>
