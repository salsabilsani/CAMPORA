<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/akses.php';

$user = wajibRole($koneksi, ['user']);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function udEscape($nilai): string
{
    return htmlspecialchars(
        (string) $nilai,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function udRupiah($nilai): string
{
    return 'Rp' . number_format(
        (float) $nilai,
        0,
        ',',
        '.'
    );
}

function udTanggal(?string $tanggal): string
{
    if (!$tanggal) {
        return '—';
    }

    $waktu = strtotime($tanggal);

    return $waktu ? date('d/m/Y', $waktu) : '—';
}

function udStatus(string $status): array
{
    $daftar = [
        'menunggu_persetujuan' => [
            'Menunggu persetujuan',
            'waiting'
        ],
        'confirmed' => [
            'Disetujui',
            'confirmed'
        ],
        'ditolak_admin' => [
            'Ditolak',
            'rejected'
        ],
        'cancelled' => [
            'Dibatalkan',
            'cancelled'
        ],
        'diambil' => [
            'Sedang disewa',
            'active'
        ],
        'pengembalian' => [
            'Proses pengembalian',
            'active'
        ],
        'selesai' => [
            'Selesai',
            'done'
        ],
    ];

    return $daftar[$status] ?? [
        'Status tidak diketahui',
        'waiting'
    ];
}

$idPengguna = (int) $user['id_pengguna'];

// Ringkasan reservasi user.
$stmt = $koneksi->prepare(
    "SELECT
        COUNT(*) AS total,
        SUM(status_reservasi = 'menunggu_persetujuan') AS menunggu,
        SUM(status_reservasi IN (
            'confirmed',
            'diambil',
            'pengembalian'
        )) AS aktif,
        SUM(status_reservasi = 'selesai') AS selesai
     FROM reservasi
     WHERE id_pengguna = ?"
);

$stmt->bind_param('i', $idPengguna);
$stmt->execute();

$ringkasan = $stmt->get_result()->fetch_assoc();
$stmt->close();

// Ambil lima reservasi terbaru.
$stmt = $koneksi->prepare(
    "SELECT
        id_reservasi,
        kode_booking,
        tanggal_mulai,
        tanggal_akhir,
        total_sewa,
        status_reservasi
     FROM reservasi
     WHERE id_pengguna = ?
     ORDER BY dibuat_pada DESC
     LIMIT 5"
);

$stmt->bind_param('i', $idPengguna);
$stmt->execute();

$reservasiTerbaru = $stmt->get_result()->fetch_all(
    MYSQLI_ASSOC
);

$stmt->close();

$totalReservasi = (int) ($ringkasan['total'] ?? 0);
$totalMenunggu = (int) ($ringkasan['menunggu'] ?? 0);
$totalAktif = (int) ($ringkasan['aktif'] ?? 0);
$totalSelesai = (int) ($ringkasan['selesai'] ?? 0);

$namaUser = trim((string) ($user['nama'] ?? 'Pengguna'));

$inisial = strtoupper(
    mb_substr($namaUser, 0, 1, 'UTF-8')
);
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#142030">

    <title>Dashboard User | CAMPORA</title>

    <style>
        :root {
            --ink: #142030;
            --sea: #1e3442;
            --plum: #732553;
            --pink: #ff5c8d;
            --tan: #e9d8c8;
            --blue: #85a3b2;
            --paper: #f7eee6;
            --card: #fff8f1;
            --muted: #756a70;
            --border: #e7d8cc;
            --shadow: 0 12px 32px #1420300d;

            font-family:
                "Plus Jakarta Sans",
                "Segoe UI",
                Arial,
                sans-serif;

            color: var(--ink);
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            background: var(--paper);
        }

        a {
            color: inherit;
            text-decoration: none;
        }

        button {
            font: inherit;
        }

        .topbar {
            position: sticky;
            top: 0;
            z-index: 10;

            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;

            padding: 15px clamp(16px, 4vw, 54px);

            color: #fff8f3;
            background: linear-gradient(
                110deg,
                #142030,
                #1e3442,
                #47223e
            );

            box-shadow: 0 5px 18px #14203022;
        }

        .brand {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            color: #fff8f3;
            font-size: 20px;
            font-weight: 900;
            letter-spacing: .04em;
            text-decoration: none;
        }

        .brand svg {
            display: block;
            width: 36px;
            height: 32px;
            flex-shrink: 0;
        }

        .brand-mark {
            display: grid;
            place-items: center;

            width: 36px;
            height: 36px;
            border-radius: 12px;

            color: white;
            background: #732553;

            font-size: 19px;
        }

        .topbar-right {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .user-name {
            color: #fff8f3;
            font-size: 14px;
            font-weight: 650;
        }

        .avatar {
            display: grid;
            place-items: center;

            width: 40px;
            height: 40px;
            border-radius: 50%;

            color: white;
            background: #732553;
            font-weight: 800;
        }

        .page {
            width: min(1180px, calc(100% - 36px));
            margin: 34px auto 60px;
        }

        .welcome {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 24px;
            padding: clamp(26px, 4vw, 44px);
            border-radius: 28px;
            color: white;
            background:
                radial-gradient(
                    circle at 90% 15%,
                    #ff5c8d55,
                    transparent 35%
                ),
                linear-gradient(135deg, var(--ink), var(--sea));
            box-shadow: var(--shadow);
        }

        .welcome h1 {
            margin: 0;
            font-size: clamp(28px, 4vw, 42px);
            line-height: 1.15;
            letter-spacing: -.04em;
        }

        .welcome p {
            max-width: 560px;
            margin: 12px 0 0;
            color: #e6e5e8;
            font-size: 15px;
            line-height: 1.7;
        }

        .welcome-action {
            flex-shrink: 0;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 48px;
            padding: 0 22px;
            border-radius: 999px;
            color: var(--ink);
            background: var(--pink);
            font-weight: 800;
            transition: transform .2s ease;
        }

        .welcome-action:hover {
            transform: translateY(-2px);
        }

        .section-heading {
            display: flex;
            align-items: end;
            justify-content: space-between;
            gap: 16px;
            margin: 34px 0 18px;
        }

        .section-heading h2 {
            margin: 0;
            font-size: 22px;
            letter-spacing: -.03em;
        }

        .section-heading p {
            margin: 7px 0 0;
            color: var(--muted);
            font-size: 14px;
        }

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 16px;
        }

        .summary-card {
            min-width: 0;
            padding: 22px;
            border: 1px solid var(--border);
            border-radius: 20px;
            background: var(--card);
            box-shadow: var(--shadow);
        }

        .summary-label {
            color: var(--muted);
            font-size: 13px;
            font-weight: 700;
        }

        .summary-number {
            display: block;
            margin-top: 12px;
            font-size: 34px;
            font-weight: 900;
            letter-spacing: -.04em;
        }

        .summary-note {
            display: block;
            margin-top: 5px;
            color: var(--muted);
            font-size: 12px;
        }

        .quick-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 16px;
        }

        .quick-card {
            display: flex;
            align-items: center;
            gap: 16px;
            min-height: 112px;
            padding: 20px;
            border: 1px solid var(--border);
            border-radius: 20px;
            background: var(--card);
            box-shadow: var(--shadow);
            transition:
                transform .2s ease,
                border-color .2s ease;
        }

        .quick-card:hover {
            transform: translateY(-3px);
            border-color: var(--blue);
        }

        .quick-icon {
            display: grid;
            place-items: center;
            flex-shrink: 0;
            width: 48px;
            height: 48px;
            border-radius: 15px;
            color: var(--plum);
            background: #f0dce7;
            font-size: 22px;
        }

        .quick-card h3 {
            margin: 0;
            font-size: 15px;
        }

        .quick-card p {
            margin: 7px 0 0;
            color: var(--muted);
            font-size: 13px;
            line-height: 1.5;
        }

        .table-card {
            overflow: hidden;
            border: 1px solid var(--border);
            border-radius: 22px;
            background: var(--card);
            box-shadow: var(--shadow);
        }

        .table-scroll {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 720px;
        }

        th,
        td {
            padding: 17px 20px;
            text-align: left;
            border-bottom: 1px solid var(--border);
            font-size: 13px;
        }

        th {
            color: var(--muted);
            background: #f8eee5;
            font-size: 12px;
            font-weight: 800;
        }

        tbody tr:last-child td {
            border-bottom: 0;
        }

        .booking-code {
            color: var(--plum);
            font-weight: 850;
        }

        .status {
            display: inline-flex;
            align-items: center;
            padding: 7px 11px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 800;
            white-space: nowrap;
        }

        .status.waiting {
            color: #80541c;
            background: #f8e8c9;
        }

        .status.confirmed {
            color: #245c4c;
            background: #dcefe5;
        }

        .status.active {
            color: #315a78;
            background: #e0edf7;
        }

        .status.rejected,
        .status.cancelled {
            color: #873c4e;
            background: #f8dfe5;
        }

        .status.done {
            color: #5c4b72;
            background: #e9e0f2;
        }

        .empty-state {
            padding: 44px 20px;
            text-align: center;
        }

        .empty-state h3 {
            margin: 0;
            font-size: 18px;
        }

        .empty-state p {
            margin: 10px 0 20px;
            color: var(--muted);
            font-size: 14px;
        }

        .empty-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 42px;
            padding: 0 18px;
            border-radius: 999px;
            color: white;
            background: var(--plum);
            font-size: 13px;
            font-weight: 800;
        }

        .table-footer {
            display: flex;
            justify-content: flex-end;
            padding: 16px 20px;
            border-top: 1px solid var(--border);
        }

        .table-footer a {
            color: var(--plum);
            font-size: 13px;
            font-weight: 800;
        }

        .footer {
            padding: 24px;
            color: var(--muted);
            text-align: center;
            font-size: 12px;
        }

        @media (max-width: 850px) {
            .summary-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .quick-grid {
                grid-template-columns: 1fr;
            }

            .welcome {
                align-items: flex-start;
                flex-direction: column;
            }
        }

        @media (max-width: 520px) {
            .topbar {
                padding: 13px 16px;
            }

            .brand {
                font-size: 17px;
            }

            .user-name {
                display: none;
            }

            .page {
                width: calc(100% - 28px);
                margin-top: 20px;
            }

            .welcome {
                padding: 25px 22px;
                border-radius: 22px;
            }

            .welcome-action {
                width: 100%;
            }

            .summary-card {
                padding: 17px;
                border-radius: 17px;
            }

            .summary-number {
                font-size: 29px;
            }

            .section-heading h2 {
                font-size: 19px;
            }
        }
    </style>
</head>

<body>

<header class="topbar">
    <a class="brand" href="../index.php" aria-label="CAMPORA, beranda">
        <svg viewBox="0 0 36 32" aria-hidden="true">
            <path fill="#ff739d" d="M1 27 14 5l8 14-5 3-3-6-7 12z"/>
            <path fill="#ffd1df" d="m18 23 7-14 11 19h-7l-4-8-4 7z"/>
        </svg>
        CAMPORA
    </a>

    <div class="topbar-right">
        <span class="user-name">
            <?= udEscape($namaUser) ?>
        </span>

        <span class="avatar" aria-label="Inisial pengguna">
            <?= udEscape($inisial) ?>
        </span>
    </div>
</header>

<main class="page">

    <section class="welcome">
        <div>
            <h1>
                Halo, <?= udEscape($namaUser) ?>!
            </h1>

            <p>
                Selamat datang di CAMPORA.
                Temukan perlengkapan camping yang kamu butuhkan,
                buat reservasi, dan pantau penyewaanmu di sini.
            </p>
        </div>

        <a class="welcome-action" href="../index.php#katalog">
            Jelajahi Katalog →
        </a>
    </section>

    <section aria-labelledby="summary-title">
        <div class="section-heading">
            <div>
                <h2 id="summary-title">Ringkasan Reservasi</h2>
                <p>Ringkasan aktivitas penyewaan akunmu.</p>
            </div>
        </div>

        <div class="summary-grid">

            <article class="summary-card">
                <span class="summary-label">Total Reservasi</span>
                <strong class="summary-number">
                    <?= $totalReservasi ?>
                </strong>
                <span class="summary-note">Semua reservasi</span>
            </article>

            <article class="summary-card">
                <span class="summary-label">Menunggu Persetujuan</span>
                <strong class="summary-number">
                    <?= $totalMenunggu ?>
                </strong>
                <span class="summary-note">Menunggu konfirmasi</span>
            </article>

            <article class="summary-card">
                <span class="summary-label">Reservasi Aktif</span>
                <strong class="summary-number">
                    <?= $totalAktif ?>
                </strong>
                <span class="summary-note">
                    Disetujui atau sedang disewa
                </span>
            </article>

            <article class="summary-card">
                <span class="summary-label">Reservasi Selesai</span>
                <strong class="summary-number">
                    <?= $totalSelesai ?>
                </strong>
                <span class="summary-note">Penyewaan yang selesai</span>
            </article>

        </div>
    </section>

    <section aria-labelledby="quick-title">
        <div class="section-heading">
            <div>
                <h2 id="quick-title">Menu Pengguna</h2>
                <p>Akses menu CAMPORA dengan cepat.</p>
            </div>
        </div>

        <div class="quick-grid">

            <a class="quick-card" href="../index.php#katalog">
                <span class="quick-icon" aria-hidden="true">⌕</span>
                <div>
                    <h3>Katalog Alat & Paket</h3>
                    <p>Lihat perlengkapan dan paket camping.</p>
                </div>
            </a>

            <a class="quick-card" href="reservasi/index.php">
                <span class="quick-icon" aria-hidden="true">▤</span>
                <div>
                    <h3>Reservasi Saya</h3>
                    <p>Pantau status reservasi yang kamu buat.</p>
                </div>
            </a>

            <a class="quick-card" href="riwayat/index.php">
                <span class="quick-icon" aria-hidden="true">◷</span>
                <div>
                    <h3>Riwayat Penyewaan</h3>
                    <p>Lihat daftar penyewaan sebelumnya.</p>
                </div>
            </a>

        </div>
    </section>

    <section aria-labelledby="recent-title">
        <div class="section-heading">
            <div>
                <h2 id="recent-title">Reservasi Terbaru</h2>
                <p>Lima reservasi terakhir dari akunmu.</p>
            </div>
        </div>

        <div class="table-card">

            <?php if (empty($reservasiTerbaru)): ?>

                <div class="empty-state">
                    <h3>Belum ada reservasi</h3>
                    <p>
                        Kamu belum membuat reservasi.
                        Yuk, cari perlengkapan camping yang kamu butuhkan.
                    </p>
                    <a class="empty-button" href="../index.php#katalog">
                        Lihat Katalog
                    </a>
                </div>

            <?php else: ?>

                <div class="table-scroll">
                    <table>
                        <thead>
                            <tr>
                                <th>Kode Booking</th>
                                <th>Tanggal Sewa</th>
                                <th>Total</th>
                                <th>Status</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($reservasiTerbaru as $item): ?>
                                <?php
                                [$labelStatus, $kelasStatus] =
                                    udStatus($item['status_reservasi']);
                                ?>

                                <tr>
                                    <td>
                                        <span class="booking-code">
                                            <?= udEscape($item['kode_booking']) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?= udTanggal($item['tanggal_mulai']) ?>
                                        –
                                        <?= udTanggal($item['tanggal_akhir']) ?>
                                    </td>

                                    <td>
                                        <?= udRupiah($item['total_sewa']) ?>
                                    </td>

                                    <td>
                                        <span class="status <?= udEscape($kelasStatus) ?>">
                                            <?= udEscape($labelStatus) ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="table-footer">
                    <a href="reservasi/index.php">
                        Lihat semua reservasi →
                    </a>
                </div>

            <?php endif; ?>

        </div>
    </section>

</main>

<?php
require_once $root . '/includes/user/footer.php';
?>