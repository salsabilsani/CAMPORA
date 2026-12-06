<?php
declare(strict_types=1);

$root = dirname(__DIR__);

require_once $root . '/includes/akses.php';

$petugas = wajibRole($koneksi, ['staff']);

date_default_timezone_set('Asia/Jakarta');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// ==========================================
// FUNGSI PENDUKUNG
// ==========================================

function sdEscape($nilai): string
{
    return htmlspecialchars(
        (string) $nilai,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function sdTanggal($nilai, bool $jam = false): string
{
    if (!$nilai) {
        return '—';
    }

    return (new DateTimeImmutable($nilai))->format(
        $jam ? 'd/m/Y H:i' : 'd/m/Y'
    ) . ($jam ? ' WIB' : '');
}

// ==========================================
// WAKTU OPERASIONAL
// ==========================================

$sekarang = new DateTimeImmutable('now');

$hariIni = $sekarang->format('Y-m-d');

$waktuSekarang = $sekarang->format('Y-m-d H:i:s');

$jamSekarang = $sekarang->format('H:i:s');

$jamLayanan =
    $jamSekarang >= '06:00:00'
    && $jamSekarang <= '23:00:00';

// ==========================================
// DATA DASHBOARD
// ==========================================

$menungguPengambilan = 0;
$pengambilanHariIni = 0;
$menungguPengembalian = 0;
$terlambatKembali = 0;
$menungguPemeriksaan = 0;
$pengajuanPembatalan = 0;
$menungguRefund = 0;

$antreanAmbil = [];
$antreanKembali = [];

$error = '';
$transaksiAktif = false;

try {

    $koneksi->query(
        'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'
    );

    $koneksi->begin_transaction(
        MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT
    );

    $transaksiAktif = true;

    // ======================================
    // ANTREAN PENGAMBILAN
    // ======================================

    $antreanAmbil = $koneksi->query("
        SELECT
            r.id_reservasi,
            r.kode_booking,
            r.nama_kontak,
            r.tanggal_mulai,
            r.tanggal_akhir,
            r.batas_kembali,

            (
                SELECT COUNT(*)
                FROM alokasi_unit au
                WHERE au.id_reservasi = r.id_reservasi
                AND au.dilepas_pada IS NULL
            ) AS jumlah_unit,

            EXISTS (
                SELECT 1
                FROM pengajuan_pembatalan pp
                WHERE pp.id_reservasi = r.id_reservasi
                AND pp.status_pengajuan = 'pending'
            ) AS pembatalan_pending

        FROM reservasi r

        WHERE r.status_reservasi = 'confirmed'
        AND r.diambil_pada IS NULL

        ORDER BY
            r.tanggal_mulai ASC,
            r.id_reservasi ASC

    ")->fetch_all(MYSQLI_ASSOC);

    $menungguPengambilan = count($antreanAmbil);

    foreach ($antreanAmbil as $item) {

        if ($item['tanggal_mulai'] === $hariIni) {
            $pengambilanHariIni++;
        }
    }

    // ======================================
    // ANTREAN PENGEMBALIAN
    // ======================================

    $antreanKembali = $koneksi->query("
        SELECT
            r.id_reservasi,
            r.kode_booking,
            r.nama_kontak,
            r.batas_kembali,

            COUNT(au.id_alokasi) AS jumlah_unit,

            SUM(
                CASE
                    WHEN d.status_penerimaan = 'diterima'
                    THEN 1 ELSE 0
                END
            ) AS jumlah_diterima,

            SUM(
                CASE
                    WHEN d.status_penerimaan = 'hilang'
                    THEN 1 ELSE 0
                END
            ) AS jumlah_hilang,

            SUM(
                CASE
                    WHEN au.id_alokasi IS NOT NULL
                    AND (
                        d.status_penerimaan IS NULL
                        OR d.status_penerimaan = 'belum_kembali'
                    )
                    THEN 1 ELSE 0
                END
            ) AS jumlah_belum

        FROM reservasi r

        LEFT JOIN alokasi_unit au
            ON au.id_reservasi = r.id_reservasi

        LEFT JOIN detail_pengembalian d
            ON d.id_alokasi = au.id_alokasi
            AND d.id_reservasi = r.id_reservasi

        WHERE r.status_reservasi IN (
            'diambil',
            'pengembalian'
        )

        AND r.diambil_pada IS NOT NULL

        GROUP BY
            r.id_reservasi,
            r.kode_booking,
            r.nama_kontak,
            r.batas_kembali

        HAVING jumlah_belum > 0

        ORDER BY
            r.batas_kembali ASC,
            r.id_reservasi ASC

    ")->fetch_all(MYSQLI_ASSOC);

    $menungguPengembalian = count($antreanKembali);

    foreach ($antreanKembali as &$item) {

        $item['terlambat'] =
            !empty($item['batas_kembali'])
            && $item['batas_kembali'] < $waktuSekarang;

        if ($item['terlambat']) {
            $terlambatKembali++;
        }
    }

    unset($item);

    // ======================================
    // MENUNGGU PEMERIKSAAN
    // ======================================

    $hasil = $koneksi->query("
        SELECT COUNT(*) AS jumlah

        FROM detail_pengembalian d

        JOIN reservasi r
            ON r.id_reservasi = d.id_reservasi

        JOIN pengembalian p
            ON p.id_pengembalian = d.id_pengembalian
            AND p.id_reservasi = d.id_reservasi

        WHERE r.status_reservasi = 'pengembalian'
        AND d.status_penerimaan = 'diterima'
        AND d.hasil_pemeriksaan IS NULL

    ")->fetch_assoc();

    $menungguPemeriksaan = (int) $hasil['jumlah'];

    // ======================================
    // PENGAJUAN PEMBATALAN
    // ======================================

    $hasil = $koneksi->query("
        SELECT COUNT(*) AS jumlah

        FROM pengajuan_pembatalan

        WHERE status_pengajuan = 'pending'

    ")->fetch_assoc();

    $pengajuanPembatalan = (int) $hasil['jumlah'];

    // ======================================
    // REFUND MENUNGGU ADMIN
    // ======================================

    $hasil = $koneksi->query("
        SELECT COUNT(*) AS jumlah

        FROM refund

        WHERE status_refund = 'diproses'

    ")->fetch_assoc();

    $menungguRefund = (int) $hasil['jumlah'];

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
        'CAMPORA dashboard staf: ' . $e->getMessage()
    );

    $error = 'Data dashboard gagal dimuat. Silakan muat ulang halaman.';

    http_response_code(500);
}

// ==========================================
// KARTU DASHBOARD
// ==========================================

$kartu = [

    [
        'judul' => 'Menunggu Pengambilan',
        'jumlah' => $menungguPengambilan,
        'satuan' => 'pesanan',
        'ikon' => 'package-check',
        'link' => 'penyewaan/pengambilan/index.php',
        'catatan' => $pengambilanHariIni . ' jadwal hari ini',
        'prioritas' => true
    ],

    [
        'judul' => 'Menunggu Pengembalian',
        'jumlah' => $menungguPengembalian,
        'satuan' => 'pesanan',
        'ikon' => 'package-open',
        'link' => 'penyewaan/pengembalian/index.php',
        'catatan' => 'Alat belum seluruhnya kembali',
        'prioritas' => false
    ],

    [
        'judul' => 'Terlambat Kembali',
        'jumlah' => $terlambatKembali,
        'satuan' => 'pesanan',
        'ikon' => 'alarm-clock',
        'link' => 'penyewaan/pengembalian/index.php',
        'catatan' => 'Melewati batas pengembalian',
        'prioritas' => true
    ],

    [
        'judul' => 'Menunggu Pemeriksaan',
        'jumlah' => $menungguPemeriksaan,
        'satuan' => 'unit',
        'ikon' => 'clipboard-check',
        'link' => 'penyewaan/pemeriksaan/index.php',
        'catatan' => 'Alat belum diperiksa',
        'prioritas' => true
    ],

    [
        'judul' => 'Pengajuan Pembatalan',
        'jumlah' => $pengajuanPembatalan,
        'satuan' => 'pengajuan',
        'ikon' => 'calendar-x',
        'link' => 'penyewaan/pembatalan/index.php?tab=menunggu',
        'catatan' => 'Menunggu keputusan',
        'prioritas' => true
    ],

];

?>

<!DOCTYPE html>
<html lang="id">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1">

    <title>Dashboard Staf | CAMPORA</title>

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

        body.campora-staff-layout {
            margin: 0;
            background: var(--paper);
            color: var(--ink);
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .sd-main {
            width: 100%;
            max-width: 1600px;
            margin: 0 auto;
            padding: clamp(20px, 3vw, 42px);
        }

        .sd-main h1,
        .sd-main h2,
        .sd-main h3,
        .sd-main p {
            margin: 0;
        }

        .sd-main a {
            text-decoration: none;
            color: inherit;
        }

        .sd-main a:focus-visible {
            outline: 3px solid var(--pink);
            outline-offset: 3px;
        }

        /* HEADER */

        .sd-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 24px;
        }

        .sd-header h1 {
            font-size: clamp(30px, 4vw, 45px);
            letter-spacing: -.035em;
        }

        .sd-header p {
            margin-top: 8px;
            color: var(--muted);
        }

        .sd-date {
            padding: 10px 16px;
            border: 1px solid var(--border);
            border-radius: 999px;
            background: var(--card);
            font-size: 13px;
        }

        /* JAM OPERASIONAL */

        .sd-notice {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 16px 20px;
            margin-bottom: 23px;
            border-radius: 14px;
            color: #80501b;
            background: #f7ead0;
            font-size: 14px;
            line-height: 1.6;
        }

        .sd-notice.open {
            background: #e0efe7;
            color: #215a47;
        }

        .sd-notice.error {
            background: #f9e0e5;
            color: #a82240;
        }

        .sd-notice svg {
            width: 23px;
            height: 23px;
            flex-shrink: 0;
        }

        /* KARTU STATISTIK */

        .sd-cards {
            display: grid;
            grid-template-columns:
                repeat(5, minmax(0, 1fr));
            gap: 13px;
            margin-bottom: 20px;
        }

        .sd-card {
            display: flex;
            flex-direction: column;
            gap: 12px;
            min-width: 0;
            padding: 18px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 19px;
            box-shadow: 0 5px 15px #43293d0d;
            transition: transform .18s,
                        box-shadow .18s;
        }

        .sd-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 10px 22px #43293d20;
        }

        .sd-card.priority {
            background: #fff0ed;
            border-color: #e8a8b6;
        }

        .sd-icon {
            display: grid;
            place-items: center;
            width: 43px;
            height: 43px;
            border-radius: 13px;
            background: linear-gradient(
                145deg,
                #ffe5ed,
                #f3c8d7
            );
            color: var(--plum);
        }

        .sd-icon svg {
            width: 23px;
            height: 23px;
        }

        .sd-card h3 {
            min-height: 38px;
            font-size: 14px;
            line-height: 1.4;
        }

        .sd-number {
            font-size: 33px;
            font-weight: 800;
            line-height: 1;
        }

        .sd-unit {
            color: var(--muted);
            font-size: 12px;
        }

        .sd-card-bottom {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 6px;
            margin-top: auto;
            font-size: 11px;
            color: var(--muted);
            line-height: 1.5;
        }

        .sd-arrow {
            color: var(--plum);
            font-size: 18px;
            font-weight: 700;
        }

        /* INFORMASI REFUND */

        .sd-refund {
            display: flex;
            align-items: center;
            gap: 15px;
            padding: 17px 20px;
            margin-bottom: 27px;
            border: 1px solid var(--border);
            border-radius: 17px;
            background: var(--card);
        }

        .sd-refund:hover {
            border-color: #b984a2;
        }

        .sd-refund-info {
            flex: 1;
        }

        .sd-refund-info p {
            margin-top: 5px;
            color: var(--muted);
            font-size: 13px;
        }

        /* PANEL ANTREAN */

        .sd-panel {
            overflow: hidden;
            margin-bottom: 24px;
            border: 1px solid var(--border);
            border-radius: 20px;
            background: var(--card);
        }

        .sd-panel-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            padding: 23px;
        }

        .sd-panel-head h2 {
            font-size: 22px;
            letter-spacing: -.025em;
        }

        .sd-panel-head p {
            margin-top: 6px;
            color: var(--muted);
            font-size: 13px;
        }

        .sd-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 10px 16px;
            border-radius: 999px;
            border: 1px solid #dfcfc2;
            background: #f2e4db;
            color: var(--plum) !important;
            font-size: 13px;
            font-weight: 700;
        }

        .sd-btn:hover {
            background: #ffd0df;
        }

        /* TABEL */

        .sd-scroll {
            overflow-x: auto;
        }

        .sd-table {
            width: 100%;
            min-width: 680px;
            border-collapse: collapse;
            text-align: left;
            font-size: 14px;
        }

        .sd-table th,
        .sd-table td {
            padding: 15px 20px;
        }

        .sd-table th {
            background: #f1e6da;
            font-size: 13px;
            white-space: nowrap;
        }

        .sd-table td {
            border-top: 1px solid var(--border);
        }

        .sd-code {
            color: var(--plum);
            font-weight: 750;
        }

        .sd-muted {
            display: block;
            margin-top: 5px;
            color: var(--muted);
            font-size: 12px;
        }

        .sd-badge {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 750;
            background: #e0efe7;
            color: #215a47;
        }

        .sd-badge.warning {
            background: #f7ead0;
            color: #80501b;
        }

        .sd-badge.danger {
            background: #f9e0e5;
            color: #a82240;
        }

        .sd-badge.info {
            background: #dfebf2;
            color: #31586f;
        }

        .sd-empty {
            padding: 35px 20px;
            text-align: center;
            color: var(--muted);
        }

        .sd-panel-foot {
            padding: 15px 20px;
            color: var(--muted);
            border-top: 1px solid var(--border);
            font-size: 12px;
        }

        /* RESPONSIVE */

        @media (max-width: 1250px) {

            .sd-cards {
                grid-template-columns:
                    repeat(3, minmax(0, 1fr));
            }
        }

        @media (max-width: 760px) {

            .sd-main {
                padding: 20px 14px;
            }

            .sd-cards {
                grid-template-columns:
                    repeat(2, minmax(0, 1fr));
            }

            .sd-card {
                padding: 14px;
            }

            .sd-panel-head {
                padding: 18px;
            }
        }

        @media (max-width: 350px) {

            .sd-cards {
                grid-template-columns: 1fr;
            }
        }

        @media (prefers-reduced-motion: reduce) {

            .sd-card {
                transition: none;
            }
        }

    </style>

</head>

<body class="campora-staff-layout">

<?php require $root . '/includes/staff/sidebar.php'; ?>

<main class="sd-main">

    <!-- HEADER -->

    <header class="sd-header">

        <div>

            <h1>Dashboard staf</h1>

            <p>
                Selamat datang,
                <?= sdEscape($petugas['nama']) ?>.
            </p>

        </div>

        <span class="sd-date">

            <?= $sekarang->format('d/m/Y') ?> · WIB

        </span>

    </header>

    <!-- JAM OPERASIONAL -->

    <div class="sd-notice <?= $jamLayanan ? 'open' : '' ?>">

        <i data-lucide="clock"></i>

        <div>

            <strong>

                <?= $jamLayanan
                    ? 'Jam layanan sedang berlangsung'
                    : 'Di luar jam layanan' ?>

            </strong>

            <p>

                Jam operasional pengambilan dan
                pengembalian alat: 06.00–23.00 WIB.

            </p>

        </div>

    </div>

    <?php if ($error !== ''): ?>

        <div class="sd-notice error" role="alert">

            <?= sdEscape($error) ?>

        </div>

    <?php else: ?>

        <!-- LIMA KARTU OPERASIONAL -->

        <section class="sd-cards">

            <?php foreach ($kartu as $item): ?>

                <a
                    class="sd-card <?= (
                        $item['prioritas']
                        && $item['jumlah'] > 0
                    ) ? 'priority' : '' ?>"

                    href="<?= sdEscape($item['link']) ?>"
                >

                    <span class="sd-icon">

                        <i data-lucide="<?= sdEscape($item['ikon']) ?>"></i>

                    </span>

                    <h3>

                        <?= sdEscape($item['judul']) ?>

                    </h3>

                    <div>

                        <strong class="sd-number">

                            <?= $item['jumlah'] ?>

                        </strong>

                        <span class="sd-unit">

                            <?= sdEscape($item['satuan']) ?>

                        </span>

                    </div>

                    <div class="sd-card-bottom">

                        <span>

                            <?= sdEscape($item['catatan']) ?>

                        </span>

                        <span class="sd-arrow">→</span>

                    </div>

                </a>

            <?php endforeach; ?>

        </section>

        <!-- INFORMASI REFUND -->

        <a
            class="sd-refund"
            href="penyewaan/pembatalan/index.php?tab=refund_pending"
        >

            <span class="sd-icon">

                <i data-lucide="banknote"></i>

            </span>

            <div class="sd-refund-info">

                <strong>Menunggu Refund</strong>

                <p>

                    <?= $menungguRefund ?>

                    transaksi menunggu konfirmasi Admin.

                </p>

            </div>

            <span class="sd-arrow">→</span>

        </a>

        <!-- ANTREAN PENGAMBILAN -->

        <section class="sd-panel">

            <header class="sd-panel-head">

                <div>

                    <h2>Antrean pengambilan</h2>

                    <p>

                        <?= $menungguPengambilan ?> pesanan
                        menunggu pengambilan.

                    </p>

                </div>

                <a
                    class="sd-btn"
                    href="penyewaan/pengambilan/index.php"
                >
                    Lihat semua →
                </a>

            </header>

            <?php if (!$antreanAmbil): ?>

                <p class="sd-empty">

                    Belum ada pesanan yang menunggu
                    pengambilan alat.

                </p>

            <?php else: ?>

                <div class="sd-scroll">

                    <table class="sd-table">

                        <thead>

                            <tr>
                                <th>Kode pesanan</th>
                                <th>Penyewa</th>
                                <th>Jadwal mulai</th>
                                <th>Unit fisik</th>
                                <th>Status</th>
                            </tr>

                        </thead>

                        <tbody>

                            <?php foreach (
                                array_slice($antreanAmbil, 0, 5)
                                as $item
                            ): ?>

                                <tr>

                                    <td class="sd-code">

                                        <?= sdEscape(
                                            $item['kode_booking']
                                        ) ?>

                                    </td>

                                    <td>

                                        <?= sdEscape(
                                            $item['nama_kontak']
                                        ) ?>

                                    </td>

                                    <td>

                                        <?= sdTanggal(
                                            $item['tanggal_mulai']
                                        ) ?>

                                    </td>

                                    <td>

                                        <?= (int) $item['jumlah_unit'] ?>

                                        unit

                                    </td>

                                    <td>

                                        <?php if (
                                            (int) $item['pembatalan_pending'] === 1
                                        ): ?>

                                            <span class="sd-badge warning">

                                                Pembatalan diajukan

                                            </span>

                                        <?php elseif (
                                            $item['tanggal_akhir'] < $hariIni
                                        ): ?>

                                            <span class="sd-badge danger">

                                                Periode sewa berakhir

                                            </span>

                                        <?php elseif (
                                            $item['tanggal_mulai'] > $hariIni
                                        ): ?>

                                            <span class="sd-badge info">

                                                Jadwal mendatang

                                            </span>

                                        <?php elseif (!$jamLayanan): ?>

                                            <span class="sd-badge warning">

                                                Di luar jam layanan

                                            </span>

                                        <?php else: ?>

                                            <span class="sd-badge">

                                                Menunggu pengambilan

                                            </span>

                                        <?php endif; ?>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

                <p class="sd-panel-foot">

                    Menampilkan

                    <?= min(5, $menungguPengambilan) ?>

                    dari

                    <?= $menungguPengambilan ?>

                    pesanan. Validasi penyerahan dilakukan
                    pada halaman Pengambilan Alat.

                </p>

            <?php endif; ?>

        </section>

        <!-- ANTREAN PENGEMBALIAN -->

        <section class="sd-panel">

            <header class="sd-panel-head">

                <div>

                    <h2>Antrean pengembalian</h2>

                    <p>

                        <?= $menungguPengembalian ?>

                        pesanan belum seluruhnya kembali.

                    </p>

                </div>

                <a
                    class="sd-btn"
                    href="penyewaan/pengembalian/index.php"
                >
                    Lihat semua →
                </a>

            </header>

            <?php if (!$antreanKembali): ?>

                <p class="sd-empty">

                    Belum ada alat yang menunggu
                    pengembalian.

                </p>

            <?php else: ?>

                <div class="sd-scroll">

                    <table class="sd-table">

                        <thead>

                            <tr>
                                <th>Kode pesanan</th>
                                <th>Penyewa</th>
                                <th>Batas kembali</th>
                                <th>Progres unit</th>
                                <th>Status</th>
                            </tr>

                        </thead>

                        <tbody>

                            <?php foreach (
                                array_slice($antreanKembali, 0, 5)
                                as $item
                            ): ?>

                                <tr>

                                    <td class="sd-code">

                                        <?= sdEscape(
                                            $item['kode_booking']
                                        ) ?>

                                    </td>

                                    <td>

                                        <?= sdEscape(
                                            $item['nama_kontak']
                                        ) ?>

                                    </td>

                                    <td>

                                        <?= sdTanggal(
                                            $item['batas_kembali'],
                                            true
                                        ) ?>

                                    </td>

                                    <td>

                                        <strong>

                                            <?= (int) $item['jumlah_diterima'] ?>

                                            /

                                            <?= (int) $item['jumlah_unit'] ?>

                                            diterima

                                        </strong>

                                        <small class="sd-muted">

                                            <?= (int) $item['jumlah_belum'] ?>

                                            belum kembali

                                            <?php if (
                                                (int) $item['jumlah_hilang'] > 0
                                            ): ?>

                                                ·

                                                <?= (int) $item['jumlah_hilang'] ?>

                                                hilang

                                            <?php endif; ?>

                                        </small>

                                    </td>

                                    <td>

                                        <?php if ($item['terlambat']): ?>

                                            <span class="sd-badge danger">

                                                Terlambat

                                            </span>

                                        <?php else: ?>

                                            <span class="sd-badge info">

                                                Menunggu pengembalian

                                            </span>

                                        <?php endif; ?>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

                <p class="sd-panel-foot">

                    Menampilkan

                    <?= min(5, $menungguPengembalian) ?>

                    dari

                    <?= $menungguPengembalian ?>

                    pesanan.

                </p>

            <?php endif; ?>

        </section>

    <?php endif; ?>

</main>

<script src="https://unpkg.com/lucide@latest/dist/umd/lucide.min.js"></script>

<script>

    if (window.lucide) {
        lucide.createIcons();
    }

</script>

<?php require $root . '/includes/staff/footer.php'; ?>

</body>
</html>