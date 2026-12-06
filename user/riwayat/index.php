<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);

require_once $root . '/includes/akses.php';

$user = wajibRole($koneksi, ['user']);
$idPengguna = (int) $user['id_pengguna'];

date_default_timezone_set('Asia/Jakarta');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// ==================================================
// FUNGSI PENDUKUNG
// ==================================================

function riwayatEscape($value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function riwayatRupiah($value): string
{
    return 'Rp' . number_format(
        (float) $value,
        0,
        ',',
        '.'
    );
}

function riwayatTanggal(?string $value): string
{
    if (!$value) {
        return '—';
    }

    $timestamp = strtotime($value);

    return $timestamp !== false
        ? date('d/m/Y', $timestamp)
        : '—';
}

// ==================================================
// STATUS RIWAYAT
// ==================================================

function riwayatStatus(array $booking): array
{
    if ($booking['status_pembayaran'] === 'kedaluwarsa') {
        return [
            'Pembayaran kedaluwarsa',
            'status-expired'
        ];
    }

    return match ($booking['status_reservasi']) {

        'selesai' => [
            'Selesai',
            'status-done'
        ],

        'ditolak_admin' => [
            'Ditolak admin',
            'status-rejected'
        ],

        'cancelled' => [
            'Dibatalkan',
            'status-cancelled'
        ],

        default => [
            'Status tidak diketahui',
            'status-other'
        ],
    };
}

function riwayatStatusRefund(?string $status): array
{
    return match ($status) {

        'diproses' => [
            'Menunggu refund',
            'status-cancelled'
        ],

        'berhasil' => [
            'Refund berhasil',
            'status-done'
        ],

        'ditolak' => [
            'Refund ditolak',
            'status-rejected'
        ],

        default => [
            'Belum tersedia',
            'status-other'
        ],
    };
}

// ==================================================
// DATA RIWAYAT
// ==================================================

$riwayat = [];

$totalRiwayat = 0;
$totalSelesai = 0;
$totalTidakLanjut = 0;

$error = '';

try {

    // Ambil riwayat reservasi milik pengguna.

    $stmt = $koneksi->prepare("
        SELECT
            r.id_reservasi,
            r.kode_booking,
            r.tanggal_mulai,
            r.tanggal_akhir,
            r.total_sewa,
            r.status_reservasi,
            r.dibuat_pada,

            p.status_pembayaran,

            f.status_refund,
            f.nominal AS nominal_refund

        FROM reservasi r

        LEFT JOIN pembayaran p
            ON p.id_reservasi = r.id_reservasi

        LEFT JOIN refund f
            ON f.id_pembayaran = p.id_pembayaran

        WHERE r.id_pengguna = ?

        AND r.status_reservasi IN (
            'selesai',
            'ditolak_admin',
            'cancelled'
        )

        ORDER BY
            r.dibuat_pada DESC,
            r.id_reservasi DESC
    ");

    $stmt->bind_param('i', $idPengguna);
    $stmt->execute();

    $riwayat = $stmt->get_result()
        ->fetch_all(MYSQLI_ASSOC);

    $stmt->close();

    // ==============================================
    // DETAIL BARANG DAN PAKET
    // ==============================================

    $stmtDetail = $koneksi->prepare("
        SELECT
            d.id_reservasi,
            d.nama_item_saat_pesan,
            d.jumlah,
            d.subtotal

        FROM detail_reservasi d

        INNER JOIN reservasi r
            ON r.id_reservasi = d.id_reservasi

        WHERE r.id_pengguna = ?

        AND r.status_reservasi IN (
            'selesai',
            'ditolak_admin',
            'cancelled'
        )

        ORDER BY
            d.id_reservasi,
            d.id_detail ASC
    ");

    $stmtDetail->bind_param('i', $idPengguna);
    $stmtDetail->execute();

    $daftarDetail = $stmtDetail->get_result()
        ->fetch_all(MYSQLI_ASSOC);

    $stmtDetail->close();

    $detailPerReservasi = [];

    foreach ($daftarDetail as $item) {

        $detailPerReservasi[
            (int) $item['id_reservasi']
        ][] = $item;
    }

    // ==============================================
    // HITUNG RINGKASAN
    // ==============================================

    $totalRiwayat = count($riwayat);

    foreach ($riwayat as &$booking) {

        $booking['items'] =
            $detailPerReservasi[
                (int) $booking['id_reservasi']
            ] ?? [];

        if (
            $booking['status_reservasi'] === 'selesai'
        ) {

            $totalSelesai++;

        } else {

            $totalTidakLanjut++;
        }
    }

    unset($booking);

} catch (Throwable $e) {

    error_log(
        'CAMPORA Riwayat User: '
        . $e->getMessage()
    );

    $error =
        'Data riwayat gagal dimuat. '
        . 'Silakan muat ulang halaman.';

    http_response_code(500);
}
?>

<!DOCTYPE html>
<html lang="id">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1"
    >

    <meta name="theme-color" content="#142030">

    <title>Riwayat Penyewaan | CAMPORA</title>

    <link
        href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800;900&display=swap"
        rel="stylesheet"
    >

    <style>

        :root {

            --ink: #142030;
            --plum: #732553;
            --pink: #ff5c8d;
            --paper: #f7eee6;
            --card: #fff8f1;
            --muted: #756a70;
            --border: #e7d8cc;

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

            display: flex;
            flex-direction: column;

            background: var(--paper);
        }

        a {

            color: inherit;
            text-decoration: none;
        }

        :focus-visible {

            outline: 3px solid var(--pink);
            outline-offset: 3px;
        }

        /* ==========================================
           HALAMAN
        ========================================== */

        .page {

            flex: 1;

            width: min(
                1080px,
                calc(100% - 32px)
            );

            margin: 36px auto 50px;
        }

        .heading {

            display: flex;

            align-items: flex-end;

            justify-content: space-between;

            flex-wrap: wrap;

            gap: 20px;

            margin-bottom: 24px;
        }

        .heading h1 {

            margin: 0;

            font-size: clamp(28px, 4vw, 38px);

            letter-spacing: -.04em;
        }

        .heading p {

            margin: 10px 0 0;

            color: var(--muted);

            font-size: 14px;

            line-height: 1.7;
        }

        /* ==========================================
           TOMBOL
        ========================================== */

        .btn {

            display: inline-flex;

            align-items: center;

            justify-content: center;

            gap: 8px;

            min-height: 42px;

            padding: 10px 18px;

            border: 1px solid transparent;

            border-radius: 999px;

            font-size: 13px;

            font-weight: 750;

            text-decoration: none;

            white-space: nowrap;

            transition: filter .2s ease;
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
                0 4px 12px #32102312;
        }

        .btn-outline {

            border-color: #dfcfc2;

            color: var(--plum);

            background: var(--card);
        }

        .btn:hover {

            filter: brightness(.96);
        }

        /* ==========================================
           RINGKASAN RIWAYAT
        ========================================== */

        .summary {

            display: grid;

            grid-template-columns:
                repeat(3, minmax(0, 1fr));

            gap: 16px;

            margin-bottom: 28px;
        }

        .summary-card {

            padding: 20px 24px;

            border: 1px solid var(--border);

            border-radius: 22px;

            background: var(--card);

            box-shadow: 0 12px 32px #1420300d;
        }

        .summary-icon {

            display: grid;

            place-items: center;

            width: 42px;

            height: 42px;

            margin-bottom: 13px;

            border-radius: 13px;

            color: var(--plum);

            background: linear-gradient(
                145deg,
                #ffe5ed,
                #f3c8d7
            );
        }

        .summary-icon svg {

            width: 22px;

            height: 22px;
        }

        .summary-card span {

            display: block;

            color: var(--muted);

            font-size: 13px;

            font-weight: 650;
        }

        .summary-card strong {

            display: block;

            margin-top: 7px;

            color: var(--ink);

            font-size: 30px;

            font-weight: 900;
        }

        /* ==========================================
           DAFTAR RIWAYAT
        ========================================== */

        .history-list {

            display: grid;

            gap: 18px;
        }

        .history-card {

            overflow: hidden;

            border: 1px solid var(--border);

            border-radius: 22px;

            background: var(--card);

            box-shadow: 0 8px 24px #1420300d;
        }

        .booking-head {

            display: flex;

            align-items: center;

            justify-content: space-between;

            flex-wrap: wrap;

            gap: 16px;

            padding: 20px 24px;

            border-bottom: 1px solid var(--border);
        }

        .booking-code {

            color: var(--plum);

            font-size: 16px;

            font-weight: 900;

            overflow-wrap: anywhere;
        }

        .booking-date {

            margin-top: 6px;

            color: var(--muted);

            font-size: 12px;
        }

        .booking-content {

            padding: 22px 24px;
        }

        /* ==========================================
           STATUS
        ========================================== */

        .status {

            display: inline-flex;

            align-items: center;

            padding: 7px 12px;

            border-radius: 999px;

            font-size: 11px;

            font-weight: 800;
        }

        .status-done {

            color: #215a47;

            background: #e0efe7;
        }

        .status-rejected,

        .status-expired {

            color: #a82240;

            background: #f9e0e5;
        }

        .status-cancelled {

            color: #80501b;

            background: #f7ead0;
        }

        .status-other {

            color: #555;

            background: #eee;
        }

        /* ==========================================
           INFORMASI RESERVASI
        ========================================== */

        .booking-info {

            display: grid;

            grid-template-columns:
                repeat(2, minmax(0, 1fr));

            gap: 20px;

            margin-bottom: 20px;
        }

        .info-label {

            display: block;

            color: var(--muted);

            font-size: 12px;
        }

        .info-value {

            display: block;

            margin-top: 7px;

            color: var(--ink);

            font-size: 14px;

            font-weight: 800;

            line-height: 1.6;
        }

        /* ==========================================
           ITEM PESANAN
        ========================================== */

        .items-title {

            margin: 0 0 12px;

            font-size: 14px;

            font-weight: 800;
        }

        .items {

            display: grid;

            gap: 10px;

            margin: 0;

            padding: 0;

            list-style: none;
        }

        .items li {

            display: flex;

            align-items: center;

            justify-content: space-between;

            gap: 16px;

            padding: 12px 14px;

            border-radius: 13px;

            background: var(--paper);

            font-size: 13px;
        }

        .item-name {

            color: var(--ink);

            font-weight: 750;

            overflow-wrap: anywhere;
        }

        .item-qty {

            flex-shrink: 0;

            color: var(--muted);

            font-size: 12px;

            font-weight: 700;

            white-space: nowrap;
        }

        /* ==========================================
           PEMBAYARAN KEDALUWARSA
        ========================================== */

        .expired-notice {

            display: flex;

            align-items: flex-start;

            gap: 11px;

            margin-top: 16px;

            padding: 14px 16px;

            border: 1px solid #f0c4ce;

            border-radius: 13px;

            background: #fce8eb;

            color: #a1324d;

            font-size: 13px;

            line-height: 1.7;
        }

        .expired-notice svg {

            width: 20px;

            height: 20px;

            margin-top: 2px;

            flex-shrink: 0;
        }

        .expired-notice strong {

            display: block;

            margin-bottom: 4px;
        }

        /* ==========================================
           INFORMASI REFUND
        ========================================== */

        .refund-info {

            display: flex;

            align-items: center;

            justify-content: space-between;

            flex-wrap: wrap;

            gap: 12px;

            margin-top: 16px;

            padding: 14px 16px;

            border: 1px solid var(--border);

            border-radius: 13px;

            background: var(--paper);
        }

        .refund-info small {

            display: block;

            color: var(--muted);

            font-size: 12px;

            margin-bottom: 5px;
        }

        .refund-info strong {

            font-size: 14px;
        }

        /* ==========================================
           TOTAL DAN TOMBOL
        ========================================== */

        .booking-total {

            display: flex;

            align-items: center;

            justify-content: space-between;

            flex-wrap: wrap;

            gap: 16px;

            margin-top: 18px;

            padding-top: 18px;

            border-top: 1px solid var(--border);
        }

        .total-label {

            display: block;

            color: var(--muted);

            font-size: 12px;

            margin-bottom: 5px;
        }

        .total-value {

            color: var(--ink);

            font-size: 18px;

            font-weight: 900;
        }

        .booking-actions {

            display: flex;

            align-items: center;

            flex-wrap: wrap;

            gap: 10px;
        }

        /* ==========================================
           EMPTY STATE
        ========================================== */

        .empty-state {

            padding: 48px 24px;

            border: 1px dashed #d8c5b6;

            border-radius: 22px;

            background: var(--card);

            text-align: center;
        }

        .empty-icon {

            display: grid;

            place-items: center;

            width: 65px;

            height: 65px;

            margin: 0 auto 18px;

            border-radius: 20px;

            color: var(--plum);

            background: #f5d5e0;
        }

        .empty-icon svg {

            width: 32px;

            height: 32px;
        }

        .empty-state h2 {

            margin: 0 0 10px;

            font-size: 22px;
        }

        .empty-state p {

            max-width: 510px;

            margin: 0 auto 20px;

            color: var(--muted);

            font-size: 14px;

            line-height: 1.7;
        }

        /* ==========================================
           NOTIFIKASI ERROR
        ========================================== */

        .error-notice {

            padding: 16px 20px;

            margin-bottom: 24px;

            border-radius: 13px;

            background: #fce8eb;

            color: #a1324d;

            font-size: 14px;
        }

        /* ==========================================
           RESPONSIVE
        ========================================== */

        @media (max-width: 700px) {

            .page {

                width: calc(100% - 24px);

                margin-top: 24px;
            }

            .summary {

                gap: 10px;
            }

            .summary-card {

                padding: 14px;
            }

            .summary-card span {

                font-size: 11px;
            }

            .summary-card strong {

                font-size: 25px;
            }

            .booking-head,

            .booking-content {

                padding: 17px;
            }

            .booking-info {

                grid-template-columns: 1fr;

                gap: 15px;
            }

            .booking-actions {

                width: 100%;
            }

        }

        @media (max-width: 380px) {

            .summary {

                grid-template-columns: 1fr;
            }

            .booking-actions .btn {

                width: 100%;
            }

        }

        @media (prefers-reduced-motion: reduce) {

            .btn {

                transition: none;
            }
        }

    </style>

</head>

<body>

<?php require_once $root . '/includes/user/header.php'; ?>

<main class="page">

    <!-- ==========================================
         JUDUL HALAMAN
    =========================================== -->

    <section class="heading">

        <div>

            <h1>Riwayat Penyewaan</h1>

            <p>

                Daftar reservasi yang sudah selesai
                atau tidak dilanjutkan.

            </p>

        </div>

        <a
            class="btn btn-pink"
            href="../../index.php#katalog"
        >

            Jelajahi Katalog →

        </a>

    </section>

    <?php if ($error !== ''): ?>

        <div class="error-notice" role="alert">

            <?= riwayatEscape($error) ?>

        </div>

    <?php else: ?>

        <!-- ======================================
             RINGKASAN RIWAYAT
        ======================================= -->

        <section
            class="summary"
            aria-label="Ringkasan riwayat"
        >

            <div class="summary-card">

                <div class="summary-icon">

                    <i data-lucide="history"></i>

                </div>

                <span>Total Riwayat</span>

                <strong>

                    <?= $totalRiwayat ?>

                </strong>

            </div>

            <div class="summary-card">

                <div class="summary-icon">

                    <i data-lucide="package-check"></i>

                </div>

                <span>Penyewaan Selesai</span>

                <strong>

                    <?= $totalSelesai ?>

                </strong>

            </div>

            <div class="summary-card">

                <div class="summary-icon">

                    <i data-lucide="calendar-x"></i>

                </div>

                <span>Ditolak / Dibatalkan</span>

                <strong>

                    <?= $totalTidakLanjut ?>

                </strong>

            </div>

        </section>

        <!-- ======================================
             RIWAYAT KOSONG
        ======================================= -->

        <?php if (!$riwayat): ?>

            <section class="empty-state">

                <div class="empty-icon">

                    <i data-lucide="clipboard-list"></i>

                </div>

                <h2>Belum ada riwayat penyewaan</h2>

                <p>

                    Reservasi yang sudah selesai,
                    ditolak, dibatalkan, atau pembayaran
                    kedaluwarsa akan muncul di halaman ini.

                </p>

                <a
                    class="btn btn-pink"
                    href="../reservasi/index.php"
                >

                    Lihat Reservasi Saya

                </a>

            </section>

        <?php else: ?>

            <!-- ==================================
                 DAFTAR RIWAYAT
            =================================== -->

            <section
                class="history-list"
                aria-label="Daftar riwayat penyewaan"
            >

                <?php foreach ($riwayat as $booking): ?>

                    <?php

                    $idReservasi =
                        (int) $booking['id_reservasi'];

                    [$statusLabel, $statusClass] =
                        riwayatStatus($booking);

                    $kedaluwarsa =
                        $booking['status_pembayaran']
                        === 'kedaluwarsa';

                    $statusRefund =
                        $booking['status_refund'] ?? '';

                    ?>

                    <article class="history-card">

                        <!-- KODE DAN STATUS -->

                        <div class="booking-head">

                            <div>

                                <div class="booking-code">

                                    <?= riwayatEscape(
                                        $booking['kode_booking']
                                    ) ?>

                                </div>

                                <div class="booking-date">

                                    Dibuat pada

                                    <?= riwayatTanggal(
                                        $booking['dibuat_pada']
                                    ) ?>

                                </div>

                            </div>

                            <span class="status <?= riwayatEscape(
                                $statusClass
                            ) ?>">

                                <?= riwayatEscape(
                                    $statusLabel
                                ) ?>

                            </span>

                        </div>

                        <!-- DETAIL RIWAYAT -->

                        <div class="booking-content">

                            <div class="booking-info">

                                <div>

                                    <span class="info-label">

                                        Tanggal Penyewaan

                                    </span>

                                    <span class="info-value">

                                        <?= riwayatTanggal(
                                            $booking['tanggal_mulai']
                                        ) ?>

                                        –

                                        <?= riwayatTanggal(
                                            $booking['tanggal_akhir']
                                        ) ?>

                                    </span>

                                    <span
                                        class="info-label"
                                        style="margin-top:15px"
                                    >

                                        Status Pembayaran

                                    </span>

                                    <span class="info-value">

                                        <?= match (
                                            $booking['status_pembayaran']
                                        ) {

                                            'berhasil' =>
                                                'Pembayaran berhasil',

                                            'kedaluwarsa' =>
                                                'Pembayaran kedaluwarsa',

                                            'menunggu' =>
                                                'Belum dibayar',

                                            default =>
                                                'Belum tersedia',
                                        } ?>

                                    </span>

                                </div>

                                <!-- DAFTAR ITEM -->

                                <div>

                                    <h2 class="items-title">

                                        Item yang Dipesan

                                    </h2>

                                    <?php if (!empty(
                                        $booking['items']
                                    )): ?>

                                        <ul class="items">

                                            <?php foreach (
                                                $booking['items']
                                                as $item
                                            ): ?>

                                                <li>

                                                    <span class="item-name">

                                                        <?= riwayatEscape(
                                                            $item['nama_item_saat_pesan']
                                                        ) ?>

                                                    </span>

                                                    <span class="item-qty">

                                                        × <?= (int) $item['jumlah'] ?>

                                                    </span>

                                                </li>

                                            <?php endforeach; ?>

                                        </ul>

                                    <?php else: ?>

                                        <span class="info-value">

                                            Detail item tidak tersedia.

                                        </span>

                                    <?php endif; ?>

                                </div>

                            </div>

                            <!-- PEMBAYARAN KEDALUWARSA -->

                            <?php if ($kedaluwarsa): ?>

                                <div class="expired-notice">

                                    <i data-lucide="clock"></i>

                                    <div>

                                        <strong>

                                            Reservasi dibatalkan otomatis

                                        </strong>

                                        Pembayaran tidak diselesaikan
                                        dalam waktu

                                        <?= CAMPORA_BATAS_BAYAR ?>

                                        menit. Tidak ada pengembalian dana
                                        karena pembayaran belum dilakukan.

                                    </div>

                                </div>

                            <?php endif; ?>

                            <!-- INFORMASI REFUND -->

                            <?php if (
                                !$kedaluwarsa
                                && $statusRefund !== ''
                            ): ?>

                                <?php

                                [$labelRefund, $kelasRefund] =
                                    riwayatStatusRefund(
                                        $statusRefund
                                    );

                                ?>

                                <div class="refund-info">

                                    <div>

                                        <small>

                                            Nominal Refund

                                        </small>

                                        <strong>

                                            <?= $booking['nominal_refund'] !== null
                                                ? riwayatRupiah(
                                                    $booking['nominal_refund']
                                                )
                                                : '—' ?>

                                        </strong>

                                    </div>

                                    <span class="status <?= riwayatEscape(
                                        $kelasRefund
                                    ) ?>">

                                        <?= riwayatEscape(
                                            $labelRefund
                                        ) ?>

                                    </span>

                                </div>

                            <?php endif; ?>

                            <!-- TOTAL DAN TOMBOL -->

                            <div class="booking-total">

                                <div>

                                    <span class="total-label">

                                        Total reservasi

                                    </span>

                                    <strong class="total-value">

                                        <?= riwayatRupiah(
                                            $booking['total_sewa']
                                        ) ?>

                                    </strong>

                                </div>

                                <div class="booking-actions">

                                    <a
                                        class="btn btn-outline"
                                        href="../reservasi/index.php?id=<?= $idReservasi ?>"
                                    >

                                        Lihat Detail →

                                    </a>

                                    <?php if ($kedaluwarsa): ?>

                                        <a
                                            class="btn btn-pink"
                                            href="../../index.php#katalog"
                                        >

                                            Sewa Kembali

                                        </a>

                                    <?php endif; ?>

                                </div>

                            </div>

                        </div>

                    </article>

                <?php endforeach; ?>

            </section>

        <?php endif; ?>

    <?php endif; ?>

</main>

<!-- ==============================================
     JAVASCRIPT
=============================================== -->

<script src="https://unpkg.com/lucide@latest/dist/umd/lucide.min.js"></script>

<script>

    if (window.lucide) {

        lucide.createIcons();
    }

    window.addEventListener('pageshow', event => {

        if (event.persisted) {

            window.location.reload();
        }

    });

</script>

<?php require_once $root . '/includes/user/footer.php'; ?>