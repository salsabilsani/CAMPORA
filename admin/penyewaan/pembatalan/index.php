<?php
declare(strict_types=1);

require_once __DIR__ . '/_fungsi.php';

$token = $_SESSION['csrf_pembatalan'];

// Menentukan tab awal dari URL atau session.

$tabAwal = $_GET['tab']
    ?? $_SESSION['tab_refund_admin']
    ?? 'menunggu';

unset($_SESSION['tab_refund_admin']);

if (
    !is_string($tabAwal)
    || !in_array(
        $tabAwal,
        [
            'menunggu',
            'riwayat',
            'refund_pending',
            'refund'
        ],
        true
    )
) {
    $tabAwal = 'menunggu';
}

// ==================================================
// NOTIFIKASI
// ==================================================

$pesanBerhasil = $_SESSION['pembatalan_berhasil'] ?? '';
$pesanError = $_SESSION['pembatalan_error'] ?? '';

unset(
    $_SESSION['pembatalan_berhasil'],
    $_SESSION['pembatalan_error']
);

// ==================================================
// DATA PENGAJUAN PEMBATALAN
// ==================================================

$sqlPengajuan = "
    SELECT
        pg.id_pengajuan,
        pg.id_reservasi,
        pg.alasan_user,
        pg.diajukan_pada,
        pg.status_pengajuan,
        pg.diproses_pada,
        pg.catatan_staff,

        r.kode_booking,
        r.nama_kontak,
        r.telepon_kontak,
        r.dibuat_pada,
        r.tanggal_mulai,
        r.tanggal_akhir,
        r.batas_kembali,
        r.status_reservasi,
        r.diambil_pada,

        p.id_pembayaran,
        p.nominal,
        p.status_pembayaran,

        f.id_refund,

        petugas.nama AS nama_petugas

    FROM pengajuan_pembatalan AS pg

    INNER JOIN reservasi AS r
        ON r.id_reservasi = pg.id_reservasi

    LEFT JOIN pembayaran AS p
        ON p.id_reservasi = r.id_reservasi

    LEFT JOIN refund AS f
        ON f.id_pembayaran = p.id_pembayaran

    LEFT JOIN pengguna AS petugas
        ON petugas.id_pengguna = pg.diproses_oleh

    ORDER BY
        pg.diajukan_pada ASC,
        pg.id_pengajuan ASC
";

$menunggu = [];
$riwayat = [];

$jumlahDiterima = 0;
$jumlahDitolak = 0;

$sekarang = new DateTimeImmutable();

foreach (
    $koneksi->query($sqlPengajuan)
        ->fetch_all(MYSQLI_ASSOC) as $baris
) {

    $dibuat = new DateTimeImmutable(
        $baris['dibuat_pada']
    );

    $diajukan = new DateTimeImmutable(
        $baris['diajukan_pada']
    );

    $selisih =
        $diajukan->getTimestamp()
        - $dibuat->getTimestamp();

    $baris['selisih_detik'] = $selisih;

    $baris['valid_waktu'] =
        $selisih >= 0
        && $selisih <= 1800
        && $diajukan <= $sekarang;

    $baris['boleh_terima'] =
        $baris['valid_waktu']

        && in_array(
            $baris['status_reservasi'],
            ['menunggu_persetujuan', 'confirmed'],
            true
        )

        && $baris['diambil_pada'] === null

        && $baris['id_refund'] === null

        && (
            $baris['id_pembayaran'] === null
            || $baris['status_pembayaran'] === 'berhasil'
        );

    if ($baris['status_pengajuan'] === 'pending') {

        $menunggu[] = $baris;

    } else {

        $riwayat[] = $baris;

        if ($baris['status_pengajuan'] === 'approved') {
            $jumlahDiterima++;
        } elseif (
            $baris['status_pengajuan'] === 'rejected'
        ) {
            $jumlahDitolak++;
        }
    }
}

$riwayat = array_reverse($riwayat);

// ==================================================
// DETAIL BARANG PESANAN
// ==================================================

$sqlItem = "
    SELECT
        d.id_reservasi,
        d.nama_item_saat_pesan,
        d.jumlah,
        d.subtotal

    FROM detail_reservasi AS d

    WHERE EXISTS (
        SELECT 1
        FROM pengajuan_pembatalan AS pg
        WHERE pg.id_reservasi = d.id_reservasi
    )

    ORDER BY
        d.id_reservasi,
        d.id_detail
";

$itemPerPesanan = [];

foreach (
    $koneksi->query($sqlItem)
        ->fetch_all(MYSQLI_ASSOC) as $item
) {

    $itemPerPesanan[
        (int) $item['id_reservasi']
    ][] = $item;
}

// ==================================================
// DATA REFUND
// ==================================================

$sqlRefund = "
    SELECT
        f.id_refund,
        f.nominal AS nominal_refund,
        f.sumber_refund,
        f.diproses_pada,
        f.catatan_administrasi,
        f.status_refund,
        f.bukti_refund,
        f.diselesaikan_pada,
        f.catatan_konfirmasi,

        konfirmasi.nama AS nama_konfirmasi,

        p.nominal AS nominal_pembayaran,

        r.kode_booking,
        r.nama_kontak,

        petugas.nama AS nama_petugas

    FROM refund AS f

    INNER JOIN pembayaran AS p
        ON p.id_pembayaran = f.id_pembayaran

    INNER JOIN reservasi AS r
        ON r.id_reservasi = p.id_reservasi

    INNER JOIN pengguna AS petugas
        ON petugas.id_pengguna = f.diproses_oleh

    LEFT JOIN pengguna AS konfirmasi
        ON konfirmasi.id_pengguna = f.dikonfirmasi_oleh

    ORDER BY
        f.diproses_pada DESC,
        f.id_refund DESC
";

$daftarRefund = $koneksi->query($sqlRefund)
    ->fetch_all(MYSQLI_ASSOC);

$totalRefund = 0;

foreach ($daftarRefund as $refund) {
    $totalRefund += (int) $refund['nominal_refund'];
}

$refundPending = array_values(
    array_filter(
        $daftarRefund,
        static fn($r) =>
            $r['status_refund'] === 'diproses'
    )
);

$refundFinal = array_values(
    array_filter(
        $daftarRefund,
        static fn($r) =>
            $r['status_refund'] !== 'diproses'
    )
);

$totalRefundBerhasil = array_sum(
    array_map(
        static fn($r) =>
            $r['status_refund'] === 'berhasil'
                ? (int) $r['nominal_refund']
                : 0,
        $refundFinal
    )
);

$labelSumber = [
    'penolakan_admin' => 'Penolakan admin',
    'pembatalan_user' => 'Pembatalan penyewa',
];

$kelompok = [
    'menunggu' => $menunggu,
    'riwayat' => $riwayat,
];
?>

<!DOCTYPE html>
<html lang="id">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1">

    <title>Pembatalan &amp; Refund | CAMPORA</title>

    <style>

        * {
            box-sizing: border-box;
        }

        [hidden] {
            display: none !important;
        }

        body {
            margin: 0;
            background: #f5efe9;
            color: #172636;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .cancel-layout {
            display: flex;
            min-height: 100vh;
        }

        .cancel-content {
            flex: 1;
            min-width: 0;
            display: flex;
            flex-direction: column;
        }

        .cancel-main {
            flex: 1;
            width: 100%;
            max-width: 1600px;
            margin: 0 auto;

            padding:
                clamp(32px, 5vw, 76px)
                clamp(20px, 4vw, 64px)
                88px;
        }

        .cancel-main h1 {
            margin: 0;
            font-size: clamp(32px, 3.2vw, 48px);
            line-height: 1.15;
        }

        .cancel-summary {
            margin: 12px 0 24px;
            color: #66564c;
            line-height: 1.7;
        }

        /* NOTIFIKASI */

        .cancel-notice {
            padding: 16px 20px;
            margin-bottom: 18px;
            border-radius: 14px;
            line-height: 1.6;
        }

        .cancel-notice.success {
            background: #e0efe7;
            color: #215a47;
        }

        .cancel-notice.error {
            background: #f9e0e5;
            color: #a82240;
        }

        .cancel-notice.info {
            background: #f7ead7;
            color: #785329;
        }

        /* TAB DAN TOMBOL */

        .cancel-tabs {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 20px;
        }

        .cancel-button {
            padding: 10px 16px;
            border: 1px solid #ddbdcc;
            border-radius: 999px;

            background: #f2e4db;
            color: #90315f;

            font: inherit;
            font-size: .9rem;
            font-weight: 700;
            cursor: pointer;
            white-space: nowrap;
        }

        .cancel-tabs [aria-selected="true"] {
            background: #ff7ba5;
            border-color: #ff7ba5;
            color: #172636;
        }

        .cancel-button.accept {
            background: #e0efe7;
            border-color: #9bcbb9;
            color: #215a47;
        }

        .cancel-button.reject {
            background: #b92035;
            border-color: #b92035;
            color: white;
        }

        .cancel-button:disabled {
            opacity: .5;
            cursor: not-allowed;
        }

        /* PANEL DAN FILTER */

        .cancel-panel {
            overflow: hidden;
            border: 1px solid #e8cdbb;
            border-radius: 20px;
            background: #fffaf5;
        }

        .cancel-filters {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 18px;
            padding: 24px;
        }

        .cancel-label {
            display: block;
            margin-bottom: 8px;
            font-weight: 700;
        }

        .cancel-input,
        .cancel-select,
        .cancel-textarea {
            width: 100%;
            padding: 11px 14px;
            border: 1px solid #ceab97;
            border-radius: 12px;
            background: #fffdf9;
            color: #172636;
            font: inherit;
        }

        .cancel-textarea {
            min-height: 100px;
            resize: vertical;
        }

        .cancel-input:focus-visible,
        .cancel-select:focus-visible,
        .cancel-textarea:focus-visible,
        .cancel-button:focus-visible {
            outline: 2px solid #90315f;
            outline-offset: 3px;
        }

        /* TABEL */

        .cancel-table-wrap {
            overflow-x: auto;
        }

        .cancel-table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
        }

        .cancel-table th,
        .cancel-table td {
            padding: 16px;
            vertical-align: middle;
        }

        .cancel-table th {
            background: #f2e6da;
            font-size: .92rem;
            white-space: nowrap;
        }

        .cancel-table td {
            border-top: 1px solid #ead9cf;
        }

        .cancel-muted {
            display: block;
            margin-top: 6px;
            color: #756156;
            font-size: .88rem;
            line-height: 1.6;
        }

        .cancel-badge {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 999px;
            background: #f7ead7;
            color: #80501b;
            font-size: .85rem;
            font-weight: 700;
        }

        .cancel-badge.good {
            background: #e0efe7;
            color: #215a47;
        }

        .cancel-badge.bad {
            background: #f9e0e5;
            color: #a82240;
        }

        /* DETAIL TRANSAKSI */

        .cancel-detail {
            background: #fcf5ee;
        }

        .cancel-detail h2 {
            margin: 4px 0 16px;
            font-size: 1.15rem;
        }

        .cancel-grid {
            display: grid;

            grid-template-columns:
                repeat(3, minmax(0, 1fr));

            gap: 18px;
            margin-bottom: 18px;
        }

        .cancel-fact {
            padding: 14px;
            border: 1px solid #ead9cf;
            border-radius: 12px;
            background: #fffaf5;
            line-height: 1.6;
        }

        .cancel-fact span {
            display: block;
            margin-bottom: 6px;
            color: #756156;
            font-size: .88rem;
        }

        .cancel-note {
            padding: 14px 16px;
            margin: 12px 0 18px;
            border: 1px solid #ead9cf;
            border-radius: 12px;
            background: #fffaf5;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            line-height: 1.6;
        }

        .cancel-items {
            padding-left: 22px;
            line-height: 1.8;
        }

        .cancel-actions {
            display: flex;
            flex-wrap: wrap;
            justify-content: flex-end;
            gap: 10px;
            margin-top: 18px;
        }

        .cancel-empty {
            padding: 30px 20px !important;
            text-align: center;
            color: #66564c;
        }

        /* MODAL KONFIRMASI */

        .cancel-modal-overlay {
            position: fixed;
            inset: 0;
            z-index: 99999;

            display: flex;
            align-items: center;
            justify-content: center;

            padding: 20px;

            background: rgba(23, 38, 54, .58);
        }

        .cancel-modal-overlay[hidden] {
            display: none !important;
        }

        .cancel-modal {
            width: 100%;
            max-width: 460px;
            padding: 28px;
            border: 1px solid #ead8ca;
            border-radius: 22px;
            background: #fffaf6;
            color: #172636;

            box-shadow:
                0 20px 60px rgba(23, 38, 54, .22);

            animation: cancelModalIn .18s ease-out;
        }

        .cancel-modal h2 {
            margin: 0 0 14px;
            color: #172636;
            font-size: 24px;
            line-height: 1.3;
        }

        .cancel-modal-message {
            margin: 0;
            color: #66564c;
            font-size: 15px;
            line-height: 1.7;
            overflow-wrap: anywhere;
        }

        .cancel-modal-amount {
            margin: 12px 0 0;
            color: #90315f;
            font-size: 25px;
            font-weight: 800;
        }

        .cancel-modal-actions {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            margin-top: 26px;
        }

        .cancel-modal-actions button {
            min-height: 44px;
            padding: 10px 18px;
            border: 1px solid #ddbdcc;
            border-radius: 999px;
            background: #f2e4db;
            color: #90315f;
            font: inherit;
            font-weight: 700;
            cursor: pointer;
        }

        .cancel-modal-actions .cancel-modal-confirm {
            border-color: #ff7ba5;
            background: #ff7ba5;
            color: #172636;
        }

        .cancel-modal-actions button:hover {
            filter: brightness(.97);
        }

        @keyframes cancelModalIn {
            from {
                opacity: 0;
                transform: translateY(8px) scale(.98);
            }

            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        /* FORM REFUND */

        .refund-form {
            display: grid;
            gap: 10px;
            margin-top: 20px;
            padding: 18px;
            border: 1px solid #ead9cf;
            border-radius: 14px;
            background: #fffaf5;
        }

        .refund-form .cancel-label {
            margin: 6px 0 0;
        }

        .refund-form .cancel-button {
            justify-self: start;
            text-decoration: none;
        }

        .refund-form .cancel-button.accept {
            background: #ff7ba5;
            color: #172636;
            border-color: #ff7ba5;
        }

        .refund-check {
            display: flex;
            gap: 10px;
            align-items: flex-start;
            line-height: 1.5;
        }

        .refund-check input {
            accent-color: #732553;
            width: 18px;
            height: 18px;
            flex-shrink: 0;
        }

        /* RESPONSIVE */

        @media (max-width: 760px) {

            .cancel-layout {
                flex-direction: column;
            }

            .cancel-main {
                padding: 24px 14px 80px;
            }

            .cancel-filters,
            .cancel-grid {
                grid-template-columns: 1fr;
            }

            .cancel-table th,
            .cancel-table td {
                padding: 12px;
            }
        }

        @media (max-width: 480px) {

            .cancel-modal {
                padding: 22px;
            }

            .cancel-modal-actions {
                flex-direction: column-reverse;
            }

            .cancel-modal-actions button {
                width: 100%;
            }
        }

    </style>

</head>

<body>

<div class="campora-admin-layout cancel-layout">

    <?php require $root . '/includes/admin/sidebar.php'; ?>

    <div class="cancel-content">

        <main class="cancel-main">

            <h1>Pembatalan &amp; refund</h1>

            <p class="cancel-summary">

                <?= count($menunggu) ?> menunggu keputusan

                · <?= $jumlahDiterima ?> diterima

                · <?= $jumlahDitolak ?> ditolak

                <br>

                Total refund tercatat:

                <strong>
                    <?= pbRupiah($totalRefund) ?>
                </strong>

                · Refund berhasil:

                <strong>
                    <?= pbRupiah($totalRefundBerhasil) ?>
                </strong>

            </p>

            <!-- NOTIFIKASI -->

            <?php if ($pesanBerhasil !== ''): ?>

                <div
                    class="cancel-notice success"
                    role="status"
                >
                    <?= pbEscape($pesanBerhasil) ?>
                </div>

            <?php endif; ?>

            <?php if ($pesanError !== ''): ?>

                <div
                    class="cancel-notice error"
                    role="alert"
                >
                    <?= pbEscape($pesanError) ?>
                </div>

            <?php endif; ?>

            <!-- EMPAT TAB -->

            <div
                class="cancel-tabs"
                role="tablist"
                aria-label="Pembatalan dan refund"
            >

                <button
                    type="button"
                    class="cancel-button"
                    role="tab"
                    id="tab-menunggu"
                    data-tab="menunggu"
                    aria-selected="true"
                    aria-controls="panel-menunggu"
                >
                    Menunggu keputusan
                    (<?= count($menunggu) ?>)
                </button>

                <button
                    type="button"
                    class="cancel-button"
                    role="tab"
                    id="tab-riwayat"
                    data-tab="riwayat"
                    aria-selected="false"
                    aria-controls="panel-riwayat"
                    tabindex="-1"
                >
                    Riwayat pengajuan
                    (<?= count($riwayat) ?>)
                </button>

                <button
                    type="button"
                    class="cancel-button"
                    role="tab"
                    id="tab-refund_pending"
                    data-tab="refund_pending"
                    aria-selected="false"
                    aria-controls="panel-refund_pending"
                    tabindex="-1"
                >
                    Menunggu refund
                    (<?= count($refundPending) ?>)
                </button>

                <button
                    type="button"
                    class="cancel-button"
                    role="tab"
                    id="tab-refund"
                    data-tab="refund"
                    aria-selected="false"
                    aria-controls="panel-refund"
                    tabindex="-1"
                >
                    Riwayat refund
                    (<?= count($refundFinal) ?>)
                </button>

            </div>

            <section class="cancel-panel">

                <!-- PENCARIAN DAN FILTER -->

                <div class="cancel-filters">

                    <div>

                        <label
                            class="cancel-label"
                            for="cari-pembatalan"
                        >
                            Cari data
                        </label>

                        <input
                            class="cancel-input"
                            type="search"
                            id="cari-pembatalan"
                            placeholder="Kode pesanan atau nama penyewa"
                        >

                    </div>

                    <div id="bungkus-status" hidden>

                        <label
                            class="cancel-label"
                            for="filter-status"
                        >
                            Keputusan
                        </label>

                        <select
                            class="cancel-select"
                            id="filter-status"
                        >

                            <option value="">
                                Semua keputusan
                            </option>

                            <option value="approved">
                                Diterima
                            </option>

                            <option value="rejected">
                                Ditolak
                            </option>

                        </select>

                    </div>

                    <div id="bungkus-sumber" hidden>

                        <label
                            class="cancel-label"
                            for="filter-sumber"
                        >
                            Sumber refund
                        </label>

                        <select
                            class="cancel-select"
                            id="filter-sumber"
                        >

                            <option value="">
                                Semua sumber
                            </option>

                            <option value="penolakan_admin">
                                Penolakan admin
                            </option>

                            <option value="pembatalan_user">
                                Pembatalan penyewa
                            </option>

                        </select>

                    </div>

                </div>

                <!-- PENGAJUAN PEMBATALAN -->

                <?php foreach (
                    $kelompok as $namaPanel => $daftar
                ): ?>

                    <div
                        id="panel-<?= pbEscape($namaPanel) ?>"
                        role="tabpanel"
                        aria-labelledby="tab-<?= pbEscape($namaPanel) ?>"
                        data-panel="<?= pbEscape($namaPanel) ?>"
                        <?= $namaPanel !== 'menunggu'
                            ? 'hidden'
                            : '' ?>
                    >

                        <div class="cancel-table-wrap">

                            <table class="cancel-table">

                                <thead>

                                    <tr>
                                        <th>Kode pesanan</th>
                                        <th>Penyewa</th>
                                        <th>Diajukan</th>

                                        <th>
                                            <?= $namaPanel === 'menunggu'
                                                ? 'Status pesanan'
                                                : 'Keputusan' ?>
                                        </th>

                                        <th>Pembayaran</th>
                                        <th>Aksi</th>
                                    </tr>

                                </thead>

                                <tbody>

                                <?php foreach ($daftar as $pengajuan): ?>

                                    <?php

                                    $id =
                                        (int) $pengajuan['id_pengajuan'];

                                    $idReservasi =
                                        (int) $pengajuan['id_reservasi'];

                                    $detailId = 'pengajuan-' . $id;

                                    $pending =
                                        $pengajuan['status_pengajuan']
                                        === 'pending';

                                    $dibayar =
                                        $pengajuan['id_pembayaran'] !== null

                                        && $pengajuan['status_pembayaran']
                                            === 'berhasil';

                                    $labelStatus = $pending
                                        ? pbLabelStatus(
                                            $pengajuan['status_reservasi']
                                        )
                                        : pbLabelStatus(
                                            $pengajuan['status_pengajuan']
                                        );

                                    $kelasStatus = '';

                                    if (!$pending) {

                                        $kelasStatus =
                                            $pengajuan['status_pengajuan']
                                            === 'approved'
                                                ? 'good'
                                                : 'bad';
                                    }

                                    $selisih =
                                        (int) $pengajuan['selisih_detik'];

                                    ?>

                                    <tr
                                        data-baris

                                        data-cari="<?= pbEscape(
                                            $pengajuan['kode_booking']
                                            . ' '
                                            . $pengajuan['nama_kontak']
                                        ) ?>"

                                        data-filter="<?= pbEscape(
                                            $pengajuan['status_pengajuan']
                                        ) ?>"

                                        data-detail="<?= pbEscape($detailId) ?>"
                                    >

                                        <td>
                                            <strong>
                                                <?= pbEscape(
                                                    $pengajuan['kode_booking']
                                                ) ?>
                                            </strong>
                                        </td>

                                        <td>
                                            <?= pbEscape(
                                                $pengajuan['nama_kontak']
                                            ) ?>
                                        </td>

                                        <td>
                                            <?= pbEscape(pbTanggal(
                                                $pengajuan['diajukan_pada']
                                            )) ?>
                                        </td>

                                        <td>

                                            <span class="cancel-badge <?= $kelasStatus ?>">

                                                <?= pbEscape($labelStatus) ?>

                                            </span>

                                        </td>

                                        <td>

                                            <?= $dibayar
                                                ? pbRupiah(
                                                    $pengajuan['nominal']
                                                )
                                                : 'Belum ada pembayaran berhasil' ?>

                                        </td>

                                        <td>

                                            <button
                                                type="button"
                                                class="cancel-button"
                                                data-toggle="<?= pbEscape($detailId) ?>"
                                                aria-expanded="false"
                                                aria-controls="<?= pbEscape($detailId) ?>"
                                            >
                                                Detail
                                            </button>

                                        </td>

                                    </tr>

                                    <!-- DETAIL PENGAJUAN -->

                                    <tr
                                        id="<?= pbEscape($detailId) ?>"
                                        hidden
                                    >

                                        <td
                                            colspan="6"
                                            class="cancel-detail"
                                        >

                                            <h2>
                                                Pengajuan
                                                <?= pbEscape(
                                                    $pengajuan['kode_booking']
                                                ) ?>
                                            </h2>

                                            <div class="cancel-grid">

                                                <div class="cancel-fact">

                                                    <span>
                                                        Pesanan dibuat
                                                    </span>

                                                    <?= pbEscape(pbTanggal(
                                                        $pengajuan['dibuat_pada']
                                                    )) ?>

                                                </div>

                                                <div class="cancel-fact">

                                                    <span>
                                                        Selisih waktu pengajuan
                                                    </span>

                                                    <?php if ($selisih >= 0): ?>

                                                        <?= intdiv($selisih, 60) ?>
                                                        menit

                                                        <?= $selisih % 60 ?>
                                                        detik

                                                    <?php else: ?>

                                                        Waktu pengajuan tidak valid

                                                    <?php endif; ?>

                                                    <small class="cancel-muted">

                                                        <?= $pengajuan['valid_waktu']
                                                            ? 'Memenuhi batas 30 menit.'
                                                            : 'Tidak memenuhi ketentuan waktu pengajuan.' ?>

                                                    </small>

                                                </div>

                                                <div class="cancel-fact">

                                                    <span>
                                                        Kontak penyewa
                                                    </span>

                                                    <?= pbEscape(
                                                        $pengajuan['telepon_kontak']
                                                    ) ?>

                                                </div>

                                                <div class="cancel-fact">

                                                    <span>Periode sewa</span>

                                                    <?= pbEscape(
                                                        (new DateTimeImmutable(
                                                            $pengajuan['tanggal_mulai']
                                                        ))->format('d/m/Y')
                                                    ) ?>

                                                    –

                                                    <?= pbEscape(
                                                        (new DateTimeImmutable(
                                                            $pengajuan['tanggal_akhir']
                                                        ))->format('d/m/Y')
                                                    ) ?>

                                                </div>

                                                <div class="cancel-fact">

                                                    <span>
                                                        Status pesanan saat ini
                                                    </span>

                                                    <?= pbEscape(pbLabelStatus(
                                                        $pengajuan['status_reservasi']
                                                    )) ?>

                                                </div>

                                                <div class="cancel-fact">

                                                    <span>
                                                        Pembayaran berhasil
                                                    </span>

                                                    <?= $dibayar
                                                        ? pbRupiah(
                                                            $pengajuan['nominal']
                                                        )
                                                        : 'Belum ada' ?>

                                                </div>

                                            </div>

                                            <strong>Alasan penyewa</strong>

                                            <div class="cancel-note">
                                                <?= pbEscape(
                                                    $pengajuan['alasan_user']
                                                ) ?>
                                            </div>

                                            <strong>Isi pesanan</strong>

                                            <ul class="cancel-items">

                                                <?php foreach (
                                                    $itemPerPesanan[
                                                        $idReservasi
                                                    ] ?? [] as $item
                                                ): ?>

                                                    <li>

                                                        <?= pbEscape(
                                                            $item['nama_item_saat_pesan']
                                                        ) ?>

                                                        × <?= (int) $item['jumlah'] ?>

                                                        · <?= pbRupiah(
                                                            $item['subtotal']
                                                        ) ?>

                                                    </li>

                                                <?php endforeach; ?>

                                            </ul>

                                            <?php if ($pending): ?>

                                                <?php if (!$pengajuan['boleh_terima']): ?>

                                                    <div class="cancel-notice info">
                                                        Pengajuan belum dapat diterima.
                                                        Periksa ketentuan waktu,
                                                        status pesanan, pembayaran,
                                                        dan riwayat refund.
                                                        Pengajuan tetap dapat
                                                        ditolak dengan alasan.
                                                    </div>

                                                <?php endif; ?>

                                                <form
                                                    method="post"
                                                    action="proses_terima.php"
                                                    data-form-keputusan

                                                    data-kode="<?= pbEscape(
                                                        $pengajuan['kode_booking']
                                                    ) ?>"

                                                    data-refund="<?= pbEscape(
                                                        $dibayar
                                                            ? pbRupiah(
                                                                $pengajuan['nominal']
                                                            )
                                                            : 'tanpa refund karena belum ada pembayaran'
                                                    ) ?>"
                                                >

                                                    <input
                                                        type="hidden"
                                                        name="csrf_token"
                                                        value="<?= pbEscape($token) ?>"
                                                    >

                                                    <input
                                                        type="hidden"
                                                        name="id_pengajuan"
                                                        value="<?= $id ?>"
                                                    >

                                                    <label
                                                        class="cancel-label"
                                                        for="catatan-<?= $id ?>"
                                                    >
                                                        Catatan keputusan
                                                    </label>

                                                    <textarea
                                                        class="cancel-textarea"
                                                        id="catatan-<?= $id ?>"
                                                        name="catatan"
                                                        maxlength="1000"
                                                        placeholder="Wajib diisi jika menolak pengajuan."
                                                    ></textarea>

                                                    <div class="cancel-actions">

                                                        <button
                                                            type="submit"
                                                            class="cancel-button reject"
                                                            formaction="proses_tolak.php"
                                                            data-aksi="tolak"
                                                        >
                                                            Tolak pengajuan
                                                        </button>

                                                        <button
                                                            type="submit"
                                                            class="cancel-button accept"
                                                            formaction="proses_terima.php"
                                                            data-aksi="terima"
                                                            <?= !$pengajuan['boleh_terima']
                                                                ? 'disabled'
                                                                : '' ?>
                                                        >
                                                            Terima pembatalan
                                                        </button>

                                                    </div>

                                                </form>

                                            <?php else: ?>

                                                <p>

                                                    Diproses oleh

                                                    <strong>

                                                        <?= pbEscape(
                                                            $pengajuan['nama_petugas']
                                                            ?? '—'
                                                        ) ?>

                                                    </strong>

                                                    pada

                                                    <?= pbEscape(pbTanggal(
                                                        $pengajuan['diproses_pada']
                                                    )) ?>.

                                                </p>

                                                <strong>
                                                    Catatan keputusan
                                                </strong>

                                                <div class="cancel-note">

                                                    <?= pbEscape(
                                                        $pengajuan['catatan_staff']
                                                        ?: 'Tidak ada catatan tambahan.'
                                                    ) ?>

                                                </div>

                                            <?php endif; ?>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                                    <tr
                                        data-kosong
                                        <?= $daftar !== []
                                            ? 'hidden'
                                            : '' ?>
                                    >

                                        <td
                                            colspan="6"
                                            class="cancel-empty"
                                        >
                                            Tidak ada pengajuan
                                            yang sesuai pada tab ini.
                                        </td>

                                    </tr>

                                </tbody>

                            </table>

                        </div>

                    </div>

                <?php endforeach; ?>

                <!-- TAB REFUND -->

                <?php foreach ([
                    'refund_pending' => $refundPending,
                    'refund' => $refundFinal
                ] as $panelRefund => $dataRefund): ?>

                    <div
                        id="panel-<?= pbEscape($panelRefund) ?>"
                        role="tabpanel"
                        aria-labelledby="tab-<?= pbEscape($panelRefund) ?>"
                        data-panel="<?= pbEscape($panelRefund) ?>"
                        hidden
                    >

                        <div class="cancel-table-wrap">

                            <table class="cancel-table">

                                <thead>

                                    <tr>
                                        <th>Kode pesanan</th>
                                        <th>Penyewa</th>
                                        <th>Refund</th>
                                        <th>Sumber</th>
                                        <th>Status / waktu</th>
                                        <th>Aksi</th>
                                    </tr>

                                </thead>

                                <tbody>

                                <?php foreach ($dataRefund as $refund): ?>

                                    <?php

                                    $detailId =
                                        'refund-'
                                        . (int) $refund['id_refund'];

                                    ?>

                                    <tr
                                        data-baris

                                        data-cari="<?= pbEscape(
                                            $refund['kode_booking']
                                            . ' '
                                            . $refund['nama_kontak']
                                        ) ?>"

                                        data-filter="<?= pbEscape(
                                            $refund['sumber_refund']
                                        ) ?>"

                                        data-detail="<?= pbEscape($detailId) ?>"
                                    >

                                        <td>

                                            <strong>
                                                <?= pbEscape(
                                                    $refund['kode_booking']
                                                ) ?>
                                            </strong>

                                        </td>

                                        <td>
                                            <?= pbEscape(
                                                $refund['nama_kontak']
                                            ) ?>
                                        </td>

                                        <td>
                                            <?= pbRupiah(
                                                $refund['nominal_refund']
                                            ) ?>
                                        </td>

                                        <td>

                                            <?= pbEscape(
                                                $labelSumber[
                                                    $refund['sumber_refund']
                                                ]
                                                ?? $refund['sumber_refund']
                                            ) ?>

                                        </td>

                                        <td>

                                            <span class="cancel-badge <?= $refund['status_refund'] === 'berhasil'
                                                ? 'good'
                                                : (
                                                    $refund['status_refund'] === 'ditolak'
                                                        ? 'bad'
                                                        : ''
                                                ) ?>">

                                                <?= pbEscape(
                                                    match ($refund['status_refund']) {
                                                        'berhasil' => 'Berhasil',
                                                        'ditolak' => 'Ditolak',
                                                        default => 'Menunggu refund',
                                                    }
                                                ) ?>

                                            </span>

                                            <small class="cancel-muted">

                                                <?= pbEscape(pbTanggal(
                                                    $refund['diselesaikan_pada']
                                                    ?? $refund['diproses_pada']
                                                )) ?>

                                            </small>

                                        </td>

                                        <td>

                                            <button
                                                type="button"
                                                class="cancel-button"
                                                data-toggle="<?= pbEscape($detailId) ?>"
                                                aria-expanded="false"
                                                aria-controls="<?= pbEscape($detailId) ?>"
                                            >

                                                <?= $panelRefund === 'refund_pending'
                                                    ? 'Proses Refund'
                                                    : 'Detail' ?>

                                            </button>

                                        </td>

                                    </tr>

                                    <!-- DETAIL REFUND -->

                                    <tr
                                        id="<?= pbEscape($detailId) ?>"
                                        hidden
                                    >

                                        <td
                                            colspan="6"
                                            class="cancel-detail"
                                        >

                                            <h2>

                                                Refund

                                                <?= pbEscape(
                                                    $refund['kode_booking']
                                                ) ?>

                                            </h2>

                                            <div class="cancel-grid">

                                                <div class="cancel-fact">

                                                    <span>
                                                        Pembayaran awal
                                                    </span>

                                                    <?= pbRupiah(
                                                        $refund['nominal_pembayaran']
                                                    ) ?>

                                                </div>

                                                <div class="cancel-fact">

                                                    <span>
                                                        Nominal refund
                                                    </span>

                                                    <?= pbRupiah(
                                                        $refund['nominal_refund']
                                                    ) ?>

                                                </div>

                                                <div class="cancel-fact">

                                                    <span>
                                                        Diproses oleh
                                                    </span>

                                                    <?= pbEscape(
                                                        $refund['nama_petugas']
                                                    ) ?>

                                                </div>

                                            </div>

                                            <strong>Catatan refund</strong>

                                            <div class="cancel-note">

                                                <?= pbEscape(
                                                    $refund['catatan_administrasi']
                                                    ?: 'Tidak ada catatan tambahan.'
                                                ) ?>

                                            </div>

                                            <?php if (
                                                $refund['status_refund']
                                                === 'diproses'
                                            ): ?>

                                                <!-- FORM KONFIRMASI REFUND -->

                                                <form
                                                    class="refund-form"
                                                    action="proses_status_refund.php"
                                                    method="post"
                                                    enctype="multipart/form-data"
                                                >

                                                    <input
                                                        type="hidden"
                                                        name="csrf_token"
                                                        value="<?= pbEscape($token) ?>"
                                                    >

                                                    <input
                                                        type="hidden"
                                                        name="id_refund"
                                                        value="<?= (int) $refund['id_refund'] ?>"
                                                    >

                                                    <label
                                                        class="cancel-label"
                                                        for="bukti-<?= (int) $refund['id_refund'] ?>"
                                                    >
                                                        Bukti refund simulasi *
                                                    </label>

                                                    <input
                                                        class="cancel-input"
                                                        type="file"
                                                        name="bukti_refund"
                                                        id="bukti-<?= (int) $refund['id_refund'] ?>"
                                                        accept="image/jpeg,image/png"
                                                        required
                                                    >

                                                    <small class="cancel-muted">
                                                        JPG, JPEG atau PNG,
                                                        maksimal 2 MB.
                                                        Gunakan bukti simulasi
                                                        tanpa data rekening asli.
                                                    </small>

                                                    <label
                                                        class="cancel-label"
                                                        for="catatan-refund-<?= (int) $refund['id_refund'] ?>"
                                                    >
                                                        Catatan konfirmasi (opsional)
                                                    </label>

                                                    <textarea
                                                        class="cancel-textarea"
                                                        id="catatan-refund-<?= (int) $refund['id_refund'] ?>"
                                                        name="catatan"
                                                        maxlength="1000"
                                                        rows="3"
                                                    ></textarea>

                                                    <label class="refund-check">

                                                        <input
                                                            type="checkbox"
                                                            name="konfirmasi"
                                                            value="1"
                                                            required
                                                        >

                                                        Saya menyatakan refund
                                                        simulasi telah dilakukan
                                                        sesuai nominal di atas.

                                                    </label>

                                                    <button
                                                        type="submit"
                                                        class="cancel-button accept"
                                                        disabled
                                                    >
                                                        Konfirmasi Refund Berhasil
                                                    </button>

                                                </form>

                                            <?php else: ?>

                                                <!-- REFUND SELESAI -->

                                                <div class="refund-form">

                                                    <p>
                                                        <strong>
                                                            Diselesaikan:
                                                        </strong>

                                                        <?= pbEscape(pbTanggal(
                                                            $refund['diselesaikan_pada']
                                                        )) ?>
                                                    </p>

                                                    <p>
                                                        <strong>
                                                            Dikonfirmasi oleh:
                                                        </strong>

                                                        <?= pbEscape(
                                                            $refund['nama_konfirmasi']
                                                            ?? '—'
                                                        ) ?>
                                                    </p>

                                                    <p>
                                                        <strong>
                                                            Catatan konfirmasi:
                                                        </strong>

                                                        <?= pbEscape(
                                                            $refund['catatan_konfirmasi']
                                                            ?: '—'
                                                        ) ?>
                                                    </p>

                                                    <?php if ($refund['bukti_refund']): ?>

                                                        <a
                                                            class="cancel-button"
                                                            target="_blank"
                                                            rel="noopener"
                                                            href="../../../akun/bukti_refund.php?id=<?= (int) $refund['id_refund'] ?>"
                                                        >
                                                            Lihat bukti refund
                                                        </a>

                                                    <?php else: ?>

                                                        <small class="cancel-muted">
                                                            Belum ada bukti
                                                            refund tersimpan.
                                                        </small>

                                                    <?php endif; ?>

                                                </div>

                                            <?php endif; ?>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                                    <tr
                                        data-kosong
                                        <?= $dataRefund !== []
                                            ? 'hidden'
                                            : '' ?>
                                    >

                                        <td
                                            colspan="6"
                                            class="cancel-empty"
                                        >
                                            Tidak ada refund yang sesuai.
                                        </td>

                                    </tr>

                                </tbody>

                            </table>

                        </div>

                    </div>

                <?php endforeach; ?>

            </section>

        </main>

        <?php require $root . '/includes/admin/footer.php'; ?>

    </div>

</div>

<!-- MODAL KONFIRMASI PEMBATALAN -->

<div
    class="cancel-modal-overlay"
    id="cancel-confirm-modal"
    hidden
    aria-hidden="true"
>

    <section
        class="cancel-modal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="cancel-modal-title"
        aria-describedby="cancel-modal-message"
    >

        <h2 id="cancel-modal-title">
            Konfirmasi pembatalan
        </h2>

        <p
            class="cancel-modal-message"
            id="cancel-modal-message"
        ></p>

        <p
            class="cancel-modal-amount"
            id="cancel-modal-amount"
        ></p>

        <div class="cancel-modal-actions">

            <button
                type="button"
                id="cancel-modal-close"
            >
                Batal
            </button>

            <button
                type="button"
                class="cancel-modal-confirm"
                id="cancel-modal-confirm"
            >
                Ya, terima pembatalan
            </button>

        </div>

    </section>

</div>

<script>

(() => {

    // ==================================================
    // FILTER DAN TAB
    // ==================================================

    const tabs = [
        ...document.querySelectorAll('[data-tab]')
    ];

    const panels = document.querySelectorAll(
        '[data-panel]'
    );

    const cari = document.getElementById(
        'cari-pembatalan'
    );

    const status = document.getElementById(
        'filter-status'
    );

    const sumber = document.getElementById(
        'filter-sumber'
    );

    function saring() {

        const kata = cari.value
            .trim()
            .toLocaleLowerCase('id');

        panels.forEach(panel => {

            let jumlah = 0;
            let filter = '';

            if (panel.dataset.panel === 'riwayat') {
                filter = status.value;
            }

            if (
                ['refund_pending', 'refund']
                    .includes(panel.dataset.panel)
            ) {
                filter = sumber.value;
            }

            panel.querySelectorAll('[data-baris]')
                .forEach(baris => {

                    const cocokKata =
                        baris.dataset.cari
                            .toLocaleLowerCase('id')
                            .includes(kata);

                    const cocokFilter =
                        filter === ''
                        || baris.dataset.filter === filter;

                    const tampil =
                        cocokKata && cocokFilter;

                    baris.hidden = !tampil;

                    const detail =
                        document.getElementById(
                            baris.dataset.detail
                        );

                    const tombol = baris.querySelector(
                        '[data-toggle]'
                    );

                    detail.hidden =
                        !tampil

                        || tombol.getAttribute(
                            'aria-expanded'
                        ) !== 'true';

                    if (tampil) jumlah++;

                });

            panel.querySelector('[data-kosong]')
                .hidden = jumlah > 0;

        });
    }

    function bukaTab(nama) {

        tabs.forEach(tab => {

            const aktif =
                tab.dataset.tab === nama;

            tab.setAttribute(
                'aria-selected',
                aktif ? 'true' : 'false'
            );

            tab.tabIndex = aktif ? 0 : -1;

        });

        panels.forEach(panel => {

            panel.hidden =
                panel.dataset.panel !== nama;

        });

        document.getElementById(
            'bungkus-status'
        ).hidden = nama !== 'riwayat';

        document.getElementById(
            'bungkus-sumber'
        ).hidden = ![
            'refund_pending',
            'refund'
        ].includes(nama);

        saring();
    }

    tabs.forEach((tab, indeks) => {

        tab.addEventListener(
            'click',
            () => bukaTab(tab.dataset.tab)
        );

        tab.addEventListener('keydown', event => {

            let tujuan = indeks;

            if (event.key === 'ArrowRight') {

                tujuan =
                    (indeks + 1) % tabs.length;

            } else if (event.key === 'ArrowLeft') {

                tujuan =
                    (indeks - 1 + tabs.length)
                    % tabs.length;

            } else if (event.key === 'Home') {

                tujuan = 0;

            } else if (event.key === 'End') {

                tujuan = tabs.length - 1;

            } else {

                return;
            }

            event.preventDefault();

            bukaTab(tabs[tujuan].dataset.tab);

            tabs[tujuan].focus();

        });

    });

    cari.addEventListener('input', saring);

    status.addEventListener('change', saring);

    sumber.addEventListener('change', saring);

    // ==================================================
    // BUKA DAN TUTUP DETAIL
    // ==================================================

    document.querySelectorAll('[data-toggle]')
        .forEach(tombol => {

            tombol.addEventListener('click', () => {

                const detail =
                    document.getElementById(
                        tombol.dataset.toggle
                    );

                const terbuka =
                    tombol.getAttribute(
                        'aria-expanded'
                    ) === 'true';

                tombol.setAttribute(
                    'aria-expanded',
                    terbuka ? 'false' : 'true'
                );

                tombol.textContent = terbuka
                    ? (
                        tombol.closest('[data-panel]')
                            .dataset.panel === 'refund_pending'
                                ? 'Proses Refund'
                                : 'Detail'
                    )
                    : 'Tutup detail';

                detail.hidden = terbuka;

            });

        });

    // ==================================================
    // MODAL KONFIRMASI PEMBATALAN
    // ==================================================

    const modal = document.getElementById(
        'cancel-confirm-modal'
    );

    const modalTitle = document.getElementById(
        'cancel-modal-title'
    );

    const modalMessage = document.getElementById(
        'cancel-modal-message'
    );

    const modalAmount = document.getElementById(
        'cancel-modal-amount'
    );

    const modalClose = document.getElementById(
        'cancel-modal-close'
    );

    const modalConfirm = document.getElementById(
        'cancel-modal-confirm'
    );

    let formPending = null;
    let buttonPending = null;

    function tutupPopup() {

        modal.hidden = true;

        modal.setAttribute('aria-hidden', 'true');

        formPending = null;
        buttonPending = null;
    }

    document.querySelectorAll('[data-form-keputusan]')
        .forEach(form => {

            form.addEventListener('submit', event => {

                const tombol = event.submitter;
                const aksi = tombol?.dataset.aksi;

                if (!aksi) {

                    event.preventDefault();

                    return;
                }

                if (form.dataset.confirmed === '1') {

                    delete form.dataset.confirmed;

                    return;
                }

                event.preventDefault();

                const catatan = form.querySelector(
                    'textarea[name="catatan"]'
                );

                if (
                    aksi === 'tolak'
                    && catatan.value.trim() === ''
                ) {

                    alert('Alasan penolakan wajib diisi.');

                    catatan.focus();

                    return;
                }

                formPending = form;
                buttonPending = tombol;

                if (aksi === 'terima') {

                    modalTitle.textContent =
                        'Konfirmasi pembatalan';

                    modalMessage.textContent =
                        `Terima pembatalan ${form.dataset.kode}? `
                        + 'Alokasi unit akan dilepas. '
                        + 'Refund akan dicatat sesuai nominal pembayaran.';

                    modalAmount.textContent =
                        form.dataset.refund || '';

                    modalConfirm.textContent =
                        'Ya, terima pembatalan';

                } else {

                    modalTitle.textContent =
                        'Tolak pengajuan';

                    modalMessage.textContent =
                        'Yakin ingin menolak pengajuan pembatalan '
                        + `${form.dataset.kode}? `
                        + 'Pesanan tidak akan dibatalkan.';

                    modalAmount.textContent = '';

                    modalConfirm.textContent =
                        'Ya, tolak pengajuan';

                }

                modal.hidden = false;

                modal.setAttribute(
                    'aria-hidden',
                    'false'
                );

                modalClose.focus();

            });

        });

    modalClose.addEventListener(
        'click',
        tutupPopup
    );

    modal.addEventListener('click', event => {

        if (event.target === modal) {
            tutupPopup();
        }

    });

    document.addEventListener('keydown', event => {

        if (
            event.key === 'Escape'
            && !modal.hidden
        ) {
            tutupPopup();
        }

    });

    modalConfirm.addEventListener('click', () => {

        if (!formPending || !buttonPending) {
            return;
        }

        const form = formPending;
        const tombol = buttonPending;

        tutupPopup();

        form.dataset.confirmed = '1';

        form.requestSubmit(tombol);

    });

    // ==================================================
    // VALIDASI FORM REFUND
    // ==================================================

    document.querySelectorAll('form.refund-form')
        .forEach(form => {

            const file = form.querySelector(
                '[name="bukti_refund"]'
            );

            const check = form.querySelector(
                '[name="konfirmasi"]'
            );

            const submit = form.querySelector(
                '[type="submit"]'
            );

            function update() {

                submit.disabled =
                    !(file.files.length && check.checked);

            }

            file.addEventListener(
                'change',
                update
            );

            check.addEventListener(
                'change',
                update
            );

            update();

        });

    // Membuka tab sesuai parameter dari dashboard.

    bukaTab(<?= json_encode($tabAwal) ?>);

})();

</script>

</body>
</html>