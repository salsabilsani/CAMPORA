<?php
declare(strict_types=1);

define('CAMPORA_PEMBATALAN_STAF', true);

$root = dirname(__DIR__, 3);

require_once $root
    . '/admin/penyewaan/pembatalan/_fungsi.php';

$petugas = $admin;

// ==========================================
// FILTER TAB
// ==========================================

$daftarTab = [
    'menunggu' => 'Menunggu keputusan',
    'riwayat' => 'Riwayat pengajuan',
    'refund_pending' => 'Menunggu refund',
    'refund' => 'Riwayat refund'
];

$tab = $_GET['tab'] ?? 'menunggu';

if (!is_string($tab) || !isset($daftarTab[$tab])) {
    $tab = 'menunggu';
}

$isRefund = in_array(
    $tab,
    ['refund_pending', 'refund'],
    true
);

// ==========================================
// NOTIFIKASI
// ==========================================

$pesanBerhasil = $_SESSION['pembatalan_berhasil'] ?? '';
$pesanError = $_SESSION['pembatalan_error'] ?? '';

unset(
    $_SESSION['pembatalan_berhasil'],
    $_SESSION['pembatalan_error']
);

// ==========================================
// DATA AWAL
// ==========================================

$menunggu = [];
$riwayat = [];
$refundPending = [];
$refundFinal = [];
$itemPerPesanan = [];

$jumlahDiterima = 0;
$jumlahDitolak = 0;

$totalRefund = 0;
$totalRefundPending = 0;
$totalRefundBerhasil = 0;

$gagalMemuat = false;
$transaksiAktif = false;

$sekarang = new DateTimeImmutable('now');

try {

    $koneksi->query(
        'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'
    );

    $koneksi->begin_transaction(
        MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT
    );

    $transaksiAktif = true;

    // ======================================
    // DATA PENGAJUAN PEMBATALAN
    // ======================================

    $daftarPengajuan = pbRows(
        $koneksi,
        "SELECT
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
            r.status_reservasi,
            r.diambil_pada,

            p.id_pembayaran,
            p.nominal,
            p.status_pembayaran,

            f.id_refund,

            petugas.nama AS nama_petugas

        FROM pengajuan_pembatalan pg

        JOIN reservasi r
            ON r.id_reservasi = pg.id_reservasi

        LEFT JOIN pembayaran p
            ON p.id_reservasi = r.id_reservasi

        LEFT JOIN refund f
            ON f.id_pembayaran = p.id_pembayaran

        LEFT JOIN pengguna petugas
            ON petugas.id_pengguna = pg.diproses_oleh

        ORDER BY
            pg.diajukan_pada ASC,
            pg.id_pengajuan ASC"
    );

    foreach ($daftarPengajuan as $baris) {

        $dibuat = new DateTimeImmutable(
            $baris['dibuat_pada']
        );

        $diajukan = new DateTimeImmutable(
            $baris['diajukan_pada']
        );

        $selisih =
            $diajukan->getTimestamp()
            - $dibuat->getTimestamp();

        $kendala = [];

        if (
            $selisih < 0
            || $selisih > 1800
            || $diajukan > $sekarang
        ) {
            $kendala[] =
                'Pengajuan tidak memenuhi batas 30 menit.';
        }

        if (
            !in_array(
                $baris['status_reservasi'],
                ['menunggu_persetujuan', 'confirmed'],
                true
            )
            || $baris['diambil_pada'] !== null
        ) {
            $kendala[] =
                'Status reservasi tidak dapat dibatalkan.';
        }

        if ($baris['id_refund'] !== null) {
            $kendala[] =
                'Pembayaran sudah memiliki refund.';
        }

        if (
            $baris['id_pembayaran'] !== null
            && $baris['status_pembayaran'] !== 'berhasil'
        ) {
            $kendala[] =
                'Status pembayaran perlu diperiksa.';
        }

        $baris['selisih_detik'] = $selisih;
        $baris['kendala'] = $kendala;
        $baris['boleh_terima'] = $kendala === [];

        if ($baris['status_pengajuan'] === 'pending') {

            $menunggu[] = $baris;

        } else {

            $riwayat[] = $baris;

            if ($baris['status_pengajuan'] === 'approved') {
                $jumlahDiterima++;
            }

            if ($baris['status_pengajuan'] === 'rejected') {
                $jumlahDitolak++;
            }
        }
    }

    usort(
        $riwayat,
        static function (array $a, array $b): int {

            $banding = strcmp(
                (string) $b['diproses_pada'],
                (string) $a['diproses_pada']
            );

            return $banding !== 0
                ? $banding
                : (int) $b['id_pengajuan']
                    <=> (int) $a['id_pengajuan'];
        }
    );

    // ======================================
    // DETAIL BARANG DAN PAKET
    // ======================================

    $daftarItem = pbRows(
        $koneksi,
        "SELECT
            d.id_reservasi,
            d.nama_item_saat_pesan,
            d.jumlah,
            d.subtotal

        FROM detail_reservasi d

        WHERE EXISTS (
            SELECT 1
            FROM pengajuan_pembatalan pg
            WHERE pg.id_reservasi = d.id_reservasi
        )

        ORDER BY d.id_reservasi, d.id_detail"
    );

    foreach ($daftarItem as $item) {

        $itemPerPesanan[
            (int) $item['id_reservasi']
        ][] = $item;
    }

    // ======================================
    // DATA REFUND
    // ======================================

    $daftarRefund = pbRows(
        $koneksi,
        "SELECT
            f.id_refund,
            f.nominal AS nominal_refund,
            f.sumber_refund,
            f.diproses_pada,
            f.catatan_administrasi,
            f.status_refund,
            f.diselesaikan_pada,
            f.catatan_konfirmasi,

            p.nominal AS nominal_pembayaran,

            r.kode_booking,
            r.nama_kontak,

            petugas.nama AS nama_petugas,
            admin.nama AS nama_konfirmasi

        FROM refund f

        JOIN pembayaran p
            ON p.id_pembayaran = f.id_pembayaran

        JOIN reservasi r
            ON r.id_reservasi = p.id_reservasi

        LEFT JOIN pengguna petugas
            ON petugas.id_pengguna = f.diproses_oleh

        LEFT JOIN pengguna admin
            ON admin.id_pengguna = f.dikonfirmasi_oleh

        ORDER BY
            f.diproses_pada DESC,
            f.id_refund DESC"
    );

    foreach ($daftarRefund as $refund) {

        $nominal = (int) $refund['nominal_refund'];

        $totalRefund += $nominal;

        if ($refund['status_refund'] === 'diproses') {

            $refundPending[] = $refund;
            $totalRefundPending += $nominal;

        } else {

            $refundFinal[] = $refund;

            if ($refund['status_refund'] === 'berhasil') {
                $totalRefundBerhasil += $nominal;
            }
        }
    }

    $koneksi->commit();
    $transaksiAktif = false;

} catch (Throwable $e) {

    if ($transaksiAktif) {

        try {
            $koneksi->rollback();
        } catch (Throwable $rollbackError) {
            error_log($rollbackError->getMessage());
        }
    }

    error_log(
        'CAMPORA pembatalan staf: '
        . $e->getMessage()
    );

    $gagalMemuat = true;

    http_response_code(500);
}

// ==========================================
// DATA SESUAI TAB
// ==========================================

$jumlahTab = [
    'menunggu' => count($menunggu),
    'riwayat' => count($riwayat),
    'refund_pending' => count($refundPending),
    'refund' => count($refundFinal),
];

$daftarTampil = match ($tab) {
    'menunggu' => $menunggu,
    'riwayat' => $riwayat,
    'refund_pending' => $refundPending,
    'refund' => $refundFinal,
};

$labelSumber = [
    'penolakan_admin' => 'Penolakan admin',
    'pembatalan_user' => 'Pembatalan penyewa'
];

?>

<!DOCTYPE html>
<html lang="id">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1">

    <title>Pembatalan &amp; Refund Staf | CAMPORA</title>

    <style>

        :root {
            --ink: #142030;
            --plum: #732553;
            --pink: #ff739d;
            --paper: #f5efe9;
            --card: #fffaf5;
            --border: #e7d8cc;
            --muted: #756458;
        }

        * {
            box-sizing: border-box;
        }

        [hidden] {
            display: none !important;
        }

        body {
            margin: 0;
            background: var(--paper);
            color: var(--ink);
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .sc-main {
            width: 100%;
            max-width: 1600px;
            margin: 0 auto;
            padding: clamp(24px, 4vw, 64px);
        }

        .sc-main h1 {
            margin: 0;
            font-size: clamp(32px, 4vw, 48px);
            letter-spacing: -.035em;
        }

        .sc-summary {
            margin: 12px 0 24px;
            color: var(--muted);
            line-height: 1.8;
        }

        /* NOTIFIKASI */

        .sc-notice {
            margin-bottom: 20px;
            padding: 16px 20px;
            border-radius: 13px;
            background: #f7ead0;
            color: #80501b;
            line-height: 1.6;
        }

        .sc-notice.success {
            background: #e0efe7;
            color: #215a47;
        }

        .sc-notice.error {
            background: #f9e0e5;
            color: #a82240;
        }

        .sc-notice.info {
            background: #dfebf2;
            color: #31586f;
        }

        /* RINGKASAN REFUND */

        .sc-cards {
            display: grid;
            grid-template-columns:
                repeat(3, minmax(0, 1fr));
            gap: 14px;
            margin-bottom: 24px;
        }

        .sc-card {
            padding: 20px;
            border: 1px solid var(--border);
            border-radius: 18px;
            background: var(--card);
        }

        .sc-card small {
            display: block;
            color: var(--muted);
            font-size: 13px;
            margin-bottom: 10px;
        }

        .sc-card strong {
            font-size: clamp(20px, 2vw, 27px);
            overflow-wrap: anywhere;
        }

        /* TAB */

        .sc-tabs {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 20px;
        }

        .sc-tab,
        .sc-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;

            padding: 11px 17px;

            border: 1px solid #dfc9cc;
            border-radius: 999px;

            background: #f2e4db;
            color: var(--plum);

            font: inherit;
            font-size: 13px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
        }

        .sc-tab.active,
        .sc-btn.primary {
            background: var(--pink);
            border-color: var(--pink);
            color: var(--ink);
        }

        .sc-tab:hover,
        .sc-btn:hover {
            filter: brightness(.96);
        }

        .sc-btn:disabled {
            opacity: .5;
            cursor: not-allowed;
        }

        .sc-main :focus-visible {
            outline: 2px solid var(--plum);
            outline-offset: 3px;
        }

        /* PANEL DAN FILTER */

        .sc-panel {
            border: 1px solid var(--border);
            border-radius: 20px;
            background: var(--card);
            overflow: hidden;
        }

        .sc-filters {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 18px;
            padding: 24px;
        }

        .sc-label {
            display: block;
            margin-bottom: 8px;
            font-weight: 700;
            font-size: 14px;
        }

        .sc-input,
        .sc-select,
        .sc-textarea {
            width: 100%;
            padding: 12px 15px;
            border: 1px solid #d5c1b5;
            border-radius: 12px;
            color: var(--ink);
            background: #fffdf9;
            font: inherit;
            font-size: 14px;
        }

        .sc-textarea {
            min-height: 90px;
            resize: vertical;
        }

        /* TABEL */

        .sc-scroll {
            overflow-x: auto;
        }

        .sc-table {
            width: 100%;
            min-width: 780px;
            border-collapse: collapse;
            text-align: left;
            font-size: 14px;
        }

        .sc-table th,
        .sc-table td {
            padding: 17px;
            vertical-align: middle;
        }

        .sc-table th {
            background: #f1e6da;
            white-space: nowrap;
            font-size: 13px;
        }

        .sc-table td {
            border-top: 1px solid var(--border);
        }

        .sc-code {
            color: var(--plum);
            font-weight: 750;
        }

        .sc-muted {
            display: block;
            margin-top: 6px;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.6;
        }

        .sc-badge {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 999px;
            background: #f7ead0;
            color: #80501b;
            font-size: 11px;
            font-weight: 750;
        }

        .sc-badge.good {
            background: #e0efe7;
            color: #215a47;
        }

        .sc-badge.bad {
            background: #f9e0e5;
            color: #a82240;
        }

        /* DETAIL */

        .sc-detail {
            background: #fcf5ee;
        }

        .sc-detail h2 {
            margin: 5px 0 20px;
            font-size: 20px;
        }

        .sc-detail h3 {
            margin: 18px 0 10px;
            font-size: 15px;
        }

        .sc-grid {
            display: grid;
            grid-template-columns:
                repeat(3, minmax(0, 1fr));
            gap: 14px;
            margin-bottom: 20px;
        }

        .sc-fact {
            padding: 15px;
            border: 1px solid var(--border);
            border-radius: 13px;
            background: var(--card);
            line-height: 1.6;
        }

        .sc-fact small {
            display: block;
            color: var(--muted);
            margin-bottom: 7px;
        }

        .sc-note {
            padding: 14px;
            border: 1px solid var(--border);
            border-radius: 12px;
            background: var(--card);
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            line-height: 1.7;
        }

        .sc-items {
            padding-left: 20px;
            line-height: 1.9;
        }

        .sc-form {
            margin-top: 20px;
            padding: 20px;
            border: 1px solid var(--border);
            border-radius: 15px;
            background: var(--card);
        }

        .sc-form-grid {
            display: grid;
            grid-template-columns: 1fr 2fr;
            gap: 18px;
        }

        .sc-actions {
            display: flex;
            justify-content: flex-end;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 18px;
        }

        .sc-empty {
            padding: 35px !important;
            text-align: center;
            color: var(--muted);
        }

        /* MODAL */

        .sc-modal {
            width: min(460px, calc(100% - 32px));
            padding: 28px;
            border: 1px solid var(--border);
            border-radius: 22px;
            background: var(--card);
            color: var(--ink);
            box-shadow: 0 20px 60px #14203040;
        }

        .sc-modal::backdrop {
            background: #14203088;
        }

        .sc-modal h2 {
            margin: 0 0 14px;
            font-size: 24px;
        }

        .sc-modal p {
            color: var(--muted);
            line-height: 1.7;
        }

        .sc-modal-amount {
            color: var(--plum) !important;
            font-size: 24px;
            font-weight: 800;
        }

        /* RESPONSIVE */

        @media (max-width: 760px) {

            .sc-main {
                padding: 24px 15px;
            }

            .sc-cards {
                grid-template-columns: 1fr;
            }

            .sc-grid,
            .sc-filters,
            .sc-form-grid {
                grid-template-columns: 1fr;
            }
        }

    </style>

</head>

<body class="campora-staff-layout">

<?php require $root . '/includes/staff/sidebar.php'; ?>

<main class="sc-main">

    <h1>Pembatalan &amp; refund</h1>

    <p class="sc-summary">

        Kelola pengajuan pembatalan dan pantau
        proses pengembalian dana penyewa.

        <?php if (!$gagalMemuat): ?>

            <br>

            <?= count($menunggu) ?> menunggu keputusan

            · <?= $jumlahDiterima ?> diterima

            · <?= $jumlahDitolak ?> ditolak

        <?php endif; ?>

    </p>

    <!-- NOTIFIKASI -->

    <?php if ($pesanBerhasil !== ''): ?>

        <div class="sc-notice success" role="status">

            <?= pbEscape($pesanBerhasil) ?>

        </div>

    <?php endif; ?>

    <?php if ($pesanError !== ''): ?>

        <div class="sc-notice error" role="alert">

            <?= pbEscape($pesanError) ?>

        </div>

    <?php endif; ?>

    <?php if ($gagalMemuat): ?>

        <div class="sc-notice error" role="alert">

            Data pembatalan dan refund gagal dimuat.
            Silakan muat ulang halaman.

        </div>

    <?php else: ?>

        <!-- RINGKASAN REFUND -->

        <section class="sc-cards">

            <div class="sc-card">

                <small>Total Refund Tercatat</small>

                <strong>

                    <?= pbRupiah($totalRefund) ?>

                </strong>

            </div>

            <div class="sc-card">

                <small>Menunggu Refund</small>

                <strong>

                    <?= pbRupiah($totalRefundPending) ?>

                </strong>

            </div>

            <div class="sc-card">

                <small>Refund Berhasil</small>

                <strong>

                    <?= pbRupiah($totalRefundBerhasil) ?>

                </strong>

            </div>

        </section>

        <div class="sc-notice info">

            Staff dapat memproses pengajuan pembatalan.

            Pengembalian dana dan konfirmasi bukti refund
            dilakukan oleh Admin.

        </div>

        <!-- TAB -->

        <nav class="sc-tabs" aria-label="Filter pembatalan dan refund">

            <?php foreach ($daftarTab as $key => $label): ?>

                <a
                    class="sc-tab <?= $tab === $key
                        ? 'active'
                        : '' ?>"

                    href="?tab=<?= pbEscape($key) ?>"

                    <?= $tab === $key
                        ? 'aria-current="page"'
                        : '' ?>
                >

                    <?= pbEscape($label) ?>

                    (<?= $jumlahTab[$key] ?>)

                </a>

            <?php endforeach; ?>

        </nav>

        <section class="sc-panel">

            <!-- FILTER -->

            <div class="sc-filters">

                <div>

                    <label class="sc-label" for="search">

                        Cari data

                    </label>

                    <input
                        class="sc-input"
                        type="search"
                        id="search"
                        placeholder="Kode pesanan atau nama penyewa"
                    >

                </div>

                <?php if ($isRefund): ?>

                    <div>

                        <label class="sc-label" for="filter">

                            Sumber refund

                        </label>

                        <select class="sc-select" id="filter">

                            <option value="">

                                Semua sumber

                            </option>

                            <?php foreach ($labelSumber as $key => $label): ?>

                                <option value="<?= pbEscape($key) ?>">

                                    <?= pbEscape($label) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                <?php elseif ($tab === 'riwayat'): ?>

                    <div>

                        <label class="sc-label" for="filter">

                            Keputusan

                        </label>

                        <select class="sc-select" id="filter">

                            <option value="">Semua keputusan</option>

                            <option value="approved">Diterima</option>

                            <option value="rejected">Ditolak</option>

                        </select>

                    </div>

                <?php endif; ?>

            </div>

            <div class="sc-scroll">

                <table class="sc-table">

                    <thead>

                        <tr>

                            <th>Kode pesanan</th>
                            <th>Penyewa</th>

                            <?php if ($isRefund): ?>

                                <th>Refund</th>
                                <th>Sumber</th>
                                <th>Status / waktu</th>

                            <?php else: ?>

                                <th>Diajukan</th>
                                <th>Status</th>
                                <th>Pembayaran</th>

                            <?php endif; ?>

                            <th>Aksi</th>

                        </tr>

                    </thead>

                    <tbody>

                    <?php if (!$isRefund): ?>

                        <!-- DATA PENGAJUAN PEMBATALAN -->

                        <?php foreach ($daftarTampil as $item): ?>

                            <?php

                            $id = (int) $item['id_pengajuan'];

                            $idReservasi =
                                (int) $item['id_reservasi'];

                            $detailId = 'pengajuan-' . $id;

                            $pending =
                                $item['status_pengajuan'] === 'pending';

                            $sudahBayar =
                                $item['status_pembayaran'] === 'berhasil';

                            $kelas = match ($item['status_pengajuan']) {

                                'approved' => 'good',

                                'rejected' => 'bad',

                                default => '',
                            };

                            ?>

                            <tr
                                data-row
                                data-search="<?= pbEscape(
                                    $item['kode_booking']
                                    . ' '
                                    . $item['nama_kontak']
                                ) ?>"

                                data-filter="<?= pbEscape(
                                    $item['status_pengajuan']
                                ) ?>"

                                data-target="<?= $detailId ?>"
                            >

                                <td class="sc-code">

                                    <?= pbEscape($item['kode_booking']) ?>

                                </td>

                                <td>

                                    <?= pbEscape($item['nama_kontak']) ?>

                                </td>

                                <td>

                                    <?= pbEscape(pbTanggal(
                                        $item['diajukan_pada']
                                    )) ?>

                                </td>

                                <td>

                                    <span class="sc-badge <?= $kelas ?>">

                                        <?= pbEscape(pbLabelStatus(
                                            $pending
                                                ? $item['status_reservasi']
                                                : $item['status_pengajuan']
                                        )) ?>

                                    </span>

                                </td>

                                <td>

                                    <?= $sudahBayar
                                        ? pbRupiah($item['nominal'])
                                        : 'Belum dibayar' ?>

                                </td>

                                <td>

                                    <button
                                        type="button"
                                        class="sc-btn"
                                        data-toggle="<?= $detailId ?>"
                                        aria-expanded="false"
                                        aria-controls="<?= $detailId ?>"
                                    >
                                        Detail
                                    </button>

                                </td>

                            </tr>

                            <!-- DETAIL PENGAJUAN -->

                            <tr
                                class="sc-detail"
                                id="<?= $detailId ?>"
                                hidden
                            >

                                <td colspan="6">

                                    <h2>

                                        Pengajuan

                                        <?= pbEscape($item['kode_booking']) ?>

                                    </h2>

                                    <div class="sc-grid">

                                        <div class="sc-fact">

                                            <small>Pesanan dibuat</small>

                                            <?= pbEscape(pbTanggal(
                                                $item['dibuat_pada']
                                            )) ?>

                                        </div>

                                        <div class="sc-fact">

                                            <small>Pembatalan diajukan</small>

                                            <?= pbEscape(pbTanggal(
                                                $item['diajukan_pada']
                                            )) ?>

                                        </div>

                                        <div class="sc-fact">

                                            <small>Selisih pengajuan</small>

                                            <?php if ($item['selisih_detik'] >= 0): ?>

                                                <?= intdiv(
                                                    $item['selisih_detik'],
                                                    60
                                                ) ?>

                                                menit

                                                <?= $item['selisih_detik'] % 60 ?>

                                                detik

                                            <?php else: ?>

                                                Waktu tidak valid

                                            <?php endif; ?>

                                        </div>

                                        <div class="sc-fact">

                                            <small>Kontak penyewa</small>

                                            <?= pbEscape(
                                                $item['telepon_kontak']
                                            ) ?>

                                        </div>

                                        <div class="sc-fact">

                                            <small>Periode sewa</small>

                                            <?= pbEscape(
                                                date(
                                                    'd/m/Y',
                                                    strtotime($item['tanggal_mulai'])
                                                )
                                            ) ?>

                                            –

                                            <?= pbEscape(
                                                date(
                                                    'd/m/Y',
                                                    strtotime($item['tanggal_akhir'])
                                                )
                                            ) ?>

                                        </div>

                                        <div class="sc-fact">

                                            <small>Status reservasi</small>

                                            <?= pbEscape(pbLabelStatus(
                                                $item['status_reservasi']
                                            )) ?>

                                        </div>

                                    </div>

                                    <h3>Alasan penyewa</h3>

                                    <div class="sc-note"><?= pbEscape(
                                        $item['alasan_user']
                                    ) ?></div>

                                    <h3>Isi pesanan</h3>

                                    <ul class="sc-items">

                                        <?php foreach (
                                            $itemPerPesanan[$idReservasi] ?? []
                                            as $barang
                                        ): ?>

                                            <li>

                                                <?= pbEscape(
                                                    $barang['nama_item_saat_pesan']
                                                ) ?>

                                                × <?= (int) $barang['jumlah'] ?>

                                                · <?= pbRupiah(
                                                    $barang['subtotal']
                                                ) ?>

                                            </li>

                                        <?php endforeach; ?>

                                    </ul>

                                    <?php if ($pending): ?>

                                        <?php if (!$item['boleh_terima']): ?>

                                            <div class="sc-notice">

                                                <strong>
                                                    Pengajuan belum dapat diterima:
                                                </strong>

                                                <ul>

                                                    <?php foreach ($item['kendala'] as $kendala): ?>

                                                        <li>

                                                            <?= pbEscape($kendala) ?>

                                                        </li>

                                                    <?php endforeach; ?>

                                                </ul>

                                            </div>

                                        <?php elseif ($sudahBayar): ?>

                                            <div class="sc-notice info">

                                                Jika diterima, alokasi unit
                                                akan dilepas dan refund sebesar

                                                <strong>

                                                    <?= pbRupiah($item['nominal']) ?>

                                                </strong>

                                                akan masuk antrean refund Admin.

                                            </div>

                                        <?php else: ?>

                                            <div class="sc-notice info">

                                                Tidak ada refund karena belum
                                                terdapat pembayaran berhasil.

                                            </div>

                                        <?php endif; ?>

                                        <!-- FORM KEPUTUSAN -->

                                        <form
                                            class="sc-form"
                                            action="proses.php"
                                            method="POST"
                                            data-decision-form

                                            data-kode="<?= pbEscape(
                                                $item['kode_booking']
                                            ) ?>"

                                            data-refund="<?= pbEscape(
                                                $sudahBayar
                                                    ? pbRupiah($item['nominal'])
                                                    : 'Tidak ada refund'
                                            ) ?>"
                                        >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= pbEscape(
                                                    $_SESSION['csrf_pembatalan']
                                                ) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="id_pengajuan"
                                                value="<?= $id ?>"
                                            >

                                            <div class="sc-form-grid">

                                                <div>

                                                    <label
                                                        class="sc-label"
                                                        for="aksi-<?= $id ?>"
                                                    >
                                                        Keputusan
                                                    </label>

                                                    <select
                                                        class="sc-select"
                                                        name="aksi"
                                                        id="aksi-<?= $id ?>"
                                                        required
                                                    >

                                                        <option value="">

                                                            Pilih keputusan

                                                        </option>

                                                        <?php if ($item['boleh_terima']): ?>

                                                            <option value="terima">

                                                                Terima pembatalan

                                                            </option>

                                                        <?php endif; ?>

                                                        <option value="tolak">

                                                            Tolak pengajuan

                                                        </option>

                                                    </select>

                                                </div>

                                                <div>

                                                    <label
                                                        class="sc-label"
                                                        for="catatan-<?= $id ?>"
                                                    >
                                                        Catatan keputusan
                                                    </label>

                                                    <textarea
                                                        class="sc-textarea"
                                                        name="catatan"
                                                        id="catatan-<?= $id ?>"
                                                        maxlength="1000"
                                                        placeholder="Wajib diisi jika menolak pengajuan"
                                                    ></textarea>

                                                </div>

                                            </div>

                                            <div class="sc-actions">

                                                <button
                                                    class="sc-btn primary"
                                                    type="submit"
                                                    disabled
                                                >

                                                    Simpan keputusan

                                                </button>

                                            </div>

                                        </form>

                                    <?php else: ?>

                                        <div class="sc-grid">

                                            <div class="sc-fact">

                                                <small>Diproses oleh</small>

                                                <?= pbEscape(
                                                    $item['nama_petugas'] ?? '—'
                                                ) ?>

                                            </div>

                                            <div class="sc-fact">

                                                <small>Waktu keputusan</small>

                                                <?= pbEscape(pbTanggal(
                                                    $item['diproses_pada']
                                                )) ?>

                                            </div>

                                        </div>

                                        <h3>Catatan keputusan</h3>

                                        <div class="sc-note"><?= pbEscape(
                                            $item['catatan_staff'] ?: '—'
                                        ) ?></div>

                                    <?php endif; ?>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <!-- DATA REFUND -->

                        <?php foreach ($daftarTampil as $refund): ?>

                            <?php

                            $id = (int) $refund['id_refund'];

                            $detailId = 'refund-' . $id;

                            $status = $refund['status_refund'];

                            [$label, $kelas] = match ($status) {

                                'berhasil' => ['Berhasil', 'good'],

                                'ditolak' => ['Ditolak', 'bad'],

                                default => ['Menunggu refund', ''],
                            };

                            ?>

                            <tr
                                data-row

                                data-search="<?= pbEscape(
                                    $refund['kode_booking']
                                    . ' '
                                    . $refund['nama_kontak']
                                ) ?>"

                                data-filter="<?= pbEscape(
                                    $refund['sumber_refund']
                                ) ?>"

                                data-target="<?= $detailId ?>"
                            >

                                <td class="sc-code">

                                    <?= pbEscape(
                                        $refund['kode_booking']
                                    ) ?>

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
                                        $labelSumber[$refund['sumber_refund']]
                                        ?? $refund['sumber_refund']
                                    ) ?>

                                </td>

                                <td>

                                    <span class="sc-badge <?= $kelas ?>">

                                        <?= pbEscape($label) ?>

                                    </span>

                                    <small class="sc-muted">

                                        <?= pbEscape(pbTanggal(
                                            $refund['diselesaikan_pada']
                                            ?? $refund['diproses_pada']
                                        )) ?>

                                    </small>

                                </td>

                                <td>

                                    <button
                                        class="sc-btn"
                                        type="button"
                                        data-toggle="<?= $detailId ?>"
                                        aria-expanded="false"
                                        aria-controls="<?= $detailId ?>"
                                    >

                                        Detail

                                    </button>

                                </td>

                            </tr>

                            <!-- DETAIL REFUND -->

                            <tr
                                class="sc-detail"
                                id="<?= $detailId ?>"
                                hidden
                            >

                                <td colspan="6">

                                    <h2>

                                        Refund

                                        <?= pbEscape(
                                            $refund['kode_booking']
                                        ) ?>

                                    </h2>

                                    <div class="sc-grid">

                                        <div class="sc-fact">

                                            <small>Pembayaran awal</small>

                                            <strong>

                                                <?= pbRupiah(
                                                    $refund['nominal_pembayaran']
                                                ) ?>

                                            </strong>

                                        </div>

                                        <div class="sc-fact">

                                            <small>Nominal refund</small>

                                            <strong>

                                                <?= pbRupiah(
                                                    $refund['nominal_refund']
                                                ) ?>

                                            </strong>

                                        </div>

                                        <div class="sc-fact">

                                            <small>Dicatat oleh</small>

                                            <?= pbEscape(
                                                $refund['nama_petugas'] ?? '—'
                                            ) ?>

                                        </div>

                                    </div>

                                    <h3>Catatan refund</h3>

                                    <div class="sc-note"><?= pbEscape(
                                        $refund['catatan_administrasi'] ?: '—'
                                    ) ?></div>

                                    <?php if ($status === 'diproses'): ?>

                                        <div
                                            class="sc-notice"
                                            style="margin-top:18px"
                                        >

                                            <strong>Menunggu konfirmasi Admin</strong>

                                            <br>

                                            Refund telah tercatat, tetapi
                                            pengembalian dana belum dikonfirmasi.

                                            Staff tidak memiliki akses untuk
                                            menyelesaikan refund.

                                        </div>

                                    <?php else: ?>

                                        <div
                                            class="sc-grid"
                                            style="margin-top:18px"
                                        >

                                            <div class="sc-fact">

                                                <small>Status refund</small>

                                                <span class="sc-badge <?= $kelas ?>">

                                                    <?= pbEscape($label) ?>

                                                </span>

                                            </div>

                                            <div class="sc-fact">

                                                <small>Waktu penyelesaian</small>

                                                <?= pbEscape(pbTanggal(
                                                    $refund['diselesaikan_pada']
                                                )) ?>

                                            </div>

                                            <div class="sc-fact">

                                                <small>Dikonfirmasi oleh</small>

                                                <?= pbEscape(
                                                    $refund['nama_konfirmasi'] ?? '—'
                                                ) ?>

                                            </div>

                                        </div>

                                        <h3>Catatan konfirmasi</h3>

                                        <div class="sc-note"><?= pbEscape(
                                            $refund['catatan_konfirmasi'] ?: '—'
                                        ) ?></div>

                                    <?php endif; ?>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    <tr id="empty-row" <?= $daftarTampil ? 'hidden' : '' ?>>

                        <td colspan="6" class="sc-empty">

                            Tidak ada data yang sesuai pada tab ini.

                        </td>

                    </tr>

                    </tbody>

                </table>

            </div>

        </section>

    <?php endif; ?>

</main>

<!-- MODAL KONFIRMASI KEPUTUSAN -->

<dialog
    class="sc-modal"
    id="decisionModal"
    aria-labelledby="modalTitle"
>

    <h2 id="modalTitle">Konfirmasi keputusan</h2>

    <p id="modalMessage"></p>

    <p
        class="sc-modal-amount"
        id="modalAmount"
    ></p>

    <div class="sc-actions">

        <button
            class="sc-btn"
            type="button"
            id="modalClose"
            autofocus
        >

            Batal

        </button>

        <button
            class="sc-btn primary"
            type="button"
            id="modalConfirm"
        >

            Ya, lanjutkan

        </button>

    </div>

</dialog>

<script>

(() => {

    // ======================================
    // PENCARIAN DAN FILTER
    // ======================================

    const search = document.getElementById('search');

    const filter = document.getElementById('filter');

    const rows = document.querySelectorAll('[data-row]');

    const empty = document.getElementById('empty-row');

    function saring() {

        const kata = (search?.value || '')
            .trim()
            .toLowerCase();

        const nilai = filter?.value || '';

        let jumlah = 0;

        rows.forEach(row => {

            const cocokKata = row.dataset.search
                .toLowerCase()
                .includes(kata);

            const cocokFilter =
                nilai === ''
                || row.dataset.filter === nilai;

            const tampil = cocokKata && cocokFilter;

            row.hidden = !tampil;

            const detail = document.getElementById(
                row.dataset.target
            );

            const tombol = row.querySelector('[data-toggle]');

            detail.hidden =
                !tampil
                || tombol.getAttribute('aria-expanded') !== 'true';

            if (tampil) jumlah++;

        });

        if (empty) {
            empty.hidden = jumlah > 0;
        }
    }

    search?.addEventListener('input', saring);

    filter?.addEventListener('change', saring);

    // ======================================
    // BUKA DAN TUTUP DETAIL
    // ======================================

    document.querySelectorAll('[data-toggle]')
        .forEach(button => {

            button.addEventListener('click', () => {

                const detail = document.getElementById(
                    button.dataset.toggle
                );

                const terbuka =
                    button.getAttribute('aria-expanded') === 'true';

                button.setAttribute(
                    'aria-expanded',
                    terbuka ? 'false' : 'true'
                );

                detail.hidden = terbuka;

                button.textContent = terbuka
                    ? 'Detail'
                    : 'Tutup detail';

            });

        });

    // ======================================
    // FORM KEPUTUSAN
    // ======================================

    const modal = document.getElementById('decisionModal');

    const modalTitle = document.getElementById('modalTitle');

    const modalMessage = document.getElementById('modalMessage');

    const modalAmount = document.getElementById('modalAmount');

    const modalClose = document.getElementById('modalClose');

    const modalConfirm = document.getElementById('modalConfirm');

    let formAktif = null;

    document.querySelectorAll('[data-decision-form]')
        .forEach(form => {

            const aksi = form.querySelector('[name="aksi"]');

            const catatan = form.querySelector('[name="catatan"]');

            const submit = form.querySelector('[type="submit"]');

            function update() {

                catatan.required = aksi.value === 'tolak';

                submit.disabled =
                    aksi.value === ''
                    || (
                        aksi.value === 'tolak'
                        && catatan.value.trim() === ''
                    );
            }

            aksi.addEventListener('change', update);

            catatan.addEventListener('input', update);

            update();

            form.addEventListener('submit', event => {

                event.preventDefault();

                if (aksi.value === '') return;

                if (
                    aksi.value === 'tolak'
                    && catatan.value.trim() === ''
                ) {
                    catatan.focus();
                    return;
                }

                formAktif = form;

                if (aksi.value === 'terima') {

                    modalTitle.textContent =
                        'Konfirmasi pembatalan';

                    modalMessage.textContent =
                        `Terima pembatalan ${form.dataset.kode}? `
                        + 'Alokasi unit akan dilepas. '
                        + 'Jika sudah dibayar, refund akan '
                        + 'menunggu konfirmasi Admin.';

                    modalAmount.textContent =
                        form.dataset.refund;

                    modalConfirm.textContent =
                        'Ya, terima pembatalan';

                } else {

                    modalTitle.textContent =
                        'Tolak pengajuan?';

                    modalMessage.textContent =
                        `Tolak pengajuan ${form.dataset.kode}? `
                        + 'Reservasi tidak akan dibatalkan.';

                    modalAmount.textContent = '';

                    modalConfirm.textContent =
                        'Ya, tolak pengajuan';
                }

                modal.showModal();

            });

        });

    modalClose.addEventListener('click', () => {

        modal.close();

    });

    modal.addEventListener('close', () => {

        formAktif = null;

    });

    modalConfirm.addEventListener('click', () => {

        if (!formAktif) return;

        modalConfirm.disabled = true;

        modalClose.disabled = true;

        modalConfirm.textContent = 'Memproses...';

        formAktif.submit();

    });

})();

</script>

<?php require $root . '/includes/staff/footer.php'; ?>

</body>
</html>