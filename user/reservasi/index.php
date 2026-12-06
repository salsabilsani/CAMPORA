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

function reservasiTanggal($tanggal, bool $jam = false): string
{
    if (!$tanggal) {
        return '—';
    }

    $waktu = strtotime($tanggal);

    if ($waktu === false) {
        return '—';
    }

    return date(
        $jam ? 'd/m/Y H:i' : 'd/m/Y',
        $waktu
    ) . ($jam ? ' WIB' : '');
}

// ==================================================
// STATUS RESERVASI
// ==================================================

function reservasiStatus(array $item): array
{
    if ($item['status_pembayaran'] === 'kedaluwarsa') {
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
        && $item['status_pembayaran'] === 'menunggu'
    ) {
        return ['Belum dibayar', 'waiting'];
    }

    if (
        $item['status_reservasi'] === 'menunggu_persetujuan'
        && $item['status_pembayaran'] !== 'berhasil'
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
// KATEGORI RESERVASI
// ==================================================

function kategoriReservasi(array $item): string
{
    $status = $item['status_reservasi'];

    // Pembayaran kedaluwarsa masuk riwayat.

    if ($item['status_pembayaran'] === 'kedaluwarsa') {
        return 'riwayat';
    }

    if ($item['status_refund'] === 'diproses') {
        return 'refund_pending';
    }

    if (
        $status === 'menunggu_persetujuan'
        && $item['status_pembayaran'] === 'menunggu'
    ) {
        return 'menunggu_pembayaran';
    }

    if (
        (
            $status === 'menunggu_persetujuan'
            && $item['status_pembayaran'] === 'berhasil'
        )
        || in_array(
            $status,
            ['confirmed', 'diambil', 'pengembalian'],
            true
        )
    ) {
        return 'aktif';
    }

    if (
        in_array(
            $status,
            ['selesai', 'ditolak_admin', 'cancelled'],
            true
        )
    ) {
        return 'riwayat';
    }

    return 'lainnya';
}

// ==================================================
// FILTER DAN PENCARIAN
// ==================================================

$daftarTab = [
    'semua' => 'Semua',
    'menunggu_pembayaran' => 'Belum Dibayar',
    'aktif' => 'Aktif',
    'refund_pending' => 'Menunggu Refund',
    'riwayat' => 'Riwayat',
];

$filter = $_GET['status'] ?? 'semua';

if (!is_string($filter) || !isset($daftarTab[$filter])) {
    $filter = 'semua';
}

$cari = $_GET['q'] ?? '';

$cari = is_string($cari)
    ? trim(substr($cari, 0, 100))
    : '';

$idDetail = filter_input(
    INPUT_GET,
    'id',
    FILTER_VALIDATE_INT
);

$jumlahTab = array_fill_keys(
    array_keys($daftarTab),
    0
);

$semuaReservasi = [];
$reservasi = [];

$error = '';

// ==================================================
// AMBIL DATA RESERVASI USER
// ==================================================

try {

    $stmt = $koneksi->prepare("
        SELECT
            r.id_reservasi,
            r.kode_booking,
            r.tanggal_mulai,
            r.tanggal_akhir,
            r.batas_kembali,
            r.total_sewa,
            r.status_reservasi,
            r.dibuat_pada,

            p.status_pembayaran,
            p.nominal AS nominal_pembayaran,

            pc.status_pengajuan,
            pc.alasan_user,
            pc.catatan_staff,

            rf.id_refund,
            rf.status_refund,
            rf.nominal AS nominal_refund,
            rf.catatan_administrasi AS catatan_refund,
            rf.diselesaikan_pada,
            rf.catatan_konfirmasi,

            CASE
                WHEN rf.bukti_refund IS NOT NULL
                AND CHAR_LENGTH(rf.bukti_refund) > 0
                THEN 1
                ELSE 0
            END AS ada_bukti_refund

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

        ORDER BY
            r.dibuat_pada DESC,
            r.id_reservasi DESC
    ");

    $stmt->bind_param('i', $idPengguna);
    $stmt->execute();

    $semuaReservasi = $stmt->get_result()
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
            d.tarif_harian_saat_pesan,
            d.subtotal

        FROM detail_reservasi d

        INNER JOIN reservasi r
            ON r.id_reservasi = d.id_reservasi

        WHERE r.id_pengguna = ?

        ORDER BY
            d.id_reservasi,
            d.id_detail
    ");

    $stmtDetail->bind_param('i', $idPengguna);
    $stmtDetail->execute();

    $daftarDetail = $stmtDetail->get_result()
        ->fetch_all(MYSQLI_ASSOC);

    $stmtDetail->close();

    $detailPerReservasi = [];

    foreach ($daftarDetail as $detail) {

        $detailPerReservasi[
            (int) $detail['id_reservasi']
        ][] = $detail;
    }

    // ==============================================
    // MENGHITUNG TAB DAN MENYARING DATA
    // ==============================================

    foreach ($semuaReservasi as $item) {

        $item['detail_item'] =
            $detailPerReservasi[
                (int) $item['id_reservasi']
            ] ?? [];

        $kategori = kategoriReservasi($item);

        $jumlahTab['semua']++;

        if (isset($jumlahTab[$kategori])) {
            $jumlahTab[$kategori]++;
        }

        if (
            $filter !== 'semua'
            && $filter !== $kategori
        ) {
            continue;
        }

        // Pencarian kode booking dan nama barang.

        $teksPencarian = $item['kode_booking'];

        foreach ($item['detail_item'] as $detail) {

            $teksPencarian .= ' '
                . $detail['nama_item_saat_pesan'];
        }

        if (
            $cari !== ''
            && stripos($teksPencarian, $cari) === false
        ) {
            continue;
        }

        $reservasi[] = $item;
    }

} catch (Throwable $e) {

    error_log(
        'CAMPORA Reservasi User: '
        . $e->getMessage()
    );

    $error =
        'Data reservasi gagal dimuat. '
        . 'Silakan muat ulang halaman.';
}

// ==================================================
// NOTIFIKASI PEMBATALAN
// ==================================================

$hasilPengajuan = $_GET['pengajuan'] ?? '';

$pesanPengajuan = '';

$pesanError = [

    'metode_tidak_valid' =>
        'Metode pengajuan tidak valid.',

    'reservasi_tidak_valid' =>
        'Reservasi tidak valid.',

    'reservasi_tidak_ditemukan' =>
        'Reservasi tidak ditemukan.',

    'status_tidak_bisa_dibatalkan' =>
        'Reservasi tidak dapat dibatalkan pada status ini.',

    'waktu_reservasi_tidak_valid' =>
        'Waktu reservasi tidak valid.',

    'batas_waktu_habis' =>
        'Batas pengajuan pembatalan telah berakhir.',

    'pengajuan_sudah_ada' =>
        'Pengajuan pembatalan sudah tersedia.',

    'gagal' =>
        'Pengajuan gagal diproses. Silakan coba kembali.',
];

if ($hasilPengajuan === 'berhasil') {

    $pesanPengajuan =
        'Pengajuan pembatalan berhasil dikirim. '
        . 'Silakan tunggu keputusan petugas.';

} elseif (
    is_string($hasilPengajuan)
    && isset($pesanError[$hasilPengajuan])
) {

    $pesanPengajuan = $pesanError[$hasilPengajuan];
}

?>

<!DOCTYPE html>
<html lang="id">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1">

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
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            color: var(--ink);
            background: var(--paper);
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

        input, button {
            font: inherit;
        }

        button {
            cursor: pointer;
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
            width: min(1080px, calc(100% - 40px));
            margin: 38px auto 50px;
        }

        .page-heading {
            margin-bottom: 25px;
        }

        .page-heading h1 {
            font-size: clamp(30px, 4vw, 43px);
            letter-spacing: -.04em;
        }

        .page-heading p {
            margin-top: 8px;
            color: var(--muted);
        }

        /* ==========================================
           FILTER STATUS
        ========================================== */

        .tabs {
            display: flex;
            flex-wrap: wrap;
            gap: 9px;
            margin-bottom: 20px;
        }

        .tab {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 10px 16px;
            border: 1px solid #e2cfc8;
            border-radius: 999px;
            background: var(--card);
            color: var(--plum);
            font-size: 13px;
            font-weight: 700;
            transition: background .18s ease;
        }

        .tab:hover {
            background: #efdfd9;
        }

        .tab.selected {
            background: var(--plum);
            border-color: var(--plum);
            color: white;
        }

        .tab-count {
            font-size: 11px;
            padding: 2px 7px;
            border-radius: 999px;
            background: #73255315;
        }

        .tab.selected .tab-count {
            background: #ffffff25;
        }

        /* ==========================================
           PENCARIAN
        ========================================== */

        .search-form {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 22px;
        }

        .search-input {
            flex: 1;
            min-width: 0;
            padding: 13px 17px;
            border: 1px solid var(--border);
            border-radius: 14px;
            background: #fffdf9;
            color: var(--ink);
            font-size: 14px;
        }

        .result-info {
            margin-bottom: 14px;
            font-size: 13px;
            color: var(--muted);
        }

        /* ==========================================
           TOMBOL
        ========================================== */

        .btn {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            gap: 7px;
            padding: 11px 18px;
            border: 1px solid transparent;
            border-radius: 999px;
            font-size: 13px;
            font-weight: 750;
        }

        .btn-pink {
            color: var(--ink);
            background: linear-gradient(
                145deg,
                #ff9bb8,
                #ff5c8d
            );
        }

        .btn-plum {
            background: var(--plum);
            color: white;
        }

        .btn-outline {
            border-color: #dfcfc2;
            background: var(--card);
            color: var(--plum);
        }

        .btn:hover {
            filter: brightness(.97);
        }

        .btn:disabled {
            opacity: .6;
            cursor: not-allowed;
        }

        /* ==========================================
           NOTIFIKASI
        ========================================== */

        .notice {
            padding: 15px 18px;
            margin-bottom: 20px;
            border-radius: 13px;
            font-size: 14px;
        }

        .notice.success {
            background: #e0efe7;
            color: #215a47;
        }

        .notice.danger {
            background: #ffe3e7;
            color: #a1324d;
        }

        /* ==========================================
           DAFTAR RESERVASI
        ========================================== */

        .booking-list {
            display: grid;
            gap: 15px;
        }

        .booking-card {
            border: 1px solid var(--border);
            border-radius: 20px;
            background: var(--card);
            box-shadow: 0 5px 15px #43293d0d;
            overflow: hidden;
        }

        .booking-summary {
            display: block;
            padding: 22px;
            cursor: pointer;
            list-style: none;
        }

        .booking-summary::-webkit-details-marker {
            display: none;
        }

        .booking-summary:hover {
            background: #fcf2e9;
        }

        .summary-top,
        .summary-bottom {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
        }

        .booking-code {
            color: var(--plum);
            font-size: 16px;
            font-weight: 850;
            overflow-wrap: anywhere;
        }

        .booking-created {
            margin-top: 5px;
            font-size: 12px;
            color: var(--muted);
        }

        .summary-items {
            margin: 15px 0;
            color: var(--muted);
            font-size: 14px;
            overflow-wrap: anywhere;
        }

        .summary-price {
            font-size: 18px;
            font-weight: 800;
        }

        .summary-bottom small {
            display: block;
            color: var(--muted);
            font-size: 12px;
        }

        .detail-toggle {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 9px 15px;
            border: 1px solid #dfcfc2;
            border-radius: 999px;
            color: var(--plum);
            font-size: 13px;
            font-weight: 700;
        }

        .detail-toggle svg {
            width: 17px;
            height: 17px;
            transition: transform .2s;
        }

        .booking-card[open] .detail-toggle svg {
            transform: rotate(180deg);
        }

        .toggle-close {
            display: none;
        }

        .booking-card[open] .toggle-open {
            display: none;
        }

        .booking-card[open] .toggle-close {
            display: inline;
        }

        /* ==========================================
           STATUS
        ========================================== */

        .status {
            display: inline-block;
            padding: 6px 11px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 750;
        }

        .status.waiting {
            background: #f7ead0;
            color: #80501b;
        }

        .status.success {
            background: #e0efe7;
            color: #215a47;
        }

        .status.active {
            background: #dfebf2;
            color: #31586f;
        }

        .status.danger {
            background: #f9e0e5;
            color: #a82240;
        }

        /* ==========================================
           DETAIL RESERVASI
        ========================================== */

        .booking-content {
            padding: 23px;
            border-top: 1px solid var(--border);
        }

        .booking-info {
            display: grid;
            grid-template-columns:
                repeat(3, minmax(0, 1fr));
            gap: 18px;
            margin-bottom: 24px;
        }

        .info-label {
            display: block;
            color: var(--muted);
            font-size: 12px;
            margin-bottom: 5px;
        }

        .info-value {
            font-size: 14px;
        }

        .detail-title {
            font-size: 15px;
            margin-bottom: 12px;
        }

        .item-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 13px 15px;
            border-radius: 12px;
            background: #f7eee6;
            margin-bottom: 9px;
        }

        .item-name {
            font-size: 14px;
            font-weight: 750;
        }

        .item-sub {
            margin-top: 4px;
            font-size: 12px;
            color: var(--muted);
        }

        .item-price {
            font-size: 14px;
            font-weight: 750;
            white-space: nowrap;
        }

        .booking-total {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            margin-top: 20px;
            padding-top: 17px;
            border-top: 1px solid var(--border);
            font-size: 14px;
            font-weight: 800;
        }

        /* ==========================================
           PEMBAYARAN DAN REFUND
        ========================================== */

        .payment-panel {
            margin-top: 20px;
            padding: 18px;
            border: 1px solid var(--border);
            border-radius: 15px;
            background: #fffdf9;
        }

        .payment-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
        }

        .description {
            margin: 12px 0;
            color: var(--muted);
            font-size: 13px;
            line-height: 1.7;
            overflow-wrap: anywhere;
        }

        .refund-panel,
        .cancel-panel {
            margin-top: 15px;
            padding: 16px;
            border: 1px solid var(--border);
            border-radius: 14px;
        }

        .refund-panel {
            background: #f7eee6;
        }

        .refund-panel h3,
        .cancel-panel h3 {
            margin-bottom: 12px;
            color: var(--plum);
            font-size: 15px;
        }

        .refund-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            margin-bottom: 12px;
            font-size: 13px;
        }

        .refund-row > span:first-child {
            color: var(--muted);
        }

        .refund-note {
            margin: 10px 0;
            color: var(--muted);
            font-size: 13px;
            line-height: 1.7;
            overflow-wrap: anywhere;
        }

        /* ==========================================
           PEMBAYARAN KEDALUWARSA
        ========================================== */

        .expired-notice {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            margin: 16px 0;
            padding: 16px;
            border: 1px solid #f0c4ce;
            border-radius: 13px;
            background: #fce8eb;
            color: #a1324d;
        }

        .expired-notice svg {
            width: 22px;
            height: 22px;
            flex-shrink: 0;
            margin-top: 2px;
        }

        .expired-notice strong {
            display: block;
            font-size: 14px;
            margin-bottom: 7px;
        }

        .expired-notice p {
            font-size: 13px;
            line-height: 1.7;
        }

        /* ==========================================
           RESERVASI KOSONG
        ========================================== */

        .empty-state {
            padding: 45px 20px;
            border: 1px solid var(--border);
            border-radius: 20px;
            background: var(--card);
            text-align: center;
        }

        .empty-state h2 {
            font-size: 22px;
        }

        .empty-state p {
            margin: 10px 0 20px;
            color: var(--muted);
        }

        /* ==========================================
           MODAL PEMBATALAN
        ========================================== */

        .cancel-modal {
            width: min(460px, calc(100% - 32px));
            padding: 28px;
            border: 1px solid var(--border);
            border-radius: 22px;
            background: var(--card);
            color: var(--ink);
            box-shadow: 0 20px 60px #14203040;
        }

        .cancel-modal::backdrop {
            background: #14203088;
        }

        .cancel-modal h2 {
            margin-bottom: 12px;
            font-size: 24px;
        }

        .modal-warning {
            padding: 14px;
            margin-top: 18px;
            border-radius: 12px;
            background: #f7eee6;
            color: var(--muted);
            font-size: 13px;
        }

        .modal-actions {
            display: flex;
            justify-content: flex-end;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 22px;
        }

        /* ==========================================
           RESPONSIVE
        ========================================== */

        @media (max-width: 650px) {

            .page {
                width: calc(100% - 24px);
                margin-top: 24px;
            }

            .booking-summary,
            .booking-content {
                padding: 16px;
            }

            .booking-info {
                grid-template-columns:
                    repeat(2, minmax(0, 1fr));
            }

            .tabs {
                gap: 6px;
            }

            .tab {
                padding: 8px 11px;
                font-size: 12px;
            }

            .search-form {
                flex-wrap: wrap;
            }

            .search-input {
                flex-basis: 100%;
            }

            .refund-row {
                flex-wrap: wrap;
            }

            .item-row {
                align-items: flex-start;
                flex-wrap: wrap;
            }

        }

    </style>

</head>

<body>

<?php require $root . '/includes/user/header.php'; ?>

<main class="page">

    <!-- JUDUL HALAMAN -->

    <header class="page-heading">

        <h1>Reservasi Saya</h1>

        <p>
            Pantau seluruh reservasi dan status penyewaanmu.
        </p>

    </header>

    <!-- NOTIFIKASI PENGAJUAN -->

    <?php if ($pesanPengajuan !== ''): ?>

        <div
            class="notice <?= $hasilPengajuan === 'berhasil'
                ? 'success'
                : 'danger' ?>"
            role="status"
        >

            <?= reservasiEscape($pesanPengajuan) ?>

        </div>

    <?php endif; ?>

    <?php if ($error !== ''): ?>

        <div class="notice danger" role="alert">

            <?= reservasiEscape($error) ?>

        </div>

    <?php else: ?>

        <!-- FILTER TAB -->

        <nav class="tabs" aria-label="Filter reservasi">

            <?php foreach ($daftarTab as $key => $label): ?>

                <?php

                $url = 'index.php?' . http_build_query([
                    'status' => $key,
                    'q' => $cari
                ]);

                ?>

                <a
                    class="tab <?= $filter === $key
                        ? 'selected'
                        : '' ?>"

                    href="<?= reservasiEscape($url) ?>"

                    <?= $filter === $key
                        ? 'aria-current="page"'
                        : '' ?>
                >

                    <?= reservasiEscape($label) ?>

                    <span class="tab-count">

                        <?= $jumlahTab[$key] ?>

                    </span>

                </a>

            <?php endforeach; ?>

        </nav>

        <!-- PENCARIAN -->

        <form
            method="GET"
            action="index.php"
            class="search-form"
        >

            <input
                type="hidden"
                name="status"
                value="<?= reservasiEscape($filter) ?>"
            >

            <input
                class="search-input"
                type="search"
                name="q"
                value="<?= reservasiEscape($cari) ?>"
                placeholder="Cari kode booking atau barang..."
                maxlength="100"
                aria-label="Cari reservasi"
            >

            <button class="btn btn-plum" type="submit">

                Cari

            </button>

            <?php if ($cari !== ''): ?>

                <a
                    class="btn btn-outline"
                    href="index.php?status=<?= reservasiEscape($filter) ?>"
                >

                    Reset

                </a>

            <?php endif; ?>

        </form>

        <p class="result-info">

            Menampilkan <?= count($reservasi) ?> reservasi.

        </p>

        <!-- RESERVASI KOSONG -->

        <?php if (!$reservasi): ?>

            <div class="empty-state">

                <?php if (!$semuaReservasi): ?>

                    <h2>Belum ada reservasi</h2>

                    <p>
                        Yuk, pilih perlengkapan camping
                        yang kamu butuhkan.
                    </p>

                    <a
                        class="btn btn-pink"
                        href="../../index.php#katalog"
                    >

                        Jelajahi Katalog

                    </a>

                <?php else: ?>

                    <h2>Tidak ada reservasi</h2>

                    <p>
                        Tidak ada reservasi yang sesuai
                        dengan filter atau pencarian.
                    </p>

                    <a
                        class="btn btn-outline"
                        href="index.php"
                    >

                        Lihat Semua Reservasi

                    </a>

                <?php endif; ?>

            </div>

        <?php else: ?>

            <div class="booking-list">

                <?php foreach ($reservasi as $item): ?>

                    <?php

                    $id = (int) $item['id_reservasi'];

                    [$labelStatus, $kelasStatus] =
                        reservasiStatus($item);

                    $statusReservasi =
                        $item['status_reservasi'];

                    $statusBayar =
                        $item['status_pembayaran'] ?? '';

                    $statusRefund =
                        $item['status_refund'] ?? '';

                    $statusPengajuan =
                        $item['status_pengajuan'] ?? '';

                    $sudahBayar =
                        $statusBayar === 'berhasil';

                    $kedaluwarsa =
                        $statusBayar === 'kedaluwarsa';

                    $tidakAktif = in_array(
                        $statusReservasi,
                        ['ditolak_admin', 'cancelled'],
                        true
                    );

                    $bolehBayar =
                        !$kedaluwarsa

                        && $statusReservasi
                            === 'menunggu_persetujuan'

                        && $statusBayar === 'menunggu';

                    // Batas pengajuan pembatalan 30 menit.

                    $dibuat = strtotime(
                        $item['dibuat_pada']
                    );

                    $dalamBatasPembatalan =
                        $dibuat !== false
                        && time() >= $dibuat
                        && time() <= $dibuat + 1800;

                    $bolehBatal =
                        !$kedaluwarsa

                        && $statusReservasi
                            === 'menunggu_persetujuan'

                        && $dalamBatasPembatalan

                        && $statusPengajuan === '';

                    // Ringkasan barang.

                    $ringkasanBarang = [];

                    foreach ($item['detail_item'] as $detail) {

                        $ringkasanBarang[] =
                            $detail['nama_item_saat_pesan']

                            . ' × '

                            . (int) $detail['jumlah'];
                    }

                    // Status asli reservasi.

                    $statusAsli = $kedaluwarsa
                        ? 'Dibatalkan otomatis'
                        : match ($statusReservasi) {

                            'menunggu_persetujuan' =>
                                $sudahBayar
                                    ? 'Menunggu persetujuan'
                                    : 'Belum dibayar',

                            'confirmed' =>
                                'Menunggu pengambilan',

                            'diambil' =>
                                'Sedang disewa',

                            'pengembalian' =>
                                'Proses pengembalian',

                            'selesai' =>
                                'Selesai',

                            'ditolak_admin' =>
                                'Ditolak admin',

                            'cancelled' =>
                                'Dibatalkan',

                            default =>
                                'Status tidak diketahui',
                        };

                    // Label pembayaran.

                    [$labelBayar, $kelasBayar] =
                        match ($statusBayar) {

                            'berhasil' => [
                                'Pembayaran berhasil',
                                'success'
                            ],

                            'menunggu' => [
                                'Menunggu pembayaran',
                                'waiting'
                            ],

                            'kedaluwarsa' => [
                                'Pembayaran kedaluwarsa',
                                'danger'
                            ],

                            default => [
                                'Belum ada pembayaran',
                                'waiting'
                            ],
                        };

                    ?>

                    <details
                        class="booking-card"
                        id="reservasi-<?= $id ?>"

                        <?= $idDetail === $id
                            ? 'open'
                            : '' ?>
                    >

                        <!-- RINGKASAN RESERVASI -->

                        <summary class="booking-summary">

                            <div class="summary-top">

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

                                <span class="status <?= reservasiEscape(
                                    $kelasStatus
                                ) ?>">

                                    <?= reservasiEscape(
                                        $labelStatus
                                    ) ?>

                                </span>

                            </div>

                            <p class="summary-items">

                                <?= reservasiEscape(
                                    $ringkasanBarang
                                        ? implode(
                                            ' · ',
                                            $ringkasanBarang
                                        )
                                        : 'Detail barang belum tersedia.'
                                ) ?>

                            </p>

                            <div class="summary-bottom">

                                <div>

                                    <small>Total sewa</small>

                                    <strong class="summary-price">

                                        <?= reservasiRupiah(
                                            $item['total_sewa']
                                        ) ?>

                                    </strong>

                                </div>

                                <span class="detail-toggle">

                                    <span class="toggle-open">

                                        Lihat Detail

                                    </span>

                                    <span class="toggle-close">

                                        Tutup Detail

                                    </span>

                                    <svg
                                        viewBox="0 0 24 24"
                                        fill="none"
                                        stroke="currentColor"
                                        stroke-width="2"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        aria-hidden="true"
                                    >

                                        <path d="m6 9 6 6 6-6"/>

                                    </svg>

                                </span>

                            </div>

                        </summary>

                        <!-- DETAIL RESERVASI -->

                        <div class="booking-content">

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

                                        Batas pengembalian

                                    </span>

                                    <strong class="info-value">

                                        <?= reservasiTanggal(
                                            $item['batas_kembali'],
                                            true
                                        ) ?>

                                    </strong>

                                </div>

                                <div>

                                    <span class="info-label">

                                        Status reservasi

                                    </span>

                                    <strong class="info-value">

                                        <?= reservasiEscape(
                                            $statusAsli
                                        ) ?>

                                    </strong>

                                </div>

                            </div>

                            <!-- DETAIL BARANG -->

                            <h3 class="detail-title">

                                Barang dan paket yang dipesan

                            </h3>

                            <?php if (!$item['detail_item']): ?>

                                <p class="description">

                                    Detail barang belum tersedia.

                                </p>

                            <?php endif; ?>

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

                                    <strong class="item-price">

                                        <?= reservasiRupiah(
                                            $detail['subtotal']
                                        ) ?>

                                    </strong>

                                </div>

                            <?php endforeach; ?>

                            <!-- TOTAL RESERVASI -->

                            <div class="booking-total">

                                <span>Total reservasi</span>

                                <strong>

                                    <?= reservasiRupiah(
                                        $item['total_sewa']
                                    ) ?>

                                </strong>

                            </div>

                            <!-- PEMBAYARAN QRIS -->

                            <section class="payment-panel">

                                <div class="payment-heading">

                                    <strong>Pembayaran QRIS</strong>

                                    <span class="status <?= reservasiEscape(
                                        $kelasBayar
                                    ) ?>">

                                        <?= reservasiEscape(
                                            $labelBayar
                                        ) ?>

                                    </span>

                                </div>

                                <!-- PEMBAYARAN KEDALUWARSA -->

                                <?php if ($kedaluwarsa): ?>

                                    <div class="expired-notice">

                                        <svg
                                            viewBox="0 0 24 24"
                                            fill="none"
                                            stroke="currentColor"
                                            stroke-width="1.8"
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            aria-hidden="true"
                                        >

                                            <circle cx="12" cy="12" r="9"/>

                                            <path d="M12 7v5l3 2"/>

                                        </svg>

                                        <div>

                                            <strong>

                                                Batas pembayaran telah habis

                                            </strong>

                                            <p>

                                                Reservasi dibatalkan otomatis
                                                karena pembayaran tidak
                                                diselesaikan dalam waktu

                                                <?= CAMPORA_BATAS_BAYAR ?>

                                                menit.

                                            </p>

                                            <p style="margin-top:6px;">

                                                Alokasi perlengkapan telah
                                                dilepas kembali. Tidak ada
                                                pengembalian dana karena
                                                pembayaran belum dilakukan.

                                            </p>

                                        </div>

                                    </div>

                                    <a
                                        class="btn btn-pink"
                                        href="../../index.php#katalog"
                                    >

                                        Buat Reservasi Baru →

                                    </a>

                                <?php else: ?>

                                    <p class="description">

                                        <?php if (
                                            $statusReservasi
                                            === 'ditolak_admin'
                                        ): ?>

                                            Reservasi ini ditolak oleh admin.

                                        <?php elseif (
                                            $statusReservasi
                                            === 'cancelled'
                                        ): ?>

                                            Reservasi ini telah dibatalkan.

                                        <?php elseif ($sudahBayar): ?>

                                            Pembayaran simulasi telah
                                            dikonfirmasi.

                                        <?php elseif ($bolehBayar): ?>

                                            Selesaikan pembayaran QRIS
                                            dalam waktu

                                            <?= CAMPORA_BATAS_BAYAR ?>

                                            menit sejak reservasi dibuat.

                                        <?php else: ?>

                                            Informasi pembayaran
                                            belum tersedia.

                                        <?php endif; ?>

                                    </p>

                                    <?php if ($bolehBayar): ?>

                                        <a
                                            class="btn btn-pink"
                                            href="qris.php?id=<?= $id ?>"
                                        >

                                            Lanjutkan Pembayaran

                                        </a>

                                    <?php endif; ?>

                                <?php endif; ?>

                                <!-- INFORMASI REFUND -->

                                <?php if (
                                    !$kedaluwarsa

                                    && (
                                        $statusRefund !== ''
                                        || ($tidakAktif && $sudahBayar)
                                    )
                                ): ?>

                                    <?php

                                    [$labelRefund, $kelasRefund] =
                                        match ($statusRefund) {

                                            'berhasil' => [
                                                'Refund berhasil',
                                                'success'
                                            ],

                                            'diproses' => [
                                                'Menunggu refund',
                                                'waiting'
                                            ],

                                            'ditolak' => [
                                                'Refund ditolak',
                                                'danger'
                                            ],

                                            default => [
                                                'Belum tersedia',
                                                'waiting'
                                            ],
                                        };

                                    ?>

                                    <section class="refund-panel">

                                        <h3>Informasi Refund</h3>

                                        <div class="refund-row">

                                            <span>Jumlah dana</span>

                                            <strong>

                                                <?= $item['nominal_refund'] !== null

                                                    ? reservasiRupiah(
                                                        $item['nominal_refund']
                                                    )

                                                    : 'Belum tersedia' ?>

                                            </strong>

                                        </div>

                                        <div class="refund-row">

                                            <span>Status refund</span>

                                            <span class="status <?= reservasiEscape(
                                                $kelasRefund
                                            ) ?>">

                                                <?= reservasiEscape(
                                                    $labelRefund
                                                ) ?>

                                            </span>

                                        </div>

                                        <p class="refund-note">

                                            <?= match ($statusRefund) {

                                                'berhasil' =>
                                                    'Refund simulasi telah dikonfirmasi berhasil oleh admin.',

                                                'diproses' =>
                                                    'Dana sedang dalam proses pengembalian oleh admin.',

                                                'ditolak' =>
                                                    'Refund ditolak. Silakan hubungi admin.',

                                                default =>
                                                    'Informasi refund belum tersedia. Silakan hubungi admin.',
                                            } ?>

                                        </p>

                                        <?php if (
                                            !empty($item['catatan_refund'])
                                        ): ?>

                                            <p class="refund-note">

                                                <strong>

                                                    Catatan admin:

                                                </strong>

                                                <?= nl2br(reservasiEscape(
                                                    $item['catatan_refund']
                                                )) ?>

                                            </p>

                                        <?php endif; ?>

                                        <?php if (
                                            $statusRefund === 'berhasil'
                                        ): ?>

                                            <div class="refund-row">

                                                <span>

                                                    Refund selesai pada

                                                </span>

                                                <strong>

                                                    <?= reservasiTanggal(
                                                        $item['diselesaikan_pada'],
                                                        true
                                                    ) ?>

                                                </strong>

                                            </div>

                                            <?php if (
                                                !empty($item['catatan_konfirmasi'])
                                            ): ?>

                                                <p class="refund-note">

                                                    <strong>

                                                        Catatan konfirmasi:

                                                    </strong>

                                                    <br>

                                                    <?= nl2br(reservasiEscape(
                                                        $item['catatan_konfirmasi']
                                                    )) ?>

                                                </p>

                                            <?php endif; ?>

                                            <?php if (
                                                (int) $item['ada_bukti_refund'] === 1

                                                && (int) $item['id_refund'] > 0
                                            ): ?>

                                                <a
                                                    class="btn btn-pink"

                                                    href="../../akun/bukti_refund.php?id=<?= (int) $item['id_refund'] ?>"

                                                    target="_blank"

                                                    rel="noopener noreferrer"
                                                >

                                                    Lihat Bukti Refund ↗

                                                </a>

                                            <?php else: ?>

                                                <p class="refund-note">

                                                    Bukti refund belum tersedia.
                                                    Silakan hubungi admin.

                                                </p>

                                            <?php endif; ?>

                                        <?php endif; ?>

                                    </section>

                                <?php endif; ?>

                                <!-- PEMBATALAN RESERVASI -->

                                <?php if (
                                    !$kedaluwarsa

                                    && (
                                        $statusPengajuan !== ''

                                        || $statusReservasi
                                            === 'menunggu_persetujuan'
                                    )
                                ): ?>

                                    <section class="cancel-panel">

                                        <h3>

                                            Pembatalan Reservasi

                                        </h3>

                                        <?php if (
                                            $statusPengajuan === 'pending'
                                        ): ?>

                                            <p class="description">

                                                Pengajuan pembatalan sedang
                                                menunggu keputusan petugas.

                                            </p>

                                        <?php elseif (
                                            $statusPengajuan === 'approved'
                                        ): ?>

                                            <p class="description">

                                                Pengajuan pembatalan
                                                telah disetujui.

                                            </p>

                                        <?php elseif (
                                            $statusPengajuan === 'rejected'
                                        ): ?>

                                            <p class="description">

                                                Pengajuan pembatalan ditolak.

                                                <?php if (
                                                    !empty($item['catatan_staff'])
                                                ): ?>

                                                    <br>

                                                    <strong>

                                                        Catatan petugas:

                                                    </strong>

                                                    <?= reservasiEscape(
                                                        $item['catatan_staff']
                                                    ) ?>

                                                <?php endif; ?>

                                            </p>

                                        <?php elseif ($bolehBatal): ?>

                                            <p class="description">

                                                Kamu dapat mengajukan
                                                pembatalan dalam 30 menit
                                                setelah reservasi dibuat.

                                            </p>

                                            <form
                                                method="POST"
                                                action="ajukan_pembatalan.php"
                                                class="cancel-form"
                                            >

                                                <input
                                                    type="hidden"
                                                    name="id_reservasi"
                                                    value="<?= $id ?>"
                                                >

                                                <button
                                                    type="submit"
                                                    class="btn btn-plum"
                                                >

                                                    Ajukan Pembatalan

                                                </button>

                                            </form>

                                        <?php else: ?>

                                            <p class="description">

                                                Batas pengajuan pembatalan
                                                telah berakhir.

                                            </p>

                                        <?php endif; ?>

                                    </section>

                                <?php endif; ?>

                            </section>

                        </div>

                    </details>

                <?php endforeach; ?>

            </div>

        <?php endif; ?>

    <?php endif; ?>

</main>

<!-- ==================================================
     MODAL KONFIRMASI PEMBATALAN
================================================== -->

<dialog
    class="cancel-modal"
    id="cancelModal"
    aria-labelledby="cancelTitle"
>

    <h2 id="cancelTitle">

        Ajukan Pembatalan?

    </h2>

    <p class="description">

        Kamu yakin ingin mengajukan pembatalan
        reservasi ini?

    </p>

    <div class="modal-warning">

        <strong>Perhatian:</strong>

        Pengajuan pembatalan tidak langsung membatalkan
        reservasi. Petugas akan memeriksa dan memberikan
        keputusan terlebih dahulu.

    </div>

    <div class="modal-actions">

        <button
            class="btn btn-outline"
            type="button"
            id="cancelClose"
            autofocus
        >

            Tidak, Kembali

        </button>

        <button
            class="btn btn-plum"
            type="button"
            id="cancelConfirm"
        >

            Ya, Ajukan

        </button>

    </div>

</dialog>

<script>

(() => {

    const modal = document.getElementById(
        'cancelModal'
    );

    const closeButton = document.getElementById(
        'cancelClose'
    );

    const confirmButton = document.getElementById(
        'cancelConfirm'
    );

    let activeForm = null;

    // ==========================================
    // KONFIRMASI PENGAJUAN PEMBATALAN
    // ==========================================

    document.querySelectorAll('.cancel-form')
        .forEach(form => {

            form.addEventListener('submit', event => {

                event.preventDefault();

                activeForm = form;

                modal.showModal();

            });

        });

    closeButton.addEventListener('click', () => {

        modal.close();

    });

    modal.addEventListener('close', () => {

        activeForm = null;

        confirmButton.disabled = false;

        closeButton.disabled = false;

        confirmButton.textContent = 'Ya, Ajukan';

    });

    // Menutup modal jika klik di luar.

    modal.addEventListener('click', event => {

        if (event.target === modal) {

            const rect = modal.getBoundingClientRect();

            if (
                event.clientX < rect.left

                || event.clientX > rect.right

                || event.clientY < rect.top

                || event.clientY > rect.bottom
            ) {

                modal.close();

            }
        }

    });

    // Mengirim pengajuan pembatalan.

    confirmButton.addEventListener('click', () => {

        if (!activeForm) return;

        confirmButton.disabled = true;

        closeButton.disabled = true;

        confirmButton.textContent = 'Mengirim...';

        activeForm.submit();

    });

    // ==========================================
    // OTOMATIS MEMBUKA DETAIL DARI DASHBOARD
    // ==========================================

    const targetId = <?= json_encode(
        $idDetail
            ? 'reservasi-' . $idDetail
            : ''
    ) ?>;

    if (targetId) {

        const target = document.getElementById(
            targetId
        );

        if (target) {

            target.open = true;

            target.scrollIntoView({

                behavior: 'smooth',

                block: 'start'

            });

        }
    }

})();

</script>

<?php require $root . '/includes/user/footer.php'; ?>

</body>
</html>