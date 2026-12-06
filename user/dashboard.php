<?php
declare(strict_types=1);

$root = dirname(__DIR__);

require_once $root . '/includes/akses.php';
require_once $root . '/includes/user/keranjang.php';

$user = wajibRole($koneksi, ['user']);
$idPengguna = (int) $user['id_pengguna'];

date_default_timezone_set('Asia/Jakarta');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// ==================================================
// FUNGSI PENDUKUNG
// ==================================================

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

function udTanggal($tanggal): string
{
    return $tanggal
        ? date('d/m/Y', strtotime($tanggal))
        : '—';
}

// ==================================================
// STATUS RESERVASI
// ==================================================

function udStatus(array $item): array
{
    if ((int) ($item['kedaluwarsa'] ?? 0) === 1) {
        return ['Pembayaran kedaluwarsa', 'danger'];
    }

    if ($item['status_refund'] === 'berhasil') {
        return ['Refund berhasil', 'success'];
    }

    if ($item['status_refund'] === 'diproses') {
        return ['Menunggu refund', 'waiting'];
    }

    if ($item['status_refund'] === 'ditolak') {
        return ['Refund ditolak', 'danger'];
    }

    if (
        $item['status_pengajuan'] === 'pending'
        && in_array(
            $item['status_reservasi'],
            ['menunggu_persetujuan', 'confirmed'],
            true
        )
    ) {
        return ['Pembatalan diajukan', 'waiting'];
    }

    if (
        $item['status_reservasi'] === 'menunggu_persetujuan'
        && (int) $item['dibayar'] === 0
        && (int) $item['menunggu_bayar'] === 1
    ) {
        return ['Belum dibayar', 'waiting'];
    }

    if (
        $item['status_reservasi'] === 'menunggu_persetujuan'
        && (int) $item['dibayar'] === 0
    ) {
        return ['Pembayaran belum tersedia', 'waiting'];
    }

    return match ($item['status_reservasi']) {

        'menunggu_persetujuan' => [
            'Menunggu persetujuan', 'waiting'
        ],

        'confirmed' => [
            'Menunggu pengambilan', 'active'
        ],

        'diambil' => [
            'Sedang disewa', 'active'
        ],

        'pengembalian' => [
            'Proses pengembalian', 'active'
        ],

        'selesai' => [
            'Selesai', 'success'
        ],

        'ditolak_admin' => [
            'Ditolak admin', 'danger'
        ],

        'cancelled' => [
            'Dibatalkan', 'danger'
        ],

        default => [
            'Status tidak diketahui', 'waiting'
        ],
    };
}

// ==================================================
// DATA DASHBOARD
// ==================================================

$jumlahKeranjang = 0;
$belumBayar = 0;
$reservasiAktif = 0;
$menungguRefund = 0;

$reservasiTerbaru = [];

$error = '';

try {

    // Jumlah barang dalam keranjang.

    $jumlahKeranjang = keranjangJumlah(
        $koneksi,
        $idPengguna
    );

    // ==============================================
    // AMBIL DATA RESERVASI
    // ==============================================

    $stmt = $koneksi->prepare("
        SELECT
            r.id_reservasi,
            r.kode_booking,
            r.status_reservasi,
            r.tanggal_mulai,
            r.tanggal_akhir,
            r.batas_kembali,
            r.total_sewa,
            r.dibuat_pada,

            EXISTS (
                SELECT 1
                FROM pembayaran p
                WHERE p.id_reservasi = r.id_reservasi
                AND p.status_pembayaran = 'berhasil'
            ) AS dibayar,

            EXISTS (
                SELECT 1
                FROM pembayaran p
                WHERE p.id_reservasi = r.id_reservasi
                AND p.status_pembayaran = 'menunggu'
            ) AS menunggu_bayar,

            EXISTS (
                SELECT 1
                FROM pembayaran p
                WHERE p.id_reservasi = r.id_reservasi
                AND p.status_pembayaran = 'kedaluwarsa'
            ) AS kedaluwarsa,

            (
                SELECT f.status_refund
                FROM refund f

                JOIN pembayaran p
                    ON p.id_pembayaran = f.id_pembayaran

                WHERE p.id_reservasi = r.id_reservasi

                ORDER BY f.id_refund DESC

                LIMIT 1
            ) AS status_refund,

            (
                SELECT pc.status_pengajuan

                FROM pengajuan_pembatalan pc

                WHERE pc.id_reservasi = r.id_reservasi

                ORDER BY pc.id_pengajuan DESC

                LIMIT 1
            ) AS status_pengajuan

        FROM reservasi r

        WHERE r.id_pengguna = ?

        ORDER BY
            r.dibuat_pada DESC,
            r.id_reservasi DESC
    ");

    $stmt->bind_param('i', $idPengguna);

    $stmt->execute();

    $reservasi = $stmt->get_result()
        ->fetch_all(MYSQLI_ASSOC);

    $stmt->close();

    // ==============================================
    // HITUNG RINGKASAN RESERVASI
    // ==============================================

    foreach ($reservasi as $item) {

        $status = $item['status_reservasi'];

        $dibayar =
            (int) $item['dibayar'] === 1;

        $kedaluwarsa =
            (int) $item['kedaluwarsa'] === 1;

        // Pembayaran kedaluwarsa tidak masuk
        // hitungan reservasi aktif atau belum dibayar.

        if ($kedaluwarsa) {
            continue;
        }

        // Menunggu refund.

        if ($item['status_refund'] === 'diproses') {

            $menungguRefund++;

            continue;
        }

        // Reservasi belum dibayar.

        if (
            $status === 'menunggu_persetujuan'
            && !$dibayar
            && (int) $item['menunggu_bayar'] === 1
        ) {

            $belumBayar++;

            continue;
        }

        // Reservasi aktif.

        if (
            (
                $status === 'menunggu_persetujuan'
                && $dibayar
            )
            || in_array(
                $status,
                [
                    'confirmed',
                    'diambil',
                    'pengembalian'
                ],
                true
            )
        ) {

            $reservasiAktif++;
        }
    }

    // Maksimal tiga reservasi terbaru.

    $reservasiTerbaru = array_slice(
        $reservasi,
        0,
        3
    );

} catch (Throwable $e) {

    error_log(
        'CAMPORA Dashboard User: '
        . $e->getMessage()
    );

    $error =
        'Data dashboard gagal dimuat. '
        . 'Silakan muat ulang halaman.';
}

// ==================================================
// KARTU DASHBOARD
// ==================================================

$kartu = [

    [
        'judul' => 'Keranjang',
        'jumlah' => $jumlahKeranjang,
        'ikon' => 'shopping-cart',
        'link' => 'keranjang/index.php'
    ],

    [
        'judul' => 'Belum Dibayar',
        'jumlah' => $belumBayar,
        'ikon' => 'wallet',
        'link' =>
            'reservasi/index.php?status=menunggu_pembayaran'
    ],

    [
        'judul' => 'Reservasi Aktif',
        'jumlah' => $reservasiAktif,
        'ikon' => 'tent',
        'link' =>
            'reservasi/index.php?status=aktif'
    ],

    [
        'judul' => 'Menunggu Refund',
        'jumlah' => $menungguRefund,
        'ikon' => 'banknote',
        'link' =>
            'reservasi/index.php?status=refund_pending'
    ],

];

?>

<!DOCTYPE html>
<html lang="id">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1">

    <title>Dashboard User | CAMPORA</title>

    <style>

        :root {

            --ink: #142030;
            --plum: #732553;
            --pink: #ff5c8d;
            --paper: #f7eee6;
            --card: #fff8f1;
            --muted: #655b60;
            --border: #e7d8cc;
        }

        * {
            box-sizing: border-box;
        }

        body {

            margin: 0;

            min-height: 100vh;

            display: flex;

            flex-direction: column;

            background: var(--paper);

            color: var(--ink);

            font-family:
                "Plus Jakarta Sans",
                "Segoe UI",
                Arial,
                sans-serif;

            line-height: 1.5;
        }

        h1, h2, h3, p {
            margin: 0;
        }

        a {

            color: inherit;

            text-decoration: none;
        }

        button {

            font: inherit;

            cursor: pointer;
        }

        :focus-visible {

            outline: 3px solid var(--pink);

            outline-offset: 3px;
        }

        /* ==========================================
           NAVBAR
        ========================================== */

        .topbar {

            display: flex;

            align-items: center;

            justify-content: space-between;

            flex-wrap: wrap;

            gap: 15px;

            padding: 18px clamp(20px, 4vw, 55px);

            color: #fff8f3;

            background: linear-gradient(
                110deg,
                #142030,
                #1e3442,
                #47223e
            );
        }

        .brand {

            display: flex;

            align-items: center;

            gap: 10px;

            font-size: 22px;

            font-weight: 900;

            letter-spacing: 1px;
        }

        .brand svg {

            width: 32px;

            height: 30px;
        }

        .nav-right {

            display: flex;

            align-items: center;

            flex-wrap: wrap;

            gap: 20px;

            font-size: 14px;

            font-weight: 600;
        }

        .nav-right form {
            margin: 0;
        }

        .nav-cart {

            position: relative;

            display: inline-flex;

            align-items: center;
        }

        .cart-count {

            position: absolute;

            top: -9px;

            right: -10px;

            min-width: 18px;

            height: 18px;

            padding: 0 4px;

            border-radius: 999px;

            background: var(--pink);

            color: var(--ink);

            font-size: 10px;

            font-weight: 800;

            text-align: center;

            line-height: 18px;
        }

        /* PROFIL */

        .profile {

            position: relative;
        }

        .profile summary {

            display: flex;

            align-items: center;

            gap: 8px;

            cursor: pointer;

            list-style: none;
        }

        .profile summary::-webkit-details-marker {

            display: none;
        }

        .profile-menu {

            position: absolute;

            top: calc(100% + 15px);

            right: 0;

            z-index: 30;

            width: 200px;

            padding: 8px;

            border-radius: 15px;

            border: 1px solid #ffffff30;

            background: #243244;

            box-shadow: 0 10px 25px #14203044;
        }

        .profile-menu a {

            display: block;

            padding: 11px;

            border-radius: 9px;
        }

        .profile-menu a:hover {

            background: #ffffff20;
        }

        .logout-btn {

            padding: 9px 17px;

            border: 1px solid #ffffff55;

            border-radius: 999px;

            color: #fff8f3;

            background: transparent;

            font-weight: 700;
        }

        .logout-btn:hover {

            background: #ffffff20;
        }

        /* ==========================================
           HALAMAN DASHBOARD
        ========================================== */

        .dashboard {

            flex: 1;

            width: min(
                1180px,
                calc(100% - 40px)
            );

            margin: 32px auto 45px;
        }

        /* ==========================================
           WELCOME BANNER
        ========================================== */

        .welcome {

            display: flex;

            align-items: center;

            justify-content: space-between;

            flex-wrap: wrap;

            gap: 20px;

            padding: clamp(25px, 4vw, 40px);

            margin-bottom: 25px;

            border-radius: 25px;

            color: #fff8f3;

            background: linear-gradient(
                115deg,
                #142030,
                #1e3442,
                #572644
            );

            box-shadow: 0 10px 25px #14203020;
        }

        .welcome h1 {

            font-size: clamp(27px, 4vw, 39px);

            letter-spacing: -.035em;
        }

        .welcome p {

            margin-top: 8px;

            color: #f0e6e9;
        }

        /* ==========================================
           TOMBOL
        ========================================== */

        .btn {

            display: inline-flex;

            align-items: center;

            justify-content: center;

            gap: 8px;

            padding: 11px 19px;

            border: 1px solid transparent;

            border-radius: 999px;

            font-size: 14px;

            font-weight: 750;

            transition: transform .18s ease;
        }

        .btn:hover {

            transform: translateY(-2px);
        }

        .btn-pink {

            color: var(--ink);

            background: linear-gradient(
                145deg,
                #ff9bb8,
                #ff5c8d
            );

            box-shadow:
                inset 0 2px 2px #ffc4d6,
                0 4px 12px #32102322;
        }

        .btn-outline {

            border-color: #dfcfc2;

            background: var(--card);
        }

        /* ==========================================
           EMPAT KARTU UTAMA
        ========================================== */

        .summary-grid {

            display: grid;

            grid-template-columns:
                repeat(4, minmax(0, 1fr));

            gap: 15px;

            margin-bottom: 32px;
        }

        .summary-card {

            display: flex;

            flex-direction: column;

            gap: 9px;

            min-width: 0;

            padding: 20px;

            border: 1px solid var(--border);

            border-radius: 20px;

            background: var(--card);

            box-shadow:
                inset 1px 2px 2px #ffffffde,
                0 5px 15px #43293d0d;

            transition:
                transform .18s ease,
                box-shadow .18s ease;
        }

        .summary-card:hover {

            transform: translateY(-4px);

            box-shadow: 0 10px 22px #43293d20;
        }

        .summary-icon {

            display: grid;

            place-items: center;

            width: 42px;

            height: 42px;

            border-radius: 13px;

            color: var(--plum);

            background: linear-gradient(
                145deg,
                #ffe5ed,
                #f3c8d7
            );
        }

        .summary-icon svg {

            width: 23px;

            height: 23px;
        }

        .summary-card strong {

            font-size: 32px;

            line-height: 1.2;
        }

        .summary-card h3 {

            font-size: 14px;
        }

        .card-bottom {

            display: flex;

            justify-content: space-between;

            align-items: center;

            margin-top: auto;

            color: var(--muted);

            font-size: 12px;
        }

        .card-bottom span:last-child {

            color: var(--plum);

            font-size: 18px;
        }

        /* ==========================================
           RESERVASI TERBARU
        ========================================== */

        .section-heading {

            display: flex;

            align-items: center;

            justify-content: space-between;

            flex-wrap: wrap;

            gap: 12px;

            margin-bottom: 15px;
        }

        .section-heading h2 {

            font-size: 25px;

            letter-spacing: -.035em;
        }

        .section-link {

            color: var(--plum);

            font-size: 14px;

            font-weight: 700;
        }

        .section-link:hover {

            text-decoration: underline;
        }

        .reservation-list {

            border: 1px solid var(--border);

            border-radius: 22px;

            background: var(--card);

            overflow: hidden;
        }

        .reservation-item {

            padding: 22px;

            border-bottom: 1px solid var(--border);
        }

        .reservation-item:last-child {

            border-bottom: 0;
        }

        .reservation-top {

            display: flex;

            justify-content: space-between;

            align-items: center;

            flex-wrap: wrap;

            gap: 10px;

            margin-bottom: 17px;
        }

        .booking-code {

            color: var(--plum);

            font-weight: 800;

            overflow-wrap: anywhere;
        }

        .reservation-info {

            display: grid;

            grid-template-columns:
                repeat(3, minmax(0, 1fr)) auto;

            align-items: center;

            gap: 15px;
        }

        .reservation-info small {

            display: block;

            margin-bottom: 5px;

            color: var(--muted);

            font-size: 12px;
        }

        .reservation-info strong {

            font-size: 14px;
        }

        /* ==========================================
           STATUS RESERVASI
        ========================================== */

        .status {

            display: inline-block;

            padding: 6px 11px;

            border-radius: 999px;

            font-size: 11px;

            font-weight: 750;
        }

        .status.waiting {

            color: #80501b;

            background: #f7ead0;
        }

        .status.success {

            color: #215a47;

            background: #e0efe7;
        }

        .status.active {

            color: #31586f;

            background: #dfebf2;
        }

        .status.danger {

            color: #a82240;

            background: #f9e0e5;
        }

        /* RESERVASI KOSONG */

        .empty-state {

            padding: 45px 20px;

            text-align: center;
        }

        .empty-state p {

            color: var(--muted);

            margin: 10px 0 20px;
        }

        /* ==========================================
           MENU CEPAT
        ========================================== */

        .quick-links {

            display: flex;

            align-items: center;

            justify-content: center;

            flex-wrap: wrap;

            gap: 25px;

            margin-top: 28px;
        }

        .quick-links a {

            display: flex;

            align-items: center;

            gap: 7px;

            color: var(--plum);

            font-size: 14px;

            font-weight: 650;
        }

        .quick-links a:hover {

            text-decoration: underline;
        }

        .quick-links svg,
        .nav-right svg {

            width: 20px;

            height: 20px;
        }

        /* NOTIFIKASI ERROR */

        .error {

            padding: 15px 20px;

            margin-bottom: 22px;

            border-radius: 12px;

            color: #a1324d;

            background: #ffe3e7;
        }

        /* ==========================================
           RESPONSIVE
        ========================================== */

        @media (max-width: 850px) {

            .summary-grid {

                grid-template-columns:
                    repeat(2, minmax(0, 1fr));
            }

            .reservation-info {

                grid-template-columns:
                    repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 550px) {

            .dashboard {

                width: calc(100% - 24px);

                margin-top: 20px;
            }

            .nav-right {

                gap: 12px;
            }

            .nav-home,
            .username {

                display: none;
            }

            .summary-grid {

                gap: 10px;
            }

            .summary-card {

                padding: 15px;
            }

            .reservation-item {

                padding: 16px;
            }

            .welcome .btn {

                width: 100%;
            }

            .quick-links {

                gap: 15px;
            }

            .reservation-info .btn {

                font-size: 12px;

                padding: 9px 12px;
            }
        }

        @media (prefers-reduced-motion: reduce) {

            .btn,
            .summary-card {

                transition: none;
            }
        }

    </style>

</head>

<body>

<!-- ==================================================
     NAVBAR
================================================== -->

<header class="topbar">

    <a class="brand" href="../index.php">

        <svg
            viewBox="0 0 36 32"
            aria-hidden="true"
        >

            <path
                fill="#ff739d"
                d="M1 27 14 5l8 14-5 3-3-6-7 12z"
            />

            <path
                fill="#ffd1df"
                d="m18 23 7-14 11 19h-7l-4-8-4 7z"
            />

        </svg>

        CAMPORA

    </a>

    <div class="nav-right">

        <a
            class="nav-home"
            href="../index.php"
        >

            Beranda

        </a>

        <!-- KERANJANG -->

        <a
            class="nav-cart"
            href="keranjang/index.php"
            aria-label="Keranjang Saya"
        >

            <i data-lucide="shopping-cart"></i>

            <?php if ($error === ''): ?>

                <span class="cart-count">

                    <?= $jumlahKeranjang > 99
                        ? '99+'
                        : $jumlahKeranjang ?>

                </span>

            <?php endif; ?>

        </a>

        <!-- DROPDOWN PROFIL -->

        <details class="profile" id="profile">

            <summary>

                <i data-lucide="circle-user-round"></i>

                <span class="username">

                    <?= udEscape($user['nama']) ?>

                </span>

                <i data-lucide="chevron-down"></i>

            </summary>

            <div class="profile-menu">

                <a href="dashboard.php">

                    Dashboard

                </a>

                <a href="../akun/profil.php">

                    Lihat Profil Saya

                </a>

            </div>

        </details>

        <!-- LOGOUT -->

        <form
            action="../auth/logout.php"
            method="POST"
        >

            <input
                type="hidden"
                name="token"
                value="<?= udEscape(
                    $_SESSION['auth_token'] ?? ''
                ) ?>"
            >

            <button
                class="logout-btn"
                type="submit"
            >

                Keluar

            </button>

        </form>

    </div>

</header>

<!-- ==================================================
     KONTEN DASHBOARD
================================================== -->

<main class="dashboard">

    <!-- WELCOME BANNER -->

    <section class="welcome">

        <div>

            <h1>

                Halo, <?= udEscape($user['nama']) ?>! 👋

            </h1>

            <p>

                Siap untuk petualangan berikutnya?

            </p>

        </div>

        <a
            class="btn btn-pink"
            href="../index.php#katalog"
        >

            Jelajahi Katalog →

        </a>

    </section>

    <?php if ($error !== ''): ?>

        <div class="error" role="alert">

            <?= udEscape($error) ?>

        </div>

    <?php else: ?>

        <!-- ======================================
             EMPAT KARTU UTAMA
        ====================================== -->

        <section class="summary-grid">

            <?php foreach ($kartu as $item): ?>

                <a
                    class="summary-card"
                    href="<?= udEscape($item['link']) ?>"
                >

                    <span class="summary-icon">

                        <i data-lucide="<?= udEscape(
                            $item['ikon']
                        ) ?>"></i>

                    </span>

                    <strong>

                        <?= $item['jumlah'] ?>

                    </strong>

                    <h3>

                        <?= udEscape($item['judul']) ?>

                    </h3>

                    <div class="card-bottom">

                        <span>Lihat</span>

                        <span>→</span>

                    </div>

                </a>

            <?php endforeach; ?>

        </section>

        <!-- ======================================
             RESERVASI TERBARU
        ====================================== -->

        <section>

            <div class="section-heading">

                <h2>

                    Reservasi Terbaru

                </h2>

                <a
                    class="section-link"
                    href="reservasi/index.php"
                >

                    Lihat semua →

                </a>

            </div>

            <div class="reservation-list">

                <?php if (!$reservasiTerbaru): ?>

                    <!-- BELUM ADA RESERVASI -->

                    <div class="empty-state">

                        <h3>

                            Belum ada reservasi

                        </h3>

                        <p>

                            Yuk, mulai pilih perlengkapan
                            camping yang kamu butuhkan.

                        </p>

                        <a
                            class="btn btn-pink"
                            href="../index.php#katalog"
                        >

                            Mulai Menyewa

                        </a>

                    </div>

                <?php else: ?>

                    <?php foreach ($reservasiTerbaru as $item): ?>

                        <?php

                        [$label, $kelas] =
                            udStatus($item);

                        $idReservasi =
                            (int) $item['id_reservasi'];

                        $kedaluwarsa =
                            (int) $item['kedaluwarsa'] === 1;

                        $bolehBayar =

                            !$kedaluwarsa

                            && $item['status_reservasi']
                                === 'menunggu_persetujuan'

                            && (int) $item['dibayar'] === 0

                            && (int) $item['menunggu_bayar'] === 1;

                        ?>

                        <article class="reservation-item">

                            <!-- KODE DAN STATUS -->

                            <div class="reservation-top">

                                <strong class="booking-code">

                                    <?= udEscape(
                                        $item['kode_booking']
                                    ) ?>

                                </strong>

                                <span class="status <?= udEscape(
                                    $kelas
                                ) ?>">

                                    <?= udEscape($label) ?>

                                </span>

                            </div>

                            <!-- INFORMASI RESERVASI -->

                            <div class="reservation-info">

                                <div>

                                    <small>

                                        Periode sewa

                                    </small>

                                    <strong>

                                        <?= udTanggal(
                                            $item['tanggal_mulai']
                                        ) ?>

                                        –

                                        <?= udTanggal(
                                            $item['tanggal_akhir']
                                        ) ?>

                                    </strong>

                                </div>

                                <div>

                                    <small>

                                        Total sewa

                                    </small>

                                    <strong>

                                        <?= udRupiah(
                                            $item['total_sewa']
                                        ) ?>

                                    </strong>

                                </div>

                                <div>

                                    <small>

                                        Batas pengembalian

                                    </small>

                                    <strong>

                                        <?php if (
                                            $kedaluwarsa

                                            || in_array(
                                                $item['status_reservasi'],
                                                [
                                                    'cancelled',
                                                    'ditolak_admin'
                                                ],
                                                true
                                            )
                                        ): ?>

                                            —

                                        <?php elseif (
                                            $item['batas_kembali']
                                        ): ?>

                                            <?= date(
                                                'd/m/Y H:i',
                                                strtotime(
                                                    $item['batas_kembali']
                                                )
                                            ) ?>

                                            WIB

                                        <?php else: ?>

                                            —

                                        <?php endif; ?>

                                    </strong>

                                </div>

                                <!-- TOMBOL AKSI -->

                                <div>

                                    <?php if ($bolehBayar): ?>

                                        <a
                                            class="btn btn-pink"
                                            href="reservasi/qris.php?id=<?= $idReservasi ?>"
                                        >

                                            Bayar

                                        </a>

                                    <?php else: ?>

                                        <a
                                            class="btn btn-outline"
                                            href="reservasi/index.php?id=<?= $idReservasi ?>"
                                        >

                                            Lihat Reservasi →

                                        </a>

                                    <?php endif; ?>

                                </div>

                            </div>

                        </article>

                    <?php endforeach; ?>

                <?php endif; ?>

            </div>

        </section>

    <?php endif; ?>

    <!-- ==========================================
         MENU CEPAT
    ========================================== -->

    <nav
        class="quick-links"
        aria-label="Menu akun"
    >

        <a href="reservasi/index.php">

            <i data-lucide="clipboard-list"></i>

            Reservasi Saya

        </a>

        <a href="riwayat/index.php">

            <i data-lucide="history"></i>

            Riwayat Penyewaan

        </a>

        <a href="../akun/profil.php">

            <i data-lucide="user-round"></i>

            Profil Saya

        </a>

    </nav>

</main>

<!-- ==================================================
     JAVASCRIPT
================================================== -->

<script src="https://unpkg.com/lucide@latest/dist/umd/lucide.min.js"></script>

<script>

    if (window.lucide) {

        lucide.createIcons();
    }

    const profile = document.getElementById(
        'profile'
    );

    // Tutup dropdown ketika klik di luar.

    document.addEventListener('click', event => {

        if (
            profile
            && !profile.contains(event.target)
        ) {

            profile.open = false;
        }

    });

    // Tutup dropdown menggunakan tombol Escape.

    profile?.addEventListener('keydown', event => {

        if (event.key === 'Escape') {

            profile.open = false;

            profile.querySelector('summary').focus();
        }

    });

    // Muat ulang data ketika kembali dari QRIS
    // melalui tombol kembali browser.

    window.addEventListener('pageshow', event => {

        if (event.persisted) {

            window.location.reload();
        }

    });

</script>

<?php require_once $root . '/includes/user/footer.php'; ?>

</body>
</html>