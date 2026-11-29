<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/*
 * Pemeriksaan awal untuk memastikan pengalihan login tetap benar
 * dari halaman yang berada di dalam folder bertingkat.
 */
$idLogin = (int) ($_SESSION['pengguna']['id_pengguna'] ?? 0);

$stmtLogin = $koneksi->prepare(
    'SELECT id_pengguna
     FROM pengguna
     WHERE id_pengguna = ? AND aktif = 1'
);
$stmtLogin->bind_param('i', $idLogin);
$stmtLogin->execute();

$akunAktif = $stmtLogin->get_result()->fetch_assoc();
$stmtLogin->close();

if (!$akunAktif) {
    unset($_SESSION['pengguna'], $_SESSION['auth_token']);
    session_regenerate_id(true);

    header('Location: /campora/auth/login.php', true, 303);
    exit;
}

$petugas = wajibRole($koneksi, ['staff']);

function tsEscape($nilai): string
{
    return htmlspecialchars(
        (string) $nilai,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function tsRupiah($nilai): string
{
    return 'Rp' . number_format((float) $nilai, 0, ',', '.');
}

function tsTanggal(?string $nilai, bool $jam = false): string
{
    if ($nilai === null || $nilai === '') {
        return '—';
    }

    return (new DateTimeImmutable($nilai))->format(
        $jam ? 'd/m/Y H:i \W\I\B' : 'd/m/Y'
    );
}

function tsPetugas(?string $nama): string
{
    return $nama !== null && $nama !== ''
        ? $nama
        : 'Nama petugas tidak tersedia';
}

$labelStatus = [
    'menunggu_persetujuan' => 'Menunggu persetujuan',
    'confirmed'            => 'Disetujui',
    'diambil'              => 'Sedang disewa',
    'pengembalian'         => 'Proses pengembalian',
    'selesai'              => 'Selesai',
    'ditolak_admin'        => 'Ditolak admin',
    'cancelled'            => 'Dibatalkan',
];

$labelRefund = [
    'penolakan_admin' => 'Penolakan admin',
    'pembatalan_user' => 'Pembatalan penyewa',
];

$labelPemeriksaan = [
    'layak'  => 'Layak',
    'rusak'  => 'Rusak',
    'hilang' => 'Hilang',
];

$daftarTransaksi = [];
$itemPerReservasi = [];
$unitPerDetail = [];
$gagalMemuat = false;
$dalamTransaksi = false;

try {
    /*
     * Semua pembacaan menggunakan snapshot yang sama agar ringkasan,
     * pembayaran, dan rincian unit tidak saling berbeda saat dibaca.
     */
    $koneksi->query(
        'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'
    );

    $koneksi->begin_transaction(
        MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT
    );

    $dalamTransaksi = true;

    $sql = "
        SELECT
            r.id_reservasi,
            r.kode_booking,
            r.nama_kontak,
            r.email_kontak,
            r.telepon_kontak,
            r.tanggal_mulai,
            r.tanggal_akhir,
            r.batas_kembali,
            r.total_sewa,
            r.status_reservasi,
            r.dibuat_pada,
            r.diputuskan_pada,
            r.alasan_penolakan,
            r.diambil_pada,
            pemutus.nama AS nama_pemutus,
            penyerah.nama AS nama_penyerah,
            p.id_pembayaran,
            p.nominal AS total_dibayar,
            p.status_pembayaran,
            p.referensi_qris,
            p.dibayar_pada,
            f.id_refund,
            f.nominal AS total_refund,
            f.sumber_refund,
            f.diproses_pada AS waktu_refund,
            f.catatan_administrasi AS catatan_refund,
            pemroses_refund.nama AS nama_pemroses_refund,
            EXISTS (
                SELECT 1
                FROM pengajuan_pembatalan AS pp
                WHERE pp.id_reservasi = r.id_reservasi
                  AND pp.status_pengajuan = 'pending'
            ) AS pembatalan_pending
        FROM reservasi AS r
        LEFT JOIN pengguna AS pemutus
            ON pemutus.id_pengguna = r.diputuskan_oleh
        LEFT JOIN pengguna AS penyerah
            ON penyerah.id_pengguna = r.diserahkan_oleh
        LEFT JOIN pembayaran AS p
            ON p.id_reservasi = r.id_reservasi
        LEFT JOIN refund AS f
            ON f.id_pembayaran = p.id_pembayaran
        LEFT JOIN pengguna AS pemroses_refund
            ON pemroses_refund.id_pengguna = f.diproses_oleh
        ORDER BY r.dibuat_pada DESC, r.id_reservasi DESC
    ";

    $daftarTransaksi = $koneksi
        ->query($sql)
        ->fetch_all(MYSQLI_ASSOC);

    $sqlItem = "
        SELECT
            id_detail,
            id_reservasi,
            id_paket,
            nama_item_saat_pesan,
            jumlah,
            tarif_harian_saat_pesan,
            subtotal
        FROM detail_reservasi
        ORDER BY id_reservasi, id_detail
    ";

    $hasilItem = $koneksi->query($sqlItem);

    while ($item = $hasilItem->fetch_assoc()) {
        $idReservasi = (int) $item['id_reservasi'];
        $itemPerReservasi[$idReservasi][] = $item;
    }

    $hasilItem->free();

    $sqlUnit = "
        SELECT
            au.id_detail,
            au.id_alokasi,
            au.dilepas_pada,
            u.kode_unit,
            a.nama_alat,
            dp.status_penerimaan,
            dp.diterima_pada,
            dp.hasil_pemeriksaan,
            dp.diperiksa_pada,
            dp.hilang_dikonfirmasi_pada,
            dp.catatan,
            penerima.nama AS nama_penerima,
            pemeriksa.nama AS nama_pemeriksa
        FROM alokasi_unit AS au
        INNER JOIN unit_alat AS u
            ON u.id_unit = au.id_unit
        INNER JOIN alat AS a
            ON a.id_alat = u.id_alat
        LEFT JOIN detail_pengembalian AS dp
            ON dp.id_alokasi = au.id_alokasi
        LEFT JOIN pengguna AS penerima
            ON penerima.id_pengguna = dp.diterima_oleh
        LEFT JOIN pengguna AS pemeriksa
            ON pemeriksa.id_pengguna = dp.diperiksa_oleh
        ORDER BY au.id_detail, u.kode_unit, au.id_alokasi
    ";

    $hasilUnit = $koneksi->query($sqlUnit);

    while ($unit = $hasilUnit->fetch_assoc()) {
        $idDetail = (int) $unit['id_detail'];
        $unitPerDetail[$idDetail][] = $unit;
    }

    $hasilUnit->free();

    $koneksi->commit();
    $dalamTransaksi = false;
} catch (mysqli_sql_exception $e) {
    if ($dalamTransaksi) {
        try {
            $koneksi->rollback();
        } catch (mysqli_sql_exception $rollbackError) {
            error_log(
                'CAMPORA - rollback transaksi staf: '
                . $rollbackError->getMessage()
            );
        }
    }

    error_log(
        'CAMPORA - daftar transaksi staf: ' . $e->getMessage()
    );

    http_response_code(500);

    $gagalMemuat = true;
    $daftarTransaksi = [];
    $itemPerReservasi = [];
    $unitPerDetail = [];
}

$jumlahTransaksi = count($daftarTransaksi);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Transaksi Sewa Staf | CAMPORA</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: #f5efe9;
            color: #172636;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .ts-main {
            width: 100%;
            min-width: 0;
            max-width: 1600px;
            margin: 0 auto;
            padding: clamp(28px, 4.5vw, 64px)
                     clamp(16px, 4vw, 60px) 40px;
        }

        .ts-main h1 {
            margin: 0;
            font-size: clamp(30px, 3.2vw, 48px);
            line-height: 1.2;
        }

        .ts-summary {
            margin: 12px 0 8px;
            color: #66564c;
        }

        .ts-description {
            margin: 0 0 26px;
            color: #66564c;
            line-height: 1.6;
        }

        .ts-panel {
            overflow: hidden;
            border: 1px solid #e8cdbb;
            border-radius: 22px;
            background: #fffaf5;
        }

        .ts-filters {
            display: grid;
            grid-template-columns: minmax(0, 2fr) minmax(200px, 1fr);
            gap: 18px;
            padding: 24px;
        }

        .ts-filters label {
            display: block;
            margin-bottom: 8px;
            font-weight: 700;
        }

        .ts-filters input,
        .ts-filters select {
            width: 100%;
            min-height: 46px;
            padding: 11px 14px;
            border: 1px solid #ceab97;
            border-radius: 13px;
            background: #fffdf9;
            color: inherit;
            font: inherit;
        }

        .ts-main :focus-visible {
            outline: 3px solid #90315f;
            outline-offset: 3px;
        }

        .ts-scroll {
            overflow-x: auto;
        }

        .ts-table {
            width: 100%;
            min-width: 940px;
            border-collapse: collapse;
            text-align: left;
        }

        .ts-table > thead > tr > th,
        .ts-table > tbody > tr > td {
            padding: 18px 16px;
            vertical-align: middle;
        }

        .ts-table > thead > tr > th {
            background: #f2e6da;
            font-size: .92rem;
            white-space: nowrap;
        }

        .ts-table > tbody > tr > td {
            border-top: 1px solid #ead9cf;
        }

        .ts-code,
        .ts-money {
            white-space: nowrap;
        }

        .ts-small {
            display: block;
            margin-top: 5px;
            color: #66564c;
            font-size: .85rem;
            line-height: 1.5;
        }

        .ts-badge {
            display: inline-block;
            padding: 6px 11px;
            border-radius: 999px;
            background: #ece5de;
            color: #594940;
            font-size: .83rem;
            font-weight: 700;
            white-space: nowrap;
        }

        .ts-badge.menunggu_persetujuan {
            background: #faead1;
            color: #73480b;
        }

        .ts-badge.confirmed,
        .ts-badge.selesai {
            background: #e1efe7;
            color: #205841;
        }

        .ts-badge.diambil,
        .ts-badge.pengembalian {
            background: #e0edf8;
            color: #264f73;
        }

        .ts-badge.ditolak_admin,
        .ts-badge.cancelled {
            background: #f9e0e5;
            color: #982340;
        }

        .ts-button {
            padding: 9px 15px;
            border: 1px solid #ddbdcc;
            border-radius: 999px;
            background: #f3e4da;
            color: #81264f;
            font: inherit;
            font-size: .9rem;
            font-weight: 700;
            cursor: pointer;
            white-space: nowrap;
        }

        .ts-button:hover,
        .ts-button[aria-expanded="true"] {
            background: #f8dce8;
        }

        .ts-detail {
            background: #fcf5ee;
        }

        .ts-detail > td {
            padding: 24px !important;
        }

        .ts-detail h2 {
            margin: 0 0 18px;
            font-size: 1.15rem;
        }

        .ts-detail h3 {
            margin: 0 0 12px;
            font-size: 1rem;
        }

        .ts-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 18px;
            margin-bottom: 22px;
        }

        .ts-card {
            min-width: 0;
            padding: 18px;
            border: 1px solid #ead9cf;
            border-radius: 16px;
            background: #fffaf5;
        }

        .ts-card dl {
            margin: 0;
        }

        .ts-card dt {
            margin-top: 12px;
            color: #66564c;
            font-size: .85rem;
        }

        .ts-card dd {
            margin: 4px 0 0;
            line-height: 1.5;
            overflow-wrap: anywhere;
        }

        .ts-note {
            white-space: pre-wrap;
        }

        .ts-notice {
            margin: 0 0 20px;
            padding: 16px 18px;
            border-radius: 14px;
            background: #faead1;
            color: #73480b;
            line-height: 1.6;
        }

        .ts-error {
            background: #f9e0e5;
            color: #982340;
        }

        .ts-items {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
        }

        .ts-items th,
        .ts-items td {
            padding: 13px 12px;
            border-bottom: 1px solid #ead9cf;
            vertical-align: top;
        }

        .ts-items th {
            background: #f2e6da;
            font-size: .88rem;
        }

        .ts-items th:last-child {
            width: 40%;
        }

        .ts-units {
            margin: 0;
            padding-left: 18px;
        }

        .ts-units li + li {
            margin-top: 16px;
        }

        .ts-total {
            margin: 18px 0 0;
            text-align: right;
        }

        .ts-empty {
            padding: 32px 20px !important;
            color: #66564c;
            text-align: center;
            line-height: 1.6;
        }

        .ts-main [hidden] {
            display: none !important;
        }

        @media (max-width: 1100px) {
            .ts-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 760px) {
            .ts-main {
                padding: 26px 14px 30px;
            }

            .ts-filters {
                grid-template-columns: 1fr;
                padding: 18px;
            }

            .ts-detail > td {
                padding: 18px !important;
            }
        }
    </style>
</head>

<body class="campora-staff-layout">
<?php require $root . '/includes/staff/sidebar.php'; ?>

<main class="ts-main">
    <h1>Transaksi sewa</h1>

    <?php if ($gagalMemuat): ?>
        <p class="ts-notice ts-error" role="alert">
            Data transaksi belum dapat dimuat.
            Silakan muat ulang halaman.
        </p>
    <?php else: ?>
        <p class="ts-summary" id="ts-summary" aria-live="polite">
            <?= $jumlahTransaksi ?> transaksi
        </p>

        <p class="ts-description">
            Lihat riwayat pesanan, pembayaran, dan penanganan alat.
        </p>

        <section class="ts-panel" aria-label="Daftar transaksi sewa">
            <div class="ts-filters">
                <div>
                    <label for="ts-search">Cari transaksi</label>
                    <input
                        type="search"
                        id="ts-search"
                        placeholder="Kode pesanan atau nama penyewa"
                        aria-controls="ts-table"
                    >
                </div>

                <div>
                    <label for="ts-status">Status pesanan</label>
                    <select id="ts-status" aria-controls="ts-table">
                        <option value="">Semua status</option>

                        <?php foreach ($labelStatus as $nilai => $label): ?>
                            <option value="<?= tsEscape($nilai) ?>">
                                <?= tsEscape($label) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="ts-scroll">
                <table class="ts-table" id="ts-table">
                    <thead>
                    <tr>
                        <th scope="col">Kode pesanan</th>
                        <th scope="col">Nama penyewa</th>
                        <th scope="col">Mulai sewa</th>
                        <th scope="col">Status pesanan</th>
                        <th scope="col">Pembayaran</th>
                        <th scope="col">Aksi</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php foreach ($daftarTransaksi as $transaksi): ?>
                        <?php
                        $id = (int) $transaksi['id_reservasi'];
                        $status = $transaksi['status_reservasi'];

                        $kelasStatus = array_key_exists($status, $labelStatus)
                            ? $status
                            : '';

                        $adaPembayaran = $transaksi['id_pembayaran'] !== null;
                        $adaRefund = $transaksi['id_refund'] !== null;
                        $pending = (int) $transaksi['pembatalan_pending'] === 1;

                        $daftarItem = $itemPerReservasi[$id] ?? [];
                        ?>

                        <tr
                            data-transaksi
                            data-pencarian="<?= tsEscape(
                                $transaksi['kode_booking']
                                . ' '
                                . $transaksi['nama_kontak']
                            ) ?>"
                            data-status="<?= tsEscape($status) ?>"
                        >
                            <td>
                                <strong class="ts-code">
                                    <?= tsEscape($transaksi['kode_booking']) ?>
                                </strong>

                                <span class="ts-small">
                                    <?= tsEscape(tsTanggal(
                                        $transaksi['dibuat_pada'],
                                        true
                                    )) ?>
                                </span>
                            </td>

                            <td>
                                <?= tsEscape($transaksi['nama_kontak']) ?>
                            </td>

                            <td>
                                <?= tsEscape(tsTanggal(
                                    $transaksi['tanggal_mulai']
                                )) ?>
                            </td>

                            <td>
                                <span class="ts-badge <?= tsEscape($kelasStatus) ?>">
                                    <?= tsEscape($labelStatus[$status] ?? $status) ?>
                                </span>

                                <?php if ($pending): ?>
                                    <span class="ts-small">
                                        Pembatalan menunggu keputusan
                                    </span>
                                <?php endif; ?>
                            </td>

                            <td class="ts-money">
                                <?php if ($adaPembayaran): ?>
                                    <?= tsEscape(tsRupiah(
                                        $transaksi['total_dibayar']
                                    )) ?>

                                    <?php if ($adaRefund): ?>
                                        <span class="ts-small">
                                            Refund
                                            <?= tsEscape(tsRupiah(
                                                $transaksi['total_refund']
                                            )) ?>
                                        </span>
                                    <?php endif; ?>
                                <?php else: ?>
                                    Belum tercatat
                                <?php endif; ?>
                            </td>

                            <td>
                                <button
                                    type="button"
                                    class="ts-button"
                                    data-detail
                                    aria-expanded="false"
                                    aria-controls="ts-detail-<?= $id ?>"
                                    aria-label="Detail pesanan <?= tsEscape(
                                        $transaksi['kode_booking']
                                    ) ?>"
                                >Detail</button>
                            </td>
                        </tr>

                        <tr
                            id="ts-detail-<?= $id ?>"
                            class="ts-detail"
                            hidden
                        >
                            <td colspan="6">
                                <h2>
                                    Rincian
                                    <?= tsEscape($transaksi['kode_booking']) ?>
                                </h2>

                                <?php if ($pending): ?>
                                    <p class="ts-notice">
                                        Penyewa mengajukan pembatalan dan
                                        masih menunggu keputusan.
                                        Penyerahan alat ditahan sampai
                                        pengajuan tersebut diputuskan.
                                    </p>
                                <?php endif; ?>

                                <div class="ts-grid">
                                    <section class="ts-card">
                                        <h3>Penyewa dan jadwal</h3>

                                        <dl>
                                            <dt>Nama penyewa</dt>
                                            <dd><?= tsEscape(
                                                $transaksi['nama_kontak']
                                            ) ?></dd>

                                            <dt>Email</dt>
                                            <dd><?= tsEscape(
                                                $transaksi['email_kontak']
                                            ) ?></dd>

                                            <dt>Nomor telepon</dt>
                                            <dd><?= tsEscape(
                                                $transaksi['telepon_kontak']
                                            ) ?></dd>

                                            <dt>Masa sewa</dt>
                                            <dd>
                                                <?= tsEscape(tsTanggal(
                                                    $transaksi['tanggal_mulai']
                                                )) ?>
                                                –
                                                <?= tsEscape(tsTanggal(
                                                    $transaksi['tanggal_akhir']
                                                )) ?>
                                            </dd>

                                            <dt>Batas pengembalian</dt>
                                            <dd><?= tsEscape(tsTanggal(
                                                $transaksi['batas_kembali'],
                                                true
                                            )) ?></dd>

                                            <dt>Pesanan dibuat</dt>
                                            <dd><?= tsEscape(tsTanggal(
                                                $transaksi['dibuat_pada'],
                                                true
                                            )) ?></dd>
                                        </dl>
                                    </section>

                                    <section class="ts-card">
                                        <h3>Pembayaran</h3>

                                        <dl>
                                            <dt>Total sewa</dt>
                                            <dd>
                                                <strong><?= tsEscape(tsRupiah(
                                                    $transaksi['total_sewa']
                                                )) ?></strong>
                                            </dd>

                                            <?php if ($adaPembayaran): ?>
                                                <dt>Dibayar melalui QRIS</dt>
                                                <dd><?= tsEscape(tsRupiah(
                                                    $transaksi['total_dibayar']
                                                )) ?></dd>

                                                <dt>Status pembayaran</dt>
                                                <dd><?= tsEscape(ucfirst(
                                                    $transaksi['status_pembayaran']
                                                )) ?></dd>

                                                <dt>Referensi pembayaran</dt>
                                                <dd><?= tsEscape(
                                                    $transaksi['referensi_qris']
                                                ) ?></dd>

                                                <dt>Waktu pembayaran</dt>
                                                <dd><?= tsEscape(tsTanggal(
                                                    $transaksi['dibayar_pada'],
                                                    true
                                                )) ?></dd>
                                            <?php else: ?>
                                                <dt>Status pembayaran</dt>
                                                <dd>
                                                    Pembayaran belum tercatat.
                                                </dd>
                                            <?php endif; ?>

                                            <?php if ($adaRefund): ?>
                                                <dt>Nominal refund</dt>
                                                <dd><?= tsEscape(tsRupiah(
                                                    $transaksi['total_refund']
                                                )) ?></dd>

                                                <dt>Sumber refund</dt>
                                                <dd><?= tsEscape(
                                                    $labelRefund[
                                                        $transaksi['sumber_refund']
                                                    ] ?? $transaksi['sumber_refund']
                                                ) ?></dd>

                                                <dt>Waktu refund</dt>
                                                <dd><?= tsEscape(tsTanggal(
                                                    $transaksi['waktu_refund'],
                                                    true
                                                )) ?></dd>

                                                <dt>Refund diproses oleh</dt>
                                                <dd><?= tsEscape(tsPetugas(
                                                    $transaksi['nama_pemroses_refund']
                                                )) ?></dd>

                                                <?php if (
                                                    trim((string) $transaksi['catatan_refund']) !== ''
                                                ): ?>
                                                    <dt>Catatan refund</dt>
                                                    <dd class="ts-note"><?= tsEscape(
                                                        $transaksi['catatan_refund']
                                                    ) ?></dd>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </dl>
                                    </section>

                                    <section class="ts-card">
                                        <h3>Persetujuan dan pengambilan</h3>

                                        <dl>
                                            <dt>Status pesanan</dt>
                                            <dd><?= tsEscape(
                                                $labelStatus[$status] ?? $status
                                            ) ?></dd>

                                            <?php if ($transaksi['diputuskan_pada']): ?>
                                                <dt>Keputusan persetujuan oleh</dt>
                                                <dd><?= tsEscape(tsPetugas(
                                                    $transaksi['nama_pemutus']
                                                )) ?></dd>

                                                <dt>Waktu keputusan</dt>
                                                <dd><?= tsEscape(tsTanggal(
                                                    $transaksi['diputuskan_pada'],
                                                    true
                                                )) ?></dd>
                                            <?php endif; ?>

                                            <?php if (
                                                trim((string) $transaksi['alasan_penolakan']) !== ''
                                            ): ?>
                                                <dt>Alasan penolakan</dt>
                                                <dd class="ts-note"><?= tsEscape(
                                                    $transaksi['alasan_penolakan']
                                                ) ?></dd>
                                            <?php endif; ?>

                                            <dt>Pengambilan alat</dt>

                                            <?php if ($transaksi['diambil_pada']): ?>
                                                <dd><?= tsEscape(tsTanggal(
                                                    $transaksi['diambil_pada'],
                                                    true
                                                )) ?></dd>

                                                <dt>Diserahkan oleh</dt>
                                                <dd><?= tsEscape(tsPetugas(
                                                    $transaksi['nama_penyerah']
                                                )) ?></dd>
                                            <?php else: ?>
                                                <dd>
                                                    Belum ada penyerahan tercatat.
                                                </dd>
                                            <?php endif; ?>
                                        </dl>
                                    </section>
                                </div>

                                <h3>Alat, paket, dan riwayat unit</h3>

                                <table class="ts-items">
                                    <thead>
                                    <tr>
                                        <th scope="col">Item pesanan</th>
                                        <th scope="col">Jumlah</th>
                                        <th scope="col">Tarif per hari</th>
                                        <th scope="col">Subtotal</th>
                                        <th scope="col">Unit dan penanganan</th>
                                    </tr>
                                    </thead>

                                    <tbody>
                                    <?php foreach ($daftarItem as $item): ?>
                                        <?php
                                        $idDetail = (int) $item['id_detail'];
                                        $daftarUnit = $unitPerDetail[$idDetail] ?? [];
                                        ?>

                                        <tr>
                                            <td>
                                                <strong><?= tsEscape(
                                                    $item['nama_item_saat_pesan']
                                                ) ?></strong>

                                                <span class="ts-small">
                                                    <?= $item['id_paket'] !== null
                                                        ? 'Paket'
                                                        : 'Alat' ?>
                                                </span>
                                            </td>

                                            <td><?= (int) $item['jumlah'] ?></td>

                                            <td class="ts-money">
                                                <?= tsEscape(tsRupiah(
                                                    $item['tarif_harian_saat_pesan']
                                                )) ?>
                                            </td>

                                            <td class="ts-money">
                                                <?= tsEscape(tsRupiah(
                                                    $item['subtotal']
                                                )) ?>
                                            </td>

                                            <td>
                                                <?php if (!$daftarUnit): ?>
                                                    Belum ada alokasi unit.
                                                <?php else: ?>
                                                    <ul class="ts-units">
                                                        <?php foreach ($daftarUnit as $unit): ?>
                                                            <li>
                                                                <strong><?= tsEscape(
                                                                    $unit['kode_unit']
                                                                ) ?></strong>
                                                                ·
                                                                <?= tsEscape(
                                                                    $unit['nama_alat']
                                                                ) ?>

                                                                <?php if (
                                                                    $unit['status_penerimaan'] === 'diterima'
                                                                ): ?>
                                                                    <span class="ts-small">
                                                                        Diterima:
                                                                        <?= tsEscape(tsTanggal(
                                                                            $unit['diterima_pada'],
                                                                            true
                                                                        )) ?>
                                                                        ·
                                                                        <?= tsEscape(tsPetugas(
                                                                            $unit['nama_penerima']
                                                                        )) ?>
                                                                    </span>

                                                                <?php elseif (
                                                                    $unit['status_penerimaan'] === 'hilang'
                                                                ): ?>
                                                                    <span class="ts-small">
                                                                        Kehilangan dikonfirmasi:
                                                                        <?= tsEscape(tsTanggal(
                                                                            $unit['hilang_dikonfirmasi_pada'],
                                                                            true
                                                                        )) ?>
                                                                    </span>

                                                                <?php elseif (
                                                                    $transaksi['diambil_pada']
                                                                    && !$unit['dilepas_pada']
                                                                ): ?>
                                                                    <span class="ts-small">
                                                                        Belum kembali.
                                                                    </span>
                                                                <?php endif; ?>

                                                                <?php if (
                                                                    $unit['hasil_pemeriksaan'] !== null
                                                                ): ?>
                                                                    <span class="ts-small">
                                                                        Hasil:
                                                                        <?= tsEscape(
                                                                            $labelPemeriksaan[
                                                                                $unit['hasil_pemeriksaan']
                                                                            ] ?? $unit['hasil_pemeriksaan']
                                                                        ) ?>

                                                                        <?php if ($unit['diperiksa_pada']): ?>
                                                                            ·
                                                                            <?= tsEscape(tsTanggal(
                                                                                $unit['diperiksa_pada'],
                                                                                true
                                                                            )) ?>
                                                                            ·
                                                                            <?= tsEscape(tsPetugas(
                                                                                $unit['nama_pemeriksa']
                                                                            )) ?>
                                                                        <?php endif; ?>
                                                                    </span>

                                                                <?php elseif (
                                                                    $unit['status_penerimaan'] === 'diterima'
                                                                ): ?>
                                                                    <span class="ts-small">
                                                                        Menunggu pemeriksaan.
                                                                    </span>
                                                                <?php endif; ?>

                                                                <?php if ($unit['dilepas_pada']): ?>
                                                                    <span class="ts-small">
                                                                        Alokasi dilepas:
                                                                        <?= tsEscape(tsTanggal(
                                                                            $unit['dilepas_pada'],
                                                                            true
                                                                        )) ?>
                                                                    </span>
                                                                <?php endif; ?>

                                                                <?php if (
                                                                    trim((string) $unit['catatan']) !== ''
                                                                ): ?>
                                                                    <span class="ts-small ts-note"><?= tsEscape(
                                                                        $unit['catatan']
                                                                    ) ?></span>
                                                                <?php endif; ?>
                                                            </li>
                                                        <?php endforeach; ?>
                                                    </ul>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>

                                    <?php if (!$daftarItem): ?>
                                        <tr>
                                            <td colspan="5" class="ts-empty">
                                                Rincian item belum tersedia.
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                    </tbody>
                                </table>

                                <p class="ts-total">
                                    Total sewa
                                    <strong><?= tsEscape(tsRupiah(
                                        $transaksi['total_sewa']
                                    )) ?></strong>
                                </p>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if ($jumlahTransaksi === 0): ?>
                        <tr>
                            <td colspan="6" class="ts-empty">
                                Belum ada transaksi sewa.
                            </td>
                        </tr>
                    <?php else: ?>
                        <tr id="ts-empty-search" hidden>
                            <td colspan="6" class="ts-empty">
                                Tidak ada transaksi yang sesuai dengan
                                pencarian dan status yang dipilih.
                            </td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
</main>

<?php require $root . '/includes/staff/footer.php'; ?>

<script>
(() => {
    const pencarian = document.getElementById('ts-search');
    const pilihanStatus = document.getElementById('ts-status');
    const ringkasan = document.getElementById('ts-summary');
    const kosong = document.getElementById('ts-empty-search');
    const barisTransaksi = [...document.querySelectorAll('[data-transaksi]')];

    if (!pencarian || !pilihanStatus || !ringkasan) {
        return;
    }

    const normalisasi = (teks) => teks
        .normalize('NFKC')
        .toLocaleLowerCase('id-ID')
        .trim();

    const tutupDetail = (baris) => {
        const tombol = baris.querySelector('[data-detail]');
        const detail = document.getElementById(
            tombol.getAttribute('aria-controls')
        );

        if (!detail) return;

        detail.hidden = true;
        tombol.textContent = 'Detail';
        tombol.setAttribute('aria-expanded', 'false');
    };

    const terapkanFilter = () => {
        const kataKunci = normalisasi(pencarian.value);
        const status = pilihanStatus.value;
        let jumlahTampil = 0;

        for (const baris of barisTransaksi) {
            const cocokKata = normalisasi(
                baris.dataset.pencarian || ''
            ).includes(kataKunci);

            const cocokStatus = status === ''
                || baris.dataset.status === status;

            const tampil = cocokKata && cocokStatus;

            baris.hidden = !tampil;

            if (tampil) {
                jumlahTampil++;
            } else {
                tutupDetail(baris);
            }
        }

        const total = barisTransaksi.length;
        const sedangDifilter = kataKunci !== '' || status !== '';

        ringkasan.textContent = sedangDifilter
            ? `${jumlahTampil} dari ${total} transaksi`
            : `${total} transaksi`;

        if (kosong) {
            kosong.hidden = jumlahTampil > 0;
        }
    };

    for (const baris of barisTransaksi) {
        const tombol = baris.querySelector('[data-detail]');

        tombol.addEventListener('click', () => {
            const detail = document.getElementById(
                tombol.getAttribute('aria-controls')
            );

            if (!detail) return;

            const buka = tombol.getAttribute('aria-expanded') !== 'true';

            detail.hidden = !buka;
            tombol.setAttribute('aria-expanded', String(buka));
            tombol.textContent = buka ? 'Tutup detail' : 'Detail';
        });
    }

    pencarian.addEventListener('input', terapkanFilter);
    pilihanStatus.addEventListener('change', terapkanFilter);

    terapkanFilter();
})();
</script>
</body>
</html>