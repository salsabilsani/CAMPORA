<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/akses.php';

$pengguna = wajibRole($koneksi, ['admin', 'staff', 'user']);
$id = (int) $pengguna['id_pengguna'];

$stmt = $koneksi->prepare(
    'SELECT nama, email, no_telepon, role, dibuat_pada
     FROM pengguna WHERE id_pengguna = ? AND aktif = 1'
);
$stmt->bind_param('i', $id);
$stmt->execute();
$profil = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$profil) {
    unset($_SESSION['pengguna'], $_SESSION['auth_token']);
    session_regenerate_id(true);
    header('Location: ../auth/login.php');
    exit;
}

function profilText($nilai): string {
    return htmlspecialchars((string) $nilai, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$dashboard = tujuanSetelahLogin($profil['role']);
$roleLabel = match ($profil['role']) {
    'admin' => 'Administrator',
    'staff' => 'Staff',
    default => 'User',
};
$telepon = trim((string) $profil['no_telepon']);
$bergabung = date('d/m/Y', strtotime($profil['dibuat_pada']));
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Profil Saya | CAMPORA</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0; background: #f7eee6; color: #142030;
            font-family: "Plus Jakarta Sans", "Segoe UI", Arial, sans-serif;
            line-height: 1.55;
        }
        a { color: inherit; text-decoration: none; }
        button { font: inherit; cursor: pointer; }
        a:focus-visible, button:focus-visible {
            outline: 3px solid #a93168; outline-offset: 4px;
        }
        .topbar {
            display: flex; align-items: center; justify-content: space-between;
            gap: 16px; flex-wrap: wrap; padding: 16px clamp(20px, 5vw, 64px);
            color: #fff8f3;
            background: linear-gradient(110deg, #142030, #1e3442, #47223e);
        }
        .brand {
            display: flex; align-items: center; gap: 8px;
            font-size: 21px; font-weight: 850; letter-spacing: .035em;
        }
        .brand svg { width: 32px; height: 30px; }
        .actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .actions a, .actions button {
            border: 1px solid #ffffff55; border-radius: 999px;
            padding: 9px 16px; background: transparent; color: #fff8f3;
            font-size: 14px; font-weight: 650;
        }
        .actions a:hover, .actions button:hover { background: #ffffff19; }
        .page { width: min(760px, calc(100% - 32px)); margin: 42px auto; }
        h1 { margin: 0 0 6px; font-size: clamp(28px, 5vw, 38px); }
        .intro { margin: 0 0 24px; color: #655b60; }
        .card {
            overflow: hidden; border-radius: 26px; background: #fff8f1;
            border: 1px solid #e9d8c8; box-shadow: 0 10px 28px #43293d12;
        }
        .card-head {
            display: flex; align-items: center; gap: 20px;
            padding: 28px; color: #fff8f3;
            background: linear-gradient(125deg, #142030, #1e3442, #732553);
        }
        .avatar {
            width: 76px; height: 76px; flex-shrink: 0;
            display: grid; place-items: center; border-radius: 50%;
            color: #142030; background: linear-gradient(145deg, #ffd0df, #ff5c8d);
            box-shadow: inset 0 2px 3px #ffffff70, 0 5px 12px #00000025;
        }
        .avatar svg { width: 38px; height: 38px; }
        .card-head h2 { margin: 0 0 7px; overflow-wrap: anywhere; }
        .role { display: inline-block; padding: 4px 12px; border-radius: 999px;
            background: #ffffff20; font-size: 13px; font-weight: 700; }
        .data { display: grid; gap: 0; margin: 0; padding: 12px 28px 24px; }
        .field { padding: 16px 0; border-bottom: 1px solid #e9d8c8; }
        .field:last-child { border-bottom: 0; }
        dt { font-size: 13px; color: #655b60; margin-bottom: 4px; }
        dd { margin: 0; font-weight: 650; overflow-wrap: anywhere; }
        .back {
            display: inline-flex; margin-top: 24px; padding: 12px 20px;
            border-radius: 999px; font-weight: 750;
            background: linear-gradient(145deg, #ff9bb8, #ff5c8d);
            box-shadow: 0 5px 14px #73255320;
        }
        @media (max-width: 520px) {
            .card-head { padding: 22px; gap: 14px; }
            .data { padding-inline: 22px; }
            .avatar { width: 60px; height: 60px; }
        }
    </style>
</head>
<body>
    <header class="topbar">
        <a class="brand" href="../index.php">
            <svg viewBox="0 0 36 32" aria-hidden="true">
                <path fill="#ff739d" d="M1 27 14 5l8 14-5 3-3-6-7 12z"/>
                <path fill="#ffd1df" d="m18 23 7-14 11 19h-7l-4-8-4 7z"/>
            </svg>
            CAMPORA
        </a>
        <nav class="actions" aria-label="Navigasi profil">
            <a href="../index.php">Beranda</a>
            <a href="<?= profilText($dashboard) ?>">Dashboard</a>
            <form action="../auth/logout.php" method="post">
                <input type="hidden" name="token"
                       value="<?= profilText($_SESSION['auth_token'] ?? '') ?>">
                <button type="submit">Keluar</button>
            </form>
        </nav>
    </header>

    <main class="page">
        <h1>Profil Saya</h1>
        <p class="intro">Informasi akun CAMPORA milikmu.</p>
        <section class="card" aria-label="Informasi profil">
            <div class="card-head">
                <div class="avatar">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"
                         stroke-width="1.7" stroke-linecap="round" aria-hidden="true">
                        <circle cx="12" cy="8" r="4"/>
                        <path d="M4 21v-2a8 8 0 0 1 16 0v2"/>
                    </svg>
                </div>
                <div>
                    <h2><?= profilText($profil['nama']) ?></h2>
                    <span class="role"><?= profilText($roleLabel) ?></span>
                </div>
            </div>
            <dl class="data">
                <div class="field"><dt>Nama lengkap</dt><dd><?= profilText($profil['nama']) ?></dd></div>
                <div class="field"><dt>Email</dt><dd><?= profilText($profil['email']) ?></dd></div>
                <div class="field"><dt>Nomor telepon</dt><dd><?= profilText($telepon !== '' ? $telepon : 'Belum diisi') ?></dd></div>
                <div class="field"><dt>Role akun</dt><dd><?= profilText($roleLabel) ?></dd></div>
                <div class="field"><dt>Bergabung sejak</dt><dd><?= profilText($bergabung) ?></dd></div>
            </dl>
        </section>
        <a class="back" href="<?= profilText($dashboard) ?>">← Kembali ke Dashboard</a>
    </main>
</body>
</html>
