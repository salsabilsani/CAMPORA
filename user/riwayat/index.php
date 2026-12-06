<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/akses.php';

$user = wajibRole($koneksi, ['user']);
$idPengguna = (int) $user['id_pengguna'];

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
    return 'Rp' . number_format((float) $value, 0, ',', '.');
}

function riwayatTanggal(?string $value): string
{
    if (!$value) {
        return '—';
    }

    $timestamp = strtotime($value);

    return $timestamp ? date('d M Y', $timestamp) : '—';
}

function riwayatStatus(string $status): array
{
    return match ($status) {
        'selesai' => ['Selesai', 'status-done'],
        'ditolak_admin' => ['Ditolak Admin', 'status-rejected'],
        'cancelled' => ['Dibatalkan', 'status-cancelled'],
        default => ['Status tidak diketahui', 'status-other'],
    };
}

// Ambil riwayat reservasi pengguna.
$stmt = $koneksi->prepare(
    "SELECT
        id_reservasi,
        kode_booking,
        tanggal_mulai,
        tanggal_akhir,
        total_sewa,
        status_reservasi,
        dibuat_pada
     FROM reservasi
     WHERE id_pengguna = ?
       AND status_reservasi IN (
           'selesai',
           'ditolak_admin',
           'cancelled'
       )
     ORDER BY dibuat_pada DESC, id_reservasi DESC"
);

$stmt->bind_param('i', $idPengguna);
$stmt->execute();

$riwayat = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$stmt->close();

// Ambil detail item pada setiap reservasi.
$stmtDetail = $koneksi->prepare(
    'SELECT
        nama_item_saat_pesan,
        jumlah,
        subtotal
     FROM detail_reservasi
     WHERE id_reservasi = ?
     ORDER BY id_detail ASC'
);

foreach ($riwayat as &$booking) {
    $idReservasi = (int) $booking['id_reservasi'];

    $stmtDetail->bind_param('i', $idReservasi);
    $stmtDetail->execute();

    $booking['items'] = $stmtDetail
        ->get_result()
        ->fetch_all(MYSQLI_ASSOC);
}

unset($booking);

$stmtDetail->close();

// Hitung ringkasan.
$totalRiwayat = count($riwayat);
$totalSelesai = 0;
$totalTidakLanjut = 0;

foreach ($riwayat as $booking) {
    if ($booking['status_reservasi'] === 'selesai') {
        $totalSelesai++;
    } else {
        $totalTidakLanjut++;
    }
}
?>

<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">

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
            background: var(--paper);
        }

        a {
            color: inherit;
            text-decoration: none;
        }

        /* HEADER */

        .topbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 18px;

            padding: 16px clamp(20px, 5vw, 70px);

            background: var(--card);
            border-bottom: 1px solid var(--border);
        }

        .brand {
            color: var(--plum);
            font-size: 20px;
            font-weight: 900;
            letter-spacing: .06em;
        }

        .back-link {
            color: var(--plum);
            font-size: 14px;
            font-weight: 750;
        }

        .back-link:hover {
            text-decoration: underline;
        }

        /* KONTEN */

        .page {
            width: min(1080px, calc(100% - 32px));
            margin: 36px auto 60px;
        }

        .heading {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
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
            line-height: 1.6;
        }

        /* TOMBOL — SAMA DENGAN RESERVASI */

        .heading-action,
        .empty-state a {
            display: inline-flex;
            align-items: center;
            justify-content: center;

            min-height: 44px;
            padding: 0 20px;

            border: 0;
            border-radius: 999px;

            color: var(--ink);
            background: var(--pink);

            font-size: 13px;
            font-weight: 850;
            text-decoration: none;
            white-space: nowrap;

            transition: filter .2s ease;
        }

        .heading-action:hover,
        .empty-state a:hover {
            filter: brightness(.97);
        }

        /* RINGKASAN RIWAYAT */

        .summary {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 16px;

            margin-bottom: 24px;
        }

        .summary-card {
            padding: 20px 24px;

            border: 1px solid var(--border);
            border-radius: 22px;

            background: var(--card);
            box-shadow: 0 12px 32px #1420300d;
        }

        .summary-card span {
            display: block;
            color: var(--muted);
            font-size: 12px;
            font-weight: 650;
        }

        .summary-card strong {
            display: block;
            margin-top: 7px;

            color: var(--ink);
            font-size: 28px;
            font-weight: 900;
        }

        /* LIST RIWAYAT */

        .history-list {
            display: grid;
            gap: 18px;
        }

        .history-card {
            overflow: hidden;

            border: 1px solid var(--border);
            border-radius: 22px;

            background: var(--card);
            box-shadow: 0 12px 32px #1420300d;
        }

        .booking-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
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

        /* STATUS */

        .status {
            display: inline-flex;
            align-items: center;

            padding: 8px 12px;
            border-radius: 999px;

            font-size: 11px;
            font-weight: 800;
            white-space: nowrap;
        }

        .status-done {
            color: #17633b;
            background: #e2f3e8;
        }

        .status-rejected {
            color: #982f3c;
            background: #fbe6e8;
        }

        .status-cancelled {
            color: #75531a;
            background: #f8efd9;
        }

        .status-other {
            color: #555;
            background: #eee;
        }

        /* INFORMASI RESERVASI */

        .booking-info {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px;

            margin-bottom: 22px;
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

        /* ITEM */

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

        /* TOTAL */

        .booking-total {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;

            margin-top: 18px;
            padding-top: 18px;

            border-top: 1px solid var(--border);
        }

        .booking-total span {
            color: var(--muted);
            font-size: 14px;
            font-weight: 750;
        }

        .booking-total strong {
            color: var(--plum);
            font-size: 14px;
            font-weight: 900;
            text-align: right;
        }

        /* EMPTY STATE */

        .empty-state {
            padding: 48px 24px;

            border: 1px dashed #d8c5b6;
            border-radius: 22px;

            background: rgba(255, 250, 245, .8);
            text-align: center;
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

        /* RESPONSIVE */

        @media (max-width: 700px) {
            .topbar {
                padding: 14px 16px;
            }

            .brand {
                font-size: 17px;
            }

            .back-link {
                font-size: 12px;
            }

            .page {
                margin-top: 24px;
            }

            .heading {
                align-items: flex-start;
                flex-direction: column;
            }

            .summary {
                grid-template-columns: 1fr;
                gap: 11px;
            }

            .summary-card {
                padding: 17px 20px;
            }

            .summary-card strong {
                font-size: 25px;
            }

            .booking-head {
                align-items: flex-start;
                flex-direction: column;
                padding: 18px;
            }

            .booking-content {
                padding: 18px;
            }

            .booking-info {
                grid-template-columns: 1fr;
                gap: 13px;
            }

            .items li {
                align-items: flex-start;
            }

            .booking-total {
                align-items: flex-start;
            }
        }
    </style>
</head>

<body>

<?php
require_once dirname(__DIR__, 2) . '/includes/user/header.php';
?>

<main class="page">

    <section class="heading">
        <div>
            <h1>Riwayat Penyewaan</h1>

            <p>
                Daftar reservasi yang sudah selesai atau tidak dilanjutkan.
            </p>
        </div>

        <a class="heading-action" href="../../index.php#katalog">
            Jelajahi Katalog
        </a>
    </section>

    <section class="summary" aria-label="Ringkasan riwayat">

        <div class="summary-card">
            <span>Total Riwayat</span>
            <strong><?= $totalRiwayat ?></strong>
        </div>

        <div class="summary-card">
            <span>Penyewaan Selesai</span>
            <strong><?= $totalSelesai ?></strong>
        </div>

        <div class="summary-card">
            <span>Ditolak / Dibatalkan</span>
            <strong><?= $totalTidakLanjut ?></strong>
        </div>

    </section>

    <?php if (!$riwayat): ?>

        <section class="empty-state">
            <h2>Belum ada riwayat penyewaan</h2>

            <p>
                Reservasi yang sudah selesai, ditolak, atau dibatalkan
                akan muncul di halaman ini.
            </p>

            <a href="../reservasi/index.php">
                Lihat Reservasi Saya
            </a>
        </section>

    <?php else: ?>

        <section
            class="history-list"
            aria-label="Daftar riwayat penyewaan"
        >

            <?php foreach ($riwayat as $booking): ?>

                <?php
                [$statusLabel, $statusClass] = riwayatStatus(
                    (string) $booking['status_reservasi']
                );
                ?>

                <article class="history-card">

                    <div class="booking-head">

                        <div>
                            <div class="booking-code">
                                Booking
                                <?= riwayatEscape(
                                    $booking['kode_booking']
                                ) ?>
                            </div>

                            <div class="booking-date">
                                Dibuat pada
                                <?= riwayatTanggal(
                                    (string) $booking['dibuat_pada']
                                ) ?>
                            </div>
                        </div>

                        <span class="status <?= riwayatEscape($statusClass) ?>">
                            <?= riwayatEscape($statusLabel) ?>
                        </span>

                    </div>

                    <div class="booking-content">

                        <div class="booking-info">

                            <div>
                                <span class="info-label">
                                    Tanggal Penyewaan
                                </span>

                                <span class="info-value">
                                    <?= riwayatTanggal(
                                        (string) $booking['tanggal_mulai']
                                    ) ?>
                                    –
                                    <?= riwayatTanggal(
                                        (string) $booking['tanggal_akhir']
                                    ) ?>
                                </span>
                            </div>

                            <div>
                                <h2 class="items-title">
                                    Item yang Dipesan
                                </h2>

                                <?php if (!empty($booking['items'])): ?>

                                    <ul class="items">

                                        <?php foreach ($booking['items'] as $item): ?>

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
                                        Detail item tidak tersedia
                                    </span>

                                <?php endif; ?>
                            </div>

                        </div>

                        <div class="booking-total">
                            <span>Total reservasi</span>

                            <strong>
                                <?= riwayatRupiah(
                                    $booking['total_sewa']
                                ) ?>
                            </strong>
                        </div>

                    </div>

                </article>

            <?php endforeach; ?>

        </section>

    <?php endif; ?>

</main>

<?php
require_once dirname(__DIR__, 2) . '/includes/user/footer.php';
?>