<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/akses.php';

$user = wajibRole($koneksi, ['user']);
$idPengguna = (int) $user['id_pengguna'];

/* =========================
   HELPER
========================= */

function reservasiEscape($nilai): string
{
    return htmlspecialchars(
        (string) $nilai,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function reservasiRupiah($nilai): string
{
    return 'Rp' . number_format(
        (float) $nilai,
        0,
        ',',
        '.'
    );
}

function reservasiTanggal(?string $tanggal): string
{
    if (!$tanggal) {
        return '—';
    }

    $waktu = strtotime($tanggal);

    return $waktu ? date('d M Y', $waktu) : '—';
}

function reservasiStatus(string $status): array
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
            'Ditolak Admin',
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

/* =========================
   AMBIL DATA RESERVASI
========================= */

$stmt = $koneksi->prepare(
    'SELECT
        r.id_reservasi,
        r.kode_booking,
        r.tanggal_mulai,
        r.tanggal_akhir,
        r.total_sewa,
        r.status_reservasi,
        r.dibuat_pada,

        p.status_pembayaran,
        p.nominal AS nominal_pembayaran,
        p.referensi_qris,

        pc.status_pengajuan,
        pc.alasan_user,
        pc.catatan_staff,

        rf.status_refund,
        rf.nominal AS nominal_refund,
        rf.catatan_administrasi AS catatan_refund,
        rf.sumber_refund,
        rf.id_refund,
        CASE WHEN rf.bukti_refund IS NOT NULL
            AND CHAR_LENGTH(rf.bukti_refund) > 0 THEN 1 ELSE 0 END AS ada_bukti_refund,
        rf.diselesaikan_pada,
        rf.catatan_konfirmasi

     FROM reservasi r

     LEFT JOIN pembayaran p
        ON p.id_reservasi = r.id_reservasi

     LEFT JOIN pengajuan_pembatalan pc
        ON pc.id_pengajuan = (
            SELECT MAX(pc2.id_pengajuan)
            FROM pengajuan_pembatalan pc2
            WHERE pc2.id_reservasi = r.id_reservasi
        )

     LEFT JOIN refund rf
        ON rf.id_pembayaran = p.id_pembayaran

     WHERE r.id_pengguna = ?

     ORDER BY r.dibuat_pada DESC'
);

$stmt->bind_param('i', $idPengguna);
$stmt->execute();

$reservasi = $stmt->get_result()->fetch_all(
    MYSQLI_ASSOC
);

$stmt->close();

/* =========================
   AMBIL DETAIL ITEM
========================= */

$stmtDetail = $koneksi->prepare(
    'SELECT
        nama_item_saat_pesan,
        jumlah,
        tarif_harian_saat_pesan,
        subtotal

     FROM detail_reservasi

     WHERE id_reservasi = ?

     ORDER BY id_detail ASC'
);

foreach ($reservasi as &$item) {
    $idReservasi = (int) $item['id_reservasi'];

    $stmtDetail->bind_param('i', $idReservasi);
    $stmtDetail->execute();

    $item['detail_item'] = $stmtDetail
        ->get_result()
        ->fetch_all(MYSQLI_ASSOC);
}

unset($item);

$stmtDetail->close();

$namaUser = (string) ($user['nama'] ?? 'Pengguna');
?>

<!doctype html>
<html lang="id">

<head>
    <meta charset="utf-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1"
    >

    <meta
        name="theme-color"
        content="#142030"
    >

    <title>Reservasi Saya | CAMPORA</title>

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

        body.modal-open {
            overflow: hidden;
        }

        a {
            color: inherit;
            text-decoration: none;
        }

        button {
            font-family: inherit;
        }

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

        .page {
            width: min(1080px, calc(100% - 32px));
            margin: 36px auto 60px;
        }

        .page-heading {
            margin-bottom: 24px;
        }

        .page-heading h1 {
            margin: 0;
            font-size: clamp(28px, 4vw, 38px);
            letter-spacing: -.04em;
        }

        .page-heading p {
            margin: 10px 0 0;
            color: var(--muted);
            font-size: 14px;
            line-height: 1.6;
        }

        .booking-list {
            display: grid;
            gap: 18px;
        }

        .booking-card {
            overflow: hidden;
            border: 1px solid var(--border);
            border-radius: 22px;
            background: var(--card);
            box-shadow: 0 12px 32px #1420300d;
        }

        .booking-header {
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
        }

        .booking-created {
            margin-top: 6px;
            color: var(--muted);
            font-size: 12px;
        }

        .status {
            display: inline-flex;
            align-items: center;
            padding: 8px 12px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 800;
            white-space: nowrap;
        }

        .waiting {
            color: #80541c;
            background: #f8e8c9;
        }

        .confirmed {
            color: #245c4c;
            background: #dcefe5;
        }

        .active {
            color: #315a78;
            background: #e0edf7;
        }

        .rejected,
        .cancelled {
            color: #873c4e;
            background: #f8dfe5;
        }

        .done {
            color: #5c4b72;
            background: #e9e0f2;
        }

        .booking-content {
            padding: 22px 24px;
        }

        .booking-info {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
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
            font-size: 14px;
            font-weight: 800;
        }

        .items-title {
            margin: 0 0 12px;
            font-size: 14px;
        }

        .item-list {
            display: grid;
            gap: 10px;
        }

        .item-row {
            display: flex;
            justify-content: space-between;
            gap: 16px;
            padding: 12px 14px;
            border-radius: 13px;
            background: #f7eee6;
            font-size: 13px;
        }

        .item-name {
            font-weight: 750;
        }

        .item-sub {
            margin-top: 5px;
            color: var(--muted);
            font-size: 12px;
        }

        .item-price {
            flex-shrink: 0;
            font-weight: 800;
            text-align: right;
        }

        .booking-total {
            display: flex;
            justify-content: space-between;
            gap: 16px;
            margin-top: 18px;
            padding-top: 18px;
            border-top: 1px solid var(--border);
            font-size: 14px;
            font-weight: 850;
        }

        /* =========================
           PAYMENT
        ========================= */

        .payment-panel {
            margin-top: 20px;
            padding: 16px;
            border: 1px solid var(--border);
            border-radius: 15px;
            background: #fffdf9;
        }

        .payment-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
        }

        .payment-heading strong {
            font-size: 14px;
        }

        .payment-description {
            margin: 9px 0 0;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.6;
        }

        /* =========================
           REFUND
        ========================= */

        .refund-panel {
            margin-top: 14px;
            padding: 16px;
            border: 1px solid #ead8c8;
            border-radius: 14px;
            background: #f7eee6;
        }

        .refund-title {
            margin: 0 0 12px;
            color: var(--plum);
            font-size: 14px;
            font-weight: 900;
        }

        .refund-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-top: 9px;
            font-size: 12px;
        }

        .refund-row span:first-child {
            color: var(--muted);
        }

        .refund-note {
            margin: 12px 0 0;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.7;
        }

        .payment-action {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 40px;
            margin-top: 13px;
            padding: 0 16px;
            border-radius: 999px;
            color: var(--ink);
            background: var(--pink);
            font-size: 12px;
            font-weight: 850;
            transition: filter .2s ease;
        }

        .payment-action:hover {
            filter: brightness(.97);
        }

        /* =========================
           CANCEL PANEL
        ========================= */

        .cancel-panel {
            margin-top: 14px;
            padding: 16px;
            border: 1px solid var(--border);
            border-radius: 15px;
            background: #fffdf9;
        }

        .cancel-title {
            margin: 0 0 8px;
            color: var(--plum);
            font-size: 14px;
            font-weight: 900;
        }

        .cancel-description {
            margin: 0;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.7;
        }

        .cancel-action {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 40px;
            margin-top: 13px;
            padding: 0 16px;
            border: 0;
            border-radius: 999px;
            color: #fff;
            background: var(--plum);
            font: inherit;
            font-size: 12px;
            font-weight: 850;
            cursor: pointer;
            transition: filter .2s ease, transform .2s ease;
        }

        .cancel-action:hover {
            filter: brightness(1.08);
            transform: translateY(-1px);
        }

        .cancel-action:disabled {
            opacity: .6;
            cursor: not-allowed;
            transform: none;
        }

        /* =========================
           CUSTOM CANCEL MODAL
        ========================= */

        .modal-overlay {
            position: fixed;
            inset: 0;
            z-index: 9999;

            display: none;
            align-items: center;
            justify-content: center;

            padding: 20px;
            background: rgba(20, 32, 48, .55);
            backdrop-filter: blur(4px);
        }

        .modal-overlay.show {
            display: flex;
        }

        .cancel-modal {
            width: min(100%, 540px);
            padding: 36px;

            border: 1px solid var(--border);
            border-radius: 28px;

            background: var(--card);
            box-shadow: 0 24px 70px rgba(20, 32, 48, .22);

            animation: modalAppear .2s ease;
        }

        @keyframes modalAppear {
            from {
                opacity: 0;
                transform: translateY(12px) scale(.97);
            }

            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        /* ICON DAN JUDUL SEJAJAR */

        .modal-heading {
            display: flex;
            align-items: center;
            gap: 18px;
            margin-bottom: 18px;
        }

        .modal-icon {
            display: flex;
            align-items: center;
            justify-content: center;

            width: 74px;
            height: 74px;
            flex-shrink: 0;

            border-radius: 22px;
            color: var(--plum);
            background: #f8dfe5;

            font-size: 34px;
            font-weight: 900;
        }

        .modal-heading h2 {
            margin: 0;
            color: var(--plum);
            font-size: 24px;
            font-weight: 900;
            letter-spacing: -.03em;
            line-height: 1.3;
        }

        .cancel-modal > p {
            margin: 0;

            color: var(--muted);
            font-size: 15px;
            line-height: 1.8;
        }

        .modal-warning {
            margin-top: 22px;
            padding: 16px 18px;

            border-radius: 15px;
            background: #f7eee6;

            color: var(--ink);
            font-size: 13px;
            line-height: 1.7;
        }

        .modal-actions {
            display: flex;
            justify-content: flex-end;
            gap: 12px;

            margin-top: 30px;
        }

        .modal-button {
            min-height: 48px;
            padding: 0 22px;

            border: 0;
            border-radius: 999px;

            font-family: inherit;
            font-size: 13px;
            font-weight: 850;

            cursor: pointer;
            transition: filter .2s ease, transform .2s ease;
        }

        .modal-button:hover {
            filter: brightness(.96);
            transform: translateY(-1px);
        }

        .modal-button:disabled {
            opacity: .65;
            cursor: not-allowed;
            transform: none;
        }

        .modal-cancel {
            color: var(--plum);
            background: #f7eee6;
        }

        .modal-confirm {
            color: #fff;
            background: var(--plum);
        }

        /* =========================
           EMPTY STATE
        ========================= */

        .empty-state {
            padding: 50px 24px;
            border: 1px solid var(--border);
            border-radius: 22px;
            background: var(--card);
            text-align: center;
        }

        .empty-state h2 {
            margin: 0;
            font-size: 21px;
        }

        .empty-state p {
            margin: 10px 0 22px;
            color: var(--muted);
            font-size: 14px;
            line-height: 1.6;
        }

        .primary-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 44px;
            padding: 0 20px;
            border-radius: 999px;
            color: var(--ink);
            background: var(--pink);
            font-size: 13px;
            font-weight: 850;
        }

        /* =========================
           RESPONSIVE
        ========================= */

        @media (max-width: 600px) {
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

            .booking-header {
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

            .item-row {
                flex-direction: column;
            }

            .item-price {
                text-align: left;
            }

            .refund-row {
                align-items: flex-start;
                flex-direction: column;
            }

            .cancel-modal {
                padding: 25px;
                border-radius: 23px;
            }

            .modal-heading {
                gap: 14px;
            }

            .modal-icon {
                width: 58px;
                height: 58px;
                border-radius: 18px;
                font-size: 28px;
            }

            .modal-heading h2 {
                font-size: 20px;
            }

            .cancel-modal > p {
                font-size: 13px;
            }

            .modal-warning {
                font-size: 12px;
            }

            .modal-actions {
                flex-direction: column-reverse;
                margin-top: 24px;
            }

            .modal-button {
                width: 100%;
            }
        }
    </style>
</head>

<body>

<?php
require_once dirname(__DIR__, 2) . '/includes/user/header.php';
?>

<main class="page">

    <div class="page-heading">
        <h1>Reservasi Saya</h1>

        <p>
            Halo <?= reservasiEscape($namaUser) ?>,
            berikut daftar reservasi yang pernah kamu buat.
        </p>
    </div>

    <?php if (empty($reservasi)): ?>

        <section class="empty-state">
            <h2>Belum ada reservasi</h2>

            <p>
                Kamu belum membuat reservasi alat atau paket camping.
                Silakan jelajahi katalog dan pilih perlengkapan
                yang kamu butuhkan.
            </p>

            <a
                class="primary-link"
                href="../../index.php#katalog"
            >
                Jelajahi Katalog
            </a>
        </section>

    <?php else: ?>

        <div class="booking-list">

            <?php foreach ($reservasi as $item): ?>

                <?php
                [$labelStatus, $kelasStatus] =
                    reservasiStatus(
                        (string) $item['status_reservasi']
                    );

                $statusBayar = (string) (
                    $item['status_pembayaran'] ?? ''
                );

                $sudahBayar = $statusBayar === 'berhasil';

                $statusReservasiSaatIni = (string) (
                    $item['status_reservasi'] ?? ''
                );

                $reservasiDitolak =
                    $statusReservasiSaatIni === 'ditolak_admin';

                $reservasiDibatalkan =
                    $statusReservasiSaatIni === 'cancelled';

                $reservasiTidakAktif =
                    $reservasiDitolak || $reservasiDibatalkan;

                $statusRefund = (string) (
                    $item['status_refund'] ?? ''
                );

                $keteranganRefund = trim(
                    (string) ($item['catatan_refund'] ?? '')
                );

                $labelRefund = match ($statusRefund) {
                    'diproses' => 'Refund Diproses',
                    'berhasil' => 'Refund Berhasil',
                    'ditolak' => 'Refund Ditolak',
                    default => 'Belum Diproses',
                };

                $kelasRefund = match ($statusRefund) {
                    'berhasil' => 'confirmed',
                    'diproses' => 'active',
                    'ditolak' => 'rejected',
                    default => 'waiting',
                };

                $statusPengajuan = (string) (
                    $item['status_pengajuan'] ?? ''
                );

                $alasanPembatalan = trim(
                    (string) ($item['alasan_user'] ?? '')
                );

                $catatanPembatalan = trim(
                    (string) ($item['catatan_staff'] ?? '')
                );

                $waktuDibuat = strtotime(
                    (string) ($item['dibuat_pada'] ?? '')
                );

                $batasPembatalan = $waktuDibuat
                    ? $waktuDibuat + (30 * 60)
                    : 0;

                $sisaWaktuPembatalan = $batasPembatalan - time();

                $dalamBatasPembatalan =
                    $waktuDibuat > 0
                    && $sisaWaktuPembatalan > 0;

                $statusBisaDibatalkan =
                    $statusReservasiSaatIni === 'menunggu_persetujuan';

                $pengajuanSudahAktif = in_array(
                    $statusPengajuan,
                    ['pending', 'approved'],
                    true
                );

                $bisaAjukanPembatalan =
                    $dalamBatasPembatalan
                    && $statusBisaDibatalkan
                    && !$pengajuanSudahAktif;
                ?>

                <article class="booking-card">

                    <header class="booking-header">

                        <div>
                            <div class="booking-code">
                                <?= reservasiEscape(
                                    $item['kode_booking']
                                ) ?>
                            </div>

                            <div class="booking-created">
                                Dibuat pada
                                <?= reservasiTanggal(
                                    $item['dibuat_pada']
                                ) ?>
                            </div>
                        </div>

                        <span class="status <?= reservasiEscape($kelasStatus) ?>">
                            <?= reservasiEscape($labelStatus) ?>
                        </span>

                    </header>

                    <div class="booking-content">

                        <!-- INFORMASI RESERVASI -->

                        <div class="booking-info">

                            <div>
                                <span class="info-label">
                                    Mulai sewa
                                </span>

                                <strong class="info-value">
                                    <?= reservasiTanggal(
                                        $item['tanggal_mulai']
                                    ) ?>
                                </strong>
                            </div>

                            <div>
                                <span class="info-label">
                                    Akhir sewa
                                </span>

                                <strong class="info-value">
                                    <?= reservasiTanggal(
                                        $item['tanggal_akhir']
                                    ) ?>
                                </strong>
                            </div>

                            <div>
                                <span class="info-label">
                                    Total biaya
                                </span>

                                <strong class="info-value">
                                    <?= reservasiRupiah(
                                        $item['total_sewa']
                                    ) ?>
                                </strong>
                            </div>

                        </div>

                        <!-- DETAIL BARANG -->

                        <h2 class="items-title">
                            Barang dan paket yang dipesan
                        </h2>

                        <div class="item-list">

                            <?php if (empty($item['detail_item'])): ?>

                                <p>
                                    Detail item belum tersedia.
                                </p>

                            <?php else: ?>

                                <?php foreach ($item['detail_item'] as $detail): ?>

                                    <div class="item-row">

                                        <div>
                                            <div class="item-name">
                                                <?= reservasiEscape(
                                                    $detail['nama_item_saat_pesan']
                                                ) ?>
                                            </div>

                                            <div class="item-sub">
                                                <?= (int) $detail['jumlah'] ?>
                                                item ×
                                                <?= reservasiRupiah(
                                                    $detail['tarif_harian_saat_pesan']
                                                ) ?>/hari
                                            </div>
                                        </div>

                                        <div class="item-price">
                                            <?= reservasiRupiah(
                                                $detail['subtotal']
                                            ) ?>
                                        </div>

                                    </div>

                                <?php endforeach; ?>

                            <?php endif; ?>

                        </div>

                        <!-- TOTAL -->

                        <div class="booking-total">
                            <span>Total reservasi</span>

                            <span>
                                <?= reservasiRupiah(
                                    $item['total_sewa']
                                ) ?>
                            </span>
                        </div>

                        <!-- PEMBAYARAN QRIS DAN REFUND -->

                        <div class="payment-panel">

                            <div class="payment-heading">

                                <strong>
                                    Pembayaran QRIS
                                </strong>

                                <span class="status <?= $sudahBayar ? 'confirmed' : 'waiting' ?>">

                                    <?php if ($sudahBayar): ?>

                                        Pembayaran Berhasil

                                    <?php elseif ($statusBayar === 'menunggu'): ?>

                                        Menunggu Pembayaran

                                    <?php else: ?>

                                        Belum Ada Pembayaran

                                    <?php endif; ?>

                                </span>

                            </div>

                            <!-- KETERANGAN PEMBAYARAN -->

                            <p class="payment-description">

                                <?php if ($reservasiDitolak): ?>

                                    Reservasi ini ditolak oleh admin.

                                    <?php if ($sudahBayar): ?>

                                        Pembayaran kamu sudah tercatat.
                                        Silakan lihat informasi refund
                                        di bawah.

                                    <?php else: ?>

                                        Reservasi ditolak dan tidak ada
                                        pembayaran yang perlu dikembalikan.

                                    <?php endif; ?>

                                <?php elseif ($reservasiDibatalkan): ?>

                                    Reservasi ini telah dibatalkan.

                                <?php elseif ($sudahBayar): ?>

                                    Pembayaran telah dikonfirmasi.
                                    Status reservasi tetap mengikuti
                                    proses persetujuan admin.

                                <?php elseif ($statusBayar === 'menunggu'): ?>

                                    Selesaikan pembayaran QRIS untuk
                                    melanjutkan proses reservasi.

                                <?php else: ?>

                                    Informasi pembayaran belum tersedia.
                                    Silakan hubungi admin CAMPORA.

                                <?php endif; ?>

                            </p>

                            <!-- INFORMASI REFUND -->

                            <?php if (($reservasiDitolak || $reservasiDibatalkan) && $sudahBayar): ?>

                                <section
                                    class="refund-panel"
                                    aria-label="Informasi refund"
                                >

                                    <h3 class="refund-title">
                                        Informasi Refund
                                    </h3>

                                    <div class="refund-row">
                                        <span>
                                            Jumlah dana
                                        </span>

                                        <strong>
                                            <?= reservasiRupiah(
                                                $item['nominal_refund']
                                                ?? $item['nominal_pembayaran']
                                                ?? $item['total_sewa']
                                            ) ?>
                                        </strong>
                                    </div>

                                    <div class="refund-row">
                                        <span>
                                            Status refund
                                        </span>

                                        <span class="status <?= reservasiEscape($kelasRefund) ?>">
                                            <?= reservasiEscape($labelRefund) ?>
                                        </span>
                                    </div>

                                    <p class="refund-note">

                                        <?php if ($statusRefund === 'berhasil'): ?>

                                            Refund simulasi telah dikonfirmasi
                                            berhasil oleh admin.

                                        <?php elseif ($statusRefund === 'diproses'): ?>

                                            Dana sedang dalam proses
                                            pengembalian oleh admin.

                                        <?php elseif ($statusRefund === 'ditolak'): ?>

                                            Pengajuan refund ditolak oleh admin.
                                            Silakan baca catatan admin di bawah
                                            jika tersedia.

                                        <?php else: ?>

                                            Data refund belum tersedia.
                                            Silakan hubungi admin CAMPORA
                                            untuk informasi pengembalian dana.

                                        <?php endif; ?>

                                        <?php if ($keteranganRefund !== ''): ?>

                                            <br><br>

                                            <strong>
                                                Catatan admin:
                                            </strong>

                                            <?= reservasiEscape(
                                                $keteranganRefund
                                            ) ?>

                                        <?php endif; ?>

                                    </p>

                                    <?php if ($statusRefund === 'berhasil'): ?>
                                        <?php
                                        $waktuRefund = !empty($item['diselesaikan_pada'])
                                            ? strtotime((string) $item['diselesaikan_pada'])
                                            : false;
                                        $catatanKonfirmasi = trim(
                                            (string) ($item['catatan_konfirmasi'] ?? '')
                                        );
                                        ?>

                                        <?php if ($waktuRefund !== false): ?>
                                            <div class="refund-row">
                                                <span>Refund selesai pada</span>
                                                <strong><?= reservasiEscape(date('d/m/Y H:i', $waktuRefund)) ?> WIB</strong>
                                            </div>
                                        <?php endif; ?>

                                        <?php if ($catatanKonfirmasi !== ''): ?>
                                            <p class="refund-note">
                                                <strong>Catatan konfirmasi:</strong><br>
                                                <?= nl2br(reservasiEscape($catatanKonfirmasi)) ?>
                                            </p>
                                        <?php endif; ?>

                                        <?php if ((int) ($item['ada_bukti_refund'] ?? 0) === 1
                                            && (int) ($item['id_refund'] ?? 0) > 0): ?>
                                            <a class="payment-action"
                                               href="../../akun/bukti_refund.php?id=<?= (int) $item['id_refund'] ?>"
                                               target="_blank" rel="noopener noreferrer">
                                                Lihat Bukti Refund ↗
                                            </a>
                                            <p class="refund-note">Bukti pengembalian dana simulasi. Dibuka di tab baru.</p>
                                        <?php else: ?>
                                            <p class="refund-note">Bukti refund belum tersedia. Silakan hubungi admin CAMPORA.</p>
                                        <?php endif; ?>
                                    <?php endif; ?>

                                </section>

                            <?php endif; ?>

                            <!-- TOMBOL LANJUT PEMBAYARAN -->

                            <?php
                            if (
                                !$sudahBayar
                                && !$reservasiTidakAktif
                                && $statusBayar === 'menunggu'
                            ):
                            ?>

                                <a
                                    class="payment-action"
                                    href="qris.php?id=<?= (int) $item['id_reservasi'] ?>"
                                >
                                    Lanjutkan Pembayaran
                                </a>

                            <?php endif; ?>

                            <!-- PENGAJUAN PEMBATALAN -->

                            <section
                                class="cancel-panel"
                                aria-label="Pengajuan pembatalan"
                            >

                                <h3 class="cancel-title">
                                    Pembatalan Reservasi
                                </h3>

                                <?php if ($statusPengajuan === 'pending'): ?>

                                    <p class="cancel-description">
                                        Pengajuan pembatalan kamu sedang menunggu
                                        keputusan admin.
                                    </p>

                                <?php elseif ($statusPengajuan === 'approved'): ?>

                                    <p class="cancel-description">
                                        Pengajuan pembatalan kamu telah disetujui.

                                        <?php if ($sudahBayar): ?>

                                            Informasi refund akan ditampilkan
                                            pada bagian refund jika sudah dibuat.

                                        <?php endif; ?>
                                    </p>

                                <?php elseif ($statusPengajuan === 'rejected'): ?>

                                    <p class="cancel-description">
                                        Pengajuan pembatalan kamu ditolak admin.

                                        <?php if ($catatanPembatalan !== ''): ?>

                                            <br>

                                            <strong>
                                                Catatan admin:
                                            </strong>

                                            <?= reservasiEscape(
                                                $catatanPembatalan
                                            ) ?>

                                        <?php endif; ?>
                                    </p>

                                <?php elseif ($bisaAjukanPembatalan): ?>

                                    <p class="cancel-description">
                                        Kamu dapat mengajukan pembatalan dalam
                                        30 menit setelah reservasi dibuat.
                                        Pengajuan akan ditinjau oleh admin.
                                    </p>

                                    <!-- FORM TANPA confirm() BAWAAN -->

                                    <form
                                        method="post"
                                        action="ajukan_pembatalan.php"
                                        class="cancel-form"
                                    >

                                        <input
                                            type="hidden"
                                            name="id_reservasi"
                                            value="<?= (int) $item['id_reservasi'] ?>"
                                        >

                                        <button
                                            class="cancel-action"
                                            type="submit"
                                        >
                                            Ajukan Pembatalan
                                        </button>

                                    </form>

                                <?php elseif ($statusBisaDibatalkan && !$dalamBatasPembatalan): ?>

                                    <p class="cancel-description">
                                        Batas pengajuan pembatalan 30 menit
                                        setelah reservasi dibuat telah berakhir.
                                    </p>

                                <?php else: ?>

                                    <p class="cancel-description">
                                        Reservasi ini tidak dapat diajukan
                                        pembatalan melalui halaman ini.
                                    </p>

                                <?php endif; ?>

                            </section>

                        </div>

                    </div>

                </article>

            <?php endforeach; ?>

        </div>

    <?php endif; ?>

</main>

<!-- =========================
     CUSTOM MODAL KONFIRMASI
========================= -->

<div
    class="modal-overlay"
    id="cancelModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="cancelModalTitle"
    aria-describedby="cancelModalDescription"
>
    <div class="cancel-modal">

        <!-- ICON DAN JUDUL SEJAJAR -->

        <div class="modal-heading">

            <div class="modal-icon" aria-hidden="true">
                !
            </div>

            <h2 id="cancelModalTitle">
                Ajukan Pembatalan?
            </h2>

        </div>

        <p id="cancelModalDescription">
            Kamu yakin ingin mengajukan pembatalan reservasi ini?
            Pengajuan akan dikirim ke admin untuk ditinjau.
        </p>

        <div class="modal-warning">
            <strong>Perhatian:</strong>
            Pengajuan pembatalan tidak langsung membatalkan reservasi.
            Admin akan memeriksa dan memberikan keputusan terlebih dahulu.
        </div>

        <div class="modal-actions">

            <button
                type="button"
                class="modal-button modal-cancel"
                id="cancelModalClose"
            >
                Tidak, Kembali
            </button>

            <button
                type="button"
                class="modal-button modal-confirm"
                id="cancelModalConfirm"
            >
                Ya, Ajukan
            </button>

        </div>

    </div>
</div>

<script>
(() => {
    const modal = document.getElementById('cancelModal');
    const closeButton = document.getElementById('cancelModalClose');
    const confirmButton = document.getElementById('cancelModalConfirm');

    if (!modal || !closeButton || !confirmButton) {
        return;
    }

    let activeForm = null;

    /*
     * Buka custom modal ketika form pembatalan dikirim.
     * Tidak menggunakan confirm() bawaan browser.
     */
    document.querySelectorAll('.cancel-form').forEach((form) => {
        form.addEventListener('submit', (event) => {
            event.preventDefault();

            activeForm = form;

            modal.classList.add('show');
            document.body.classList.add('modal-open');

            closeButton.focus();
        });
    });

    /*
     * Tutup modal.
     */
    function closeModal() {
        modal.classList.remove('show');
        document.body.classList.remove('modal-open');

        activeForm = null;
    }

    closeButton.addEventListener('click', closeModal);

    /*
     * Klik area gelap di luar modal untuk menutup.
     */
    modal.addEventListener('click', (event) => {
        if (event.target === modal) {
            closeModal();
        }
    });

    /*
     * Konfirmasi pengajuan.
     * Form dikirim ke ajukan_pembatalan.php.
     */
    confirmButton.addEventListener('click', () => {
        if (!activeForm) {
            return;
        }

        confirmButton.disabled = true;
        closeButton.disabled = true;

        confirmButton.textContent = 'Mengirim...';

        activeForm.submit();
    });

    /*
     * Tombol Escape untuk menutup modal.
     */
    document.addEventListener('keydown', (event) => {
        if (
            event.key === 'Escape'
            && modal.classList.contains('show')
        ) {
            closeModal();
        }
    });
})();
</script>

<?php
require_once dirname(__DIR__, 2) . '/includes/user/footer.php';
?>