<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);

require_once $root . '/includes/akses.php';

wajibRole($koneksi, ['admin']);

date_default_timezone_set('Asia/Jakarta');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// ==================================================
// FUNGSI PENDUKUNG
// ==================================================

function stEscape($nilai): string
{
    return htmlspecialchars(
        (string) $nilai,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function stRupiah(int $nilai): string
{
    return ($nilai < 0 ? '-Rp' : 'Rp')
        . number_format(abs($nilai), 0, ',', '.');
}

function stAngka(int $nilai): string
{
    return number_format($nilai, 0, ',', '.');
}

function stQuery(
    mysqli $db,
    string $sql,
    string $awal,
    string $akhir
): array {
    $stmt = $db->prepare($sql);

    $stmt->bind_param('ss', $awal, $akhir);

    $stmt->execute();

    $baris = $stmt->get_result()
        ->fetch_all(MYSQLI_ASSOC);

    $stmt->close();

    return $baris;
}

function stBacaTanggal($nilai): ?DateTimeImmutable
{
    if (
        !is_string($nilai)
        || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $nilai)
    ) {
        return null;
    }

    $tanggal = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $nilai
    );

    $kesalahan = DateTimeImmutable::getLastErrors();

    if (
        !$tanggal
        || (
            $kesalahan !== false
            && (
                $kesalahan['warning_count'] > 0
                || $kesalahan['error_count'] > 0
            )
        )
        || $tanggal->format('Y-m-d') !== $nilai
    ) {
        return null;
    }

    $tahun = (int) $tanggal->format('Y');

    return $tahun >= 1000 && $tahun <= 9998
        ? $tanggal
        : null;
}

// ==================================================
// FILTER PERIODE
// ==================================================

$hariIni = new DateTimeImmutable('today');

$awalDefault = $hariIni->modify(
    'first day of this month'
);

$awalInput = $_GET['awal']
    ?? $awalDefault->format('Y-m-d');

$akhirInput = $_GET['akhir']
    ?? $hariIni->format('Y-m-d');

$tanggalAwal = stBacaTanggal($awalInput);
$tanggalAkhir = stBacaTanggal($akhirInput);

$errorFilter = '';

if (!$tanggalAwal || !$tanggalAkhir) {

    $errorFilter =
        'Tanggal tidak valid. Periode dikembalikan ke bulan berjalan.';

} elseif ($tanggalAwal > $tanggalAkhir) {

    $errorFilter =
        'Tanggal awal tidak boleh melewati tanggal akhir. '
        . 'Periode dikembalikan ke bulan berjalan.';
}

if ($errorFilter !== '') {
    $tanggalAwal = $awalDefault;
    $tanggalAkhir = $hariIni;
}

$awalForm = $tanggalAwal->format('Y-m-d');
$akhirForm = $tanggalAkhir->format('Y-m-d');

$awalSql = $tanggalAwal->format('Y-m-d 00:00:00');

$akhirSql = $tanggalAkhir
    ->modify('+1 day')
    ->format('Y-m-d 00:00:00');

$jumlahHari = (int) $tanggalAwal
    ->diff($tanggalAkhir)->days + 1;

$perBulan = $jumlahHari > 31;

$formatSql = $perBulan ? '%Y-%m' : '%Y-%m-%d';
$formatKunci = $perBulan ? 'Y-m' : 'Y-m-d';
$namaKelompok = $perBulan ? 'bulan' : 'hari';

$periodeTeks =
    $tanggalAwal->format('d/m/Y')
    . ' – '
    . $tanggalAkhir->format('d/m/Y');

// ==================================================
// STATUS RESERVASI
// ==================================================

$daftarStatus = [
    'menunggu_persetujuan' => [
        'label' => 'Menunggu persetujuan',
        'warna' => '#b77c20',
        'jumlah' => 0,
    ],

    'confirmed' => [
        'label' => 'Disetujui',
        'warna' => '#43876c',
        'jumlah' => 0,
    ],

    'diambil' => [
        'label' => 'Diambil',
        'warna' => '#427d9a',
        'jumlah' => 0,
    ],

    'pengembalian' => [
        'label' => 'Proses pengembalian',
        'warna' => '#8561a8',
        'jumlah' => 0,
    ],

    'selesai' => [
        'label' => 'Selesai',
        'warna' => '#315c4a',
        'jumlah' => 0,
    ],

    'ditolak_admin' => [
        'label' => 'Ditolak admin',
        'warna' => '#b62038',
        'jumlah' => 0,
    ],

    'cancelled' => [
        'label' => 'Dibatalkan',
        'warna' => '#8b6c70',
        'jumlah' => 0,
    ],
];

// ==================================================
// MENYIAPKAN DATA REKAP
// ==================================================

$rekap = [];

$kursor = $perBulan
    ? $tanggalAwal->modify('first day of this month')
    : $tanggalAwal;

$batasKelompok = $perBulan
    ? $tanggalAkhir->modify('first day of this month')
    : $tanggalAkhir;

while ($kursor <= $batasKelompok) {

    $kunci = $kursor->format($formatKunci);

    $rekap[$kunci] = [
        'label' => $kursor->format(
            $perBulan ? 'm/Y' : 'd/m/Y'
        ),
        'pesanan' => 0,
        'pembayaran' => 0,
        'ganti_rugi' => 0,
        'refund' => 0,
    ];

    $kursor = $kursor->modify(
        $perBulan ? '+1 month' : '+1 day'
    );
}

$totalPesanan = 0;
$totalPembayaran = 0;
$totalRefund = 0;
$totalGantiRugi = 0;
$rincianGantiRugi = [];
$gantiRugiTanpaTanggal = 0;

$refundPending = 0;
$jumlahRefundPending = 0;
$refundTanpaTanggal = 0;

$penerimaanBersih = 0;

$alatTeratas = [];

$gagalMemuat = false;
$transaksiAktif = false;

// ==================================================
// MENGAMBIL DATA STATISTIK
// ==================================================

try {

    // Seluruh statistik dibaca dari snapshot yang sama.

    $koneksi->query(
        'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'
    );

    $koneksi->begin_transaction(
        MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT
    );

    $transaksiAktif = true;

    // Jumlah pesanan per periode.

    $pesananPerPeriode = stQuery(
        $koneksi,
        "
            SELECT
                DATE_FORMAT(
                    dibuat_pada,
                    '$formatSql'
                ) AS periode,

                COUNT(*) AS jumlah

            FROM reservasi

            WHERE dibuat_pada >= ?
            AND dibuat_pada < ?

            GROUP BY periode

            ORDER BY periode
        ",
        $awalSql,
        $akhirSql
    );

    foreach ($pesananPerPeriode as $baris) {

        $kunci = $baris['periode'];
        $jumlah = (int) $baris['jumlah'];

        if (isset($rekap[$kunci])) {
            $rekap[$kunci]['pesanan'] = $jumlah;
        }

        $totalPesanan += $jumlah;
    }

    // Status pesanan.

    $statusPesanan = stQuery(
        $koneksi,
        "
            SELECT
                status_reservasi,
                COUNT(*) AS jumlah

            FROM reservasi

            WHERE dibuat_pada >= ?
            AND dibuat_pada < ?

            GROUP BY status_reservasi
        ",
        $awalSql,
        $akhirSql
    );

    foreach ($statusPesanan as $baris) {

        $status = $baris['status_reservasi'];

        if (!isset($daftarStatus[$status])) {

            $daftarStatus[$status] = [
                'label' => ucwords(
                    str_replace('_', ' ', $status)
                ),
                'warna' => '#777777',
                'jumlah' => 0,
            ];
        }

        $daftarStatus[$status]['jumlah'] =
            (int) $baris['jumlah'];
    }

    // Pembayaran masuk yang berhasil.

    $pembayaranPerPeriode = stQuery(
        $koneksi,
        "
            SELECT
                DATE_FORMAT(
                    dibayar_pada,
                    '$formatSql'
                ) AS periode,

                SUM(nominal) AS nominal

            FROM pembayaran

            WHERE status_pembayaran = 'berhasil'
            AND dibayar_pada >= ?
            AND dibayar_pada < ?

            GROUP BY periode

            ORDER BY periode
        ",
        $awalSql,
        $akhirSql
    );

    foreach ($pembayaranPerPeriode as $baris) {

        $kunci = $baris['periode'];
        $nominal = (int) $baris['nominal'];

        if (isset($rekap[$kunci])) {
            $rekap[$kunci]['pembayaran'] = $nominal;
        }

        $totalPembayaran += $nominal;
    }

    // Ganti rugi uang selesai, berdasarkan tanggal penyelesaian.
    $gantiRugiPerPeriode = stQuery(
        $koneksi,
        "SELECT DATE_FORMAT(diselesaikan_pada, '$formatSql') AS periode,
                SUM(nominal) AS nominal
         FROM penggantian
         WHERE bentuk_penggantian = 'uang'
           AND status_penggantian = 'selesai'
           AND diselesaikan_pada >= ? AND diselesaikan_pada < ?
         GROUP BY periode ORDER BY periode",
        $awalSql, $akhirSql
    );

    foreach ($gantiRugiPerPeriode as $baris) {
        $kunci = $baris['periode'];
        $nominal = (int) $baris['nominal'];
        if (isset($rekap[$kunci])) {
            $rekap[$kunci]['ganti_rugi'] = $nominal;
        }
        $totalGantiRugi += $nominal;
    }

    $rincianGantiRugi = stQuery(
        $koneksi,
        "SELECT p.id_penggantian, r.kode_booking, a.nama_alat,
                u.kode_unit, p.jenis_masalah, p.nominal, p.diselesaikan_pada
         FROM penggantian p
         JOIN detail_pengembalian dk ON dk.id_detail_kembali = p.id_detail_kembali
         JOIN reservasi r ON r.id_reservasi = dk.id_reservasi
         JOIN alokasi_unit au ON au.id_alokasi = dk.id_alokasi
         JOIN unit_alat u ON u.id_unit = au.id_unit
         JOIN alat a ON a.id_alat = u.id_alat
         WHERE p.bentuk_penggantian = 'uang'
           AND p.status_penggantian = 'selesai'
           AND p.diselesaikan_pada >= ? AND p.diselesaikan_pada < ?
         ORDER BY p.diselesaikan_pada DESC, p.id_penggantian DESC",
        $awalSql, $akhirSql
    );

    $gantiRugiTanpaTanggal = (int) $koneksi->query("
        SELECT COUNT(*) AS jumlah FROM penggantian
        WHERE bentuk_penggantian = 'uang'
          AND status_penggantian = 'selesai'
          AND diselesaikan_pada IS NULL
    ")->fetch_assoc()['jumlah'];

    // Hanya refund berhasil yang menjadi pengeluaran.
    // Tanggal menggunakan waktu penyelesaian refund.

    $refundPerPeriode = stQuery(
        $koneksi,
        "
            SELECT
                DATE_FORMAT(
                    diselesaikan_pada,
                    '$formatSql'
                ) AS periode,

                SUM(nominal) AS nominal

            FROM refund

            WHERE status_refund = 'berhasil'
            AND diselesaikan_pada >= ?
            AND diselesaikan_pada < ?

            GROUP BY periode

            ORDER BY periode
        ",
        $awalSql,
        $akhirSql
    );

    foreach ($refundPerPeriode as $baris) {

        $kunci = $baris['periode'];
        $nominal = (int) $baris['nominal'];

        if (isset($rekap[$kunci])) {
            $rekap[$kunci]['refund'] = $nominal;
        }

        $totalRefund += $nominal;
    }

    // Saldo kewajiban refund seluruh tanggal.

    $saldoRefund = $koneksi->query("
        SELECT

            COALESCE(
                SUM(
                    CASE
                        WHEN status_refund = 'diproses'
                        THEN nominal
                        ELSE 0
                    END
                ),
                0
            ) AS nominal_pending,

            COUNT(
                CASE
                    WHEN status_refund = 'diproses'
                    THEN 1
                END
            ) AS jumlah_pending,

            COUNT(
                CASE
                    WHEN status_refund = 'berhasil'
                    AND diselesaikan_pada IS NULL
                    THEN 1
                END
            ) AS tanpa_tanggal

        FROM refund

    ")->fetch_assoc();

    $refundPending =
        (int) $saldoRefund['nominal_pending'];

    $jumlahRefundPending =
        (int) $saldoRefund['jumlah_pending'];

    $refundTanpaTanggal =
        (int) $saldoRefund['tanpa_tanggal'];

    // Alat paling sering disewa.
    // Isi paket dihitung berdasarkan unit fisik.

    $alatTeratas = stQuery(
        $koneksi,
        "
            SELECT
                a.id_alat,
                a.nama_alat,
                COUNT(*) AS jumlah_unit,

                COUNT(
                    DISTINCT r.id_reservasi
                ) AS jumlah_pesanan

            FROM reservasi AS r

            INNER JOIN alokasi_unit AS au
                ON au.id_reservasi = r.id_reservasi

            INNER JOIN unit_alat AS u
                ON u.id_unit = au.id_unit

            INNER JOIN alat AS a
                ON a.id_alat = u.id_alat

            WHERE r.diambil_pada >= ?
            AND r.diambil_pada < ?

            AND (
                au.dilepas_pada IS NULL
                OR au.dilepas_pada > r.diambil_pada
            )

            GROUP BY
                a.id_alat,
                a.nama_alat

            ORDER BY
                jumlah_unit DESC,
                jumlah_pesanan DESC,
                a.nama_alat ASC

            LIMIT 5
        ",
        $awalSql,
        $akhirSql
    );

    $koneksi->commit();

    $transaksiAktif = false;

    $penerimaanBersih =
        $totalPembayaran + $totalGantiRugi - $totalRefund;

} catch (Throwable $e) {

    if ($transaksiAktif) {

        try {
            $koneksi->rollback();

        } catch (Throwable $rollbackError) {

            error_log(
                'CAMPORA rollback statistik: '
                . $rollbackError->getMessage()
            );
        }
    }

    error_log(
        'CAMPORA statistik: ' . $e->getMessage()
    );

    $gagalMemuat = true;

    http_response_code(500);
}

// ==================================================
// SKALA GRAFIK
// ==================================================

$maksPesanan = 0;

foreach ($rekap as $baris) {
    $maksPesanan = max(
        $maksPesanan,
        $baris['pesanan']
    );
}

$maksAlat = $alatTeratas
    ? max(array_map(
        static fn(array $baris): int =>
            (int) $baris['jumlah_unit'],
        $alatTeratas
    ))
    : 0;

$skalaPesanan = max(1, $maksPesanan);
?>

<!DOCTYPE html>
<html lang="id">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1">

    <title>Statistik Penyewaan | CAMPORA</title>

    <style>

        body.campora-admin-layout {
            background: #f5efe9;
            color: #172636;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .st-main,
        .st-main * {
            box-sizing: border-box;
        }

        .st-main {
            width: 100%;
            max-width: 1600px;
            margin: 0 auto;
            padding: clamp(24px, 4vw, 64px);
        }

        .st-header {
            margin-bottom: 26px;
        }

        .st-header h1 {
            margin: 0;
            font-size: clamp(32px, 4vw, 48px);
            line-height: 1.15;
        }

        .st-subtitle {
            margin: 12px 0 0;
            color: #66564c;
            line-height: 1.6;
        }

        .st-panel {
            margin-bottom: 24px;
            border: 1px solid #e8cdbb;
            border-radius: 20px;
            background: #fffaf5;
            overflow: hidden;
        }

        /* FILTER */

        .st-filter {
            display: grid;

            grid-template-columns:
                minmax(160px, 1fr)
                minmax(160px, 1fr)
                auto;

            align-items: end;
            gap: 18px;
            padding: 24px;
        }

        .st-label {
            display: block;
            margin-bottom: 8px;
            font-weight: 700;
        }

        .st-input {
            display: block;
            width: 100%;
            min-height: 44px;
            padding: 10px 14px;
            border: 1px solid #ceab97;
            border-radius: 12px;
            background: #fffdf9;
            color: #172636;
            font: inherit;
        }

        .st-main :focus-visible {
            outline: 2px solid #90315f;
            outline-offset: 3px;
        }

        .st-actions {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }

        .st-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 44px;
            padding: 10px 18px;
            border: 1px solid #ddbdcc;
            border-radius: 999px;
            background: #f3e4da;
            color: #81264f;
            font: inherit;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
        }

        .st-btn.utama {
            background: #ff84aa;
            border-color: #ff84aa;
            color: #172636;
        }

        .st-btn:hover {
            filter: brightness(.97);
        }

        /* KARTU STATISTIK */

        .st-cards {
            display: grid;

            grid-template-columns:
                repeat(3, minmax(0, 1fr));

            gap: 12px;
            margin-bottom: 24px;
        }

        .st-card {
            padding: 17px;
            border: 1px solid #e8cdbb;
            border-radius: 20px;
            background: #fffaf5;
        }

        .st-card.utama {
            color: #fffaf5;

            background: linear-gradient(
                125deg,
                #282437,
                #71344f
            );
        }

        .st-card h2 {
            margin: 0;
            font-size: 1rem;
            line-height: 1.5;
        }

        .st-value {
            display: block;
            margin-top: 20px;
            font-size: clamp(24px, 2.2vw, 36px);
            font-weight: 800;
            overflow-wrap: anywhere;
            font-variant-numeric: tabular-nums;
        }

        .st-card p {
            margin: 10px 0 0;
            color: #756458;
            font-size: .85rem;
            line-height: 1.5;
        }

        .st-card.utama p {
            color: #f0dfe7;
        }

        /* PANEL */

        .st-panel-head {
            padding: 24px 26px 16px;
        }

        .st-panel-head h2 {
            margin: 0;
            font-size: 1.4rem;
        }

        .st-note {
            margin: 9px 0 0;
            color: #756458;
            font-size: .9rem;
            line-height: 1.65;
        }

        .st-alert {
            padding: 15px 18px;
            border-radius: 14px;
            margin-bottom: 22px;
            background: #faecd8;
            color: #795626;
            line-height: 1.6;
        }

        .st-alert.error {
            background: #fbe2e6;
            color: #8c243a;
        }

        .st-grid {
            display: grid;

            grid-template-columns:
                repeat(2, minmax(0, 1fr));

            gap: 24px;
        }

        .st-grid > .st-panel {
            min-width: 0;
        }

        .st-empty {
            margin: 0;
            padding: 28px 24px;
            text-align: center;
            color: #756458;
            line-height: 1.7;
        }

        /* GRAFIK PESANAN */

        .st-chart-wrap {
            padding: 0 26px 24px;
        }

        .st-chart-scale {
            margin: 0 0 8px;
            font-size: .85rem;
            color: #756458;
        }

        .st-chart-scroll {
            overflow-x: auto;
            padding-bottom: 8px;
        }

        .st-chart {
            display: flex;
            gap: 10px;
            min-width: 100%;
            width: max-content;
            padding: 12px 8px 0;
        }

        .st-column {
            flex: 1 0 76px;
            min-width: 76px;
            text-align: center;
        }

        .st-plot {
            height: 210px;
            display: flex;
            align-items: flex-end;
            justify-content: center;

            border-bottom: 1px solid #d9bfae;

            background: repeating-linear-gradient(
                to top,
                transparent 0,
                transparent 41px,
                #efe3d8 41px,
                #efe3d8 42px
            );
        }

        .st-column-value {
            display: block;
            min-height: 24px;
            font-weight: 700;
            color: #81264f;
            font-size: .9rem;
        }

        .st-bar {
            display: block;
            width: 42px;
            max-width: 80%;
            border-radius: 9px 9px 0 0;

            background: linear-gradient(
                to top,
                #a53c6b,
                #ff8db4
            );
        }

        .st-column-label {
            display: block;
            padding-top: 10px;
            font-size: .78rem;
            color: #66564c;
            white-space: nowrap;
        }

        /* STATUS DAN ALAT TERATAS */

        .st-status-list,
        .st-rank-list {
            margin: 0;
            padding: 6px 26px 26px;
            list-style: none;
        }

        .st-status-item + .st-status-item,
        .st-rank-item + .st-rank-item {
            margin-top: 19px;
        }

        .st-row-title {
            display: flex;
            justify-content: space-between;
            align-items: baseline;
            gap: 14px;
            margin-bottom: 8px;
            font-size: .92rem;
            line-height: 1.5;
        }

        .st-row-title strong {
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }

        .st-track {
            height: 10px;
            border-radius: 999px;
            background: #f0e6dd;
            overflow: hidden;
        }

        .st-fill {
            display: block;
            height: 100%;
            border-radius: inherit;
        }

        .st-rank-fill {
            background: linear-gradient(
                90deg,
                #a53c6b,
                #ff8db4
            );
        }

        .st-rank-small {
            margin: 7px 0 0;
            color: #756458;
            font-size: .82rem;
        }

        /* TABEL KEUANGAN */

        .st-table-scroll {
            overflow-x: auto;
        }

        .st-table {
            width: 100%;
            min-width: 640px;
            border-collapse: collapse;
            text-align: left;
        }

        .st-table th,
        .st-table td {
            padding: 15px 24px;
        }

        .st-table th {
            background: #f2e6da;
            font-size: .92rem;
        }

        .st-table td {
            border-top: 1px solid #ead9cf;
            font-variant-numeric: tabular-nums;
        }

        .st-table .angka {
            text-align: right;
            white-space: nowrap;
        }

        .st-table tfoot td {
            background: #f7ece3;
            font-weight: 800;
            border-top: 2px solid #dfc6b5;
        }

        .st-negatif {
            color: #b62038;
        }

        .st-table-footnote {
            margin: 0;
            padding: 16px 24px 22px;
            color: #756458;
            font-size: .85rem;
            line-height: 1.6;
        }

        /* RESPONSIVE */

        @media (max-width: 1200px) {

            .st-cards {
                grid-template-columns:
                    repeat(2, minmax(0, 1fr));
            }

            .st-grid {
                grid-template-columns: 1fr;
                gap: 0;
            }
        }

        @media (max-width: 760px) {

            .st-main {
                padding: 24px 16px;
            }

            .st-filter {
                grid-template-columns: 1fr;
                padding: 18px;
            }

            .st-panel-head {
                padding: 20px 18px 14px;
            }

            .st-chart-wrap {
                padding: 0 18px 20px;
            }

            .st-status-list,
            .st-rank-list {
                padding: 6px 18px 22px;
            }

            .st-card {
                padding: 18px;
            }

            .st-table th,
            .st-table td {
                padding: 13px 18px;
            }
        }

        @media (max-width: 460px) {
            .st-cards {
                grid-template-columns: 1fr;
            }
        }

    </style>

</head>

<body class="campora-admin-layout">

<?php require $root . '/includes/admin/sidebar.php'; ?>

<main class="st-main">

    <!-- HEADER -->

    <header class="st-header">

        <h1>Statistik penyewaan</h1>

        <p class="st-subtitle">

            Ringkasan pesanan, pembayaran,
            dan penggunaan alat.

            <br>

            Periode <?= stEscape($periodeTeks) ?> · WIB

        </p>

    </header>

    <?php if ($errorFilter !== ''): ?>

        <div class="st-alert" role="alert">
            <?= stEscape($errorFilter) ?>
        </div>

    <?php endif; ?>

    <!-- FILTER TANGGAL -->

    <section
        class="st-panel"
        aria-label="Filter periode statistik"
    >

        <form
            class="st-filter"
            action="index.php"
            method="get"
        >

            <div>

                <label
                    class="st-label"
                    for="tanggal-awal"
                >
                    Tanggal awal
                </label>

                <input
                    class="st-input"
                    type="date"
                    id="tanggal-awal"
                    name="awal"
                    value="<?= stEscape($awalForm) ?>"
                    min="1000-01-01"
                    max="9998-12-31"
                    required
                >

            </div>

            <div>

                <label
                    class="st-label"
                    for="tanggal-akhir"
                >
                    Tanggal akhir
                </label>

                <input
                    class="st-input"
                    type="date"
                    id="tanggal-akhir"
                    name="akhir"
                    value="<?= stEscape($akhirForm) ?>"
                    min="<?= stEscape($awalForm) ?>"
                    max="9998-12-31"
                    required
                >

            </div>

            <div class="st-actions">

                <button
                    class="st-btn utama"
                    type="submit"
                >
                    Terapkan
                </button>

                <a
                    class="st-btn"
                    href="index.php"
                >
                    Reset
                </a>

            </div>

        </form>

    </section>

    <?php if ($gagalMemuat): ?>

        <div class="st-alert error" role="alert">
            Statistik belum dapat dimuat.
            Silakan muat ulang halaman.
            Angka tidak ditampilkan agar data yang
            belum lengkap tidak terbaca sebagai hasil statistik.
        </div>

    <?php else: ?>

        <!-- RINGKASAN STATISTIK -->

        <section
            class="st-cards"
            aria-label="Ringkasan statistik"
        >

            <article class="st-card utama">

                <h2>Total pesanan</h2>

                <strong class="st-value">
                    <?= stAngka($totalPesanan) ?>
                </strong>

                <p>
                    Pesanan yang dibuat dalam periode,
                    termasuk ditolak dan dibatalkan.
                </p>

            </article>

            <article class="st-card">

                <h2>Pembayaran masuk</h2>

                <strong class="st-value">
                    <?= stRupiah($totalPembayaran) ?>
                </strong>

                <p>
                    Berdasarkan waktu pembayaran berhasil.
                </p>

            </article>

            <article class="st-card">
                <h2>Ganti rugi diterima</h2>
                <strong class="st-value"><?= stRupiah($totalGantiRugi) ?></strong>
                <p>Penggantian uang selesai pada periode terpilih.</p>
                <p><a href="#judul-ganti-rugi" style="color:#732553;font-weight:700">Lihat rincian →</a></p>
            </article>

            <article class="st-card">

                <h2>Refund berhasil</h2>

                <strong class="st-value">
                    <?= stRupiah($totalRefund) ?>
                </strong>

                <p>
                    Berdasarkan tanggal penyelesaian refund.
                </p>

            </article>

            <article class="st-card">

                <h2>Menunggu refund</h2>

                <strong class="st-value">
                    <?= stRupiah($refundPending) ?>
                </strong>

                <p>
                    <?= stAngka($jumlahRefundPending) ?>
                    transaksi · saldo kewajiban saat ini
                    (semua tanggal).
                </p>

                <p>
                    <a
                        href="../../penyewaan/pembatalan/index.php?tab=refund_pending"
                        style="color:#732553;font-weight:700"
                    >
                        Proses refund →
                    </a>
                </p>

            </article>

            <article class="st-card">

                <h2>Penerimaan bersih</h2>

                <strong class="st-value <?= $penerimaanBersih < 0
                    ? 'st-negatif'
                    : '' ?>">

                    <?= stRupiah($penerimaanBersih) ?>

                </strong>

                <p>
                    Pembayaran + ganti rugi − refund berhasil.
                    Bukan laba.
                </p>

            </article>

        </section>

        <?php if ($refundTanpaTanggal > 0): ?>

            <div class="st-alert error" role="alert">

                Ada <?= stAngka($refundTanpaTanggal) ?>
                refund berhasil tanpa tanggal penyelesaian.

                Data tersebut belum masuk rekap periode.
                Jangan mengisi tanggal tanpa bukti.

            </div>

        <?php endif; ?>

        <?php if ($gantiRugiTanpaTanggal > 0): ?>
            <div class="st-alert error" role="alert">
                Ada <?= stAngka($gantiRugiTanpaTanggal) ?> ganti rugi uang selesai
                tanpa tanggal penyelesaian. Data belum masuk rekap periode.
            </div>
        <?php endif; ?>

        <!-- GRAFIK PERKEMBANGAN PESANAN -->

        <section
            class="st-panel"
            aria-labelledby="judul-perkembangan"
        >

            <div class="st-panel-head">

                <h2 id="judul-perkembangan">
                    Perkembangan pesanan
                </h2>

                <p class="st-note">
                    Jumlah pesanan berdasarkan tanggal dibuat,
                    ditampilkan per
                    <?= stEscape($namaKelompok) ?>.
                    Angka di atas batang menunjukkan jumlah pesanan.
                </p>

            </div>

            <?php if ($totalPesanan === 0): ?>

                <p class="st-empty">
                    Belum ada pesanan yang dibuat dalam periode ini.
                </p>

            <?php else: ?>

                <div class="st-chart-wrap">

                    <p class="st-chart-scale">

                        Skala batang:
                        0–<?= stAngka($skalaPesanan) ?> pesanan.

                        Geser grafik ke samping jika
                        seluruh periode belum terlihat.

                    </p>

                    <div
                        class="st-chart-scroll"
                        tabindex="0"
                        role="region"
                        aria-label="Grafik jumlah pesanan per <?= stEscape($namaKelompok) ?>"
                    >

                        <div class="st-chart">

                            <?php foreach ($rekap as $baris): ?>

                                <?php

                                $tinggi = $baris['pesanan'] > 0
                                    ? max(
                                        1,
                                        (int) round(
                                            $baris['pesanan']
                                            / $skalaPesanan
                                            * 210
                                        )
                                    )
                                    : 0;

                                ?>

                                <div class="st-column">

                                    <span class="st-column-value">
                                        <?= stAngka($baris['pesanan']) ?>
                                    </span>

                                    <div class="st-plot">

                                        <span
                                            class="st-bar"
                                            style="height:<?= $tinggi ?>px"
                                            aria-hidden="true"
                                        ></span>

                                    </div>

                                    <span class="st-column-label">
                                        <?= stEscape($baris['label']) ?>
                                    </span>

                                </div>

                            <?php endforeach; ?>

                        </div>

                    </div>

                </div>

            <?php endif; ?>

        </section>

        <div class="st-grid">

            <!-- STATUS PESANAN -->

            <section
                class="st-panel"
                aria-labelledby="judul-status"
            >

                <div class="st-panel-head">

                    <h2 id="judul-status">
                        Status pesanan
                    </h2>

                    <p class="st-note">
                        Status saat ini dari pesanan
                        yang dibuat dalam periode terpilih.
                    </p>

                </div>

                <?php if ($totalPesanan === 0): ?>

                    <p class="st-empty">
                        Belum ada pesanan untuk ditampilkan.
                    </p>

                <?php else: ?>

                    <ul class="st-status-list">

                        <?php foreach ($daftarStatus as $status): ?>

                            <?php

                            $persen =
                                $status['jumlah']
                                / $totalPesanan
                                * 100;

                            $lebar = number_format(
                                $persen,
                                4,
                                '.',
                                ''
                            );

                            ?>

                            <li class="st-status-item">

                                <div class="st-row-title">

                                    <span>
                                        <?= stEscape($status['label']) ?>
                                    </span>

                                    <strong>

                                        <?= stAngka($status['jumlah']) ?>

                                        ·

                                        <?= number_format(
                                            $persen,
                                            1,
                                            ',',
                                            '.'
                                        ) ?>%

                                    </strong>

                                </div>

                                <div
                                    class="st-track"
                                    aria-hidden="true"
                                >

                                    <span
                                        class="st-fill"
                                        style="
                                            width:<?= $lebar ?>%;
                                            background:<?= stEscape($status['warna']) ?>;
                                        "
                                    ></span>

                                </div>

                            </li>

                        <?php endforeach; ?>

                    </ul>

                <?php endif; ?>

            </section>

            <!-- ALAT PALING SERING DISEWA -->

            <section
                class="st-panel"
                aria-labelledby="judul-alat"
            >

                <div class="st-panel-head">

                    <h2 id="judul-alat">
                        Alat paling sering disewa
                    </h2>

                    <p class="st-note">
                        Lima alat teratas berdasarkan jumlah
                        unit yang diserahkan dalam periode,
                        termasuk alat di dalam paket.
                    </p>

                </div>

                <?php if (!$alatTeratas): ?>

                    <p class="st-empty">
                        Belum ada penyerahan alat dalam periode ini.
                        Pesanan yang baru disetujui belum ikut dihitung.
                    </p>

                <?php else: ?>

                    <ol class="st-rank-list">

                        <?php foreach ($alatTeratas as $urutan => $alat): ?>

                            <?php

                            $unit = (int) $alat['jumlah_unit'];

                            $jumlahBooking =
                                (int) $alat['jumlah_pesanan'];

                            $lebar = number_format(
                                $unit / max(1, $maksAlat) * 100,
                                4,
                                '.',
                                ''
                            );

                            ?>

                            <li class="st-rank-item">

                                <div class="st-row-title">

                                    <span>
                                        <?= $urutan + 1 ?>.
                                        <?= stEscape($alat['nama_alat']) ?>
                                    </span>

                                    <strong>
                                        <?= stAngka($unit) ?> unit
                                    </strong>

                                </div>

                                <div
                                    class="st-track"
                                    aria-hidden="true"
                                >

                                    <span
                                        class="st-fill st-rank-fill"
                                        style="width:<?= $lebar ?>%"
                                    ></span>

                                </div>

                                <p class="st-rank-small">

                                    Dari
                                    <?= stAngka($jumlahBooking) ?>
                                    pesanan.

                                    Unit yang sama dihitung kembali
                                    jika disewa pada pesanan berbeda.

                                </p>

                            </li>

                        <?php endforeach; ?>

                    </ol>

                <?php endif; ?>

            </section>

        </div>

        <!-- REKAP KEUANGAN -->

        <section
            class="st-panel"
            aria-labelledby="judul-rekap"
        >

            <div class="st-panel-head">

                <h2 id="judul-rekap">
                    Rekap keuangan
                </h2>

                <p class="st-note">

                    Pembayaran masuk, ganti rugi uang selesai, dan refund berhasil
                    dikelompokkan per <?= stEscape($namaKelompok) ?> berdasarkan
                    tanggal pembayaran atau penyelesaian masing-masing.

                    Refund menunggu tidak dikurangkan.

                </p>

            </div>

            <div class="st-table-scroll">

                <table class="st-table">

                    <thead>

                        <tr>

                            <th scope="col">
                                <?= $perBulan
                                    ? 'Bulan'
                                    : 'Tanggal' ?>
                            </th>

                            <th scope="col" class="angka">
                                Pembayaran masuk
                            </th>

                            <th scope="col" class="angka">Ganti rugi diterima</th>

                            <th scope="col" class="angka">
                                Refund berhasil
                            </th>

                            <th scope="col" class="angka">
                                Penerimaan bersih
                            </th>

                        </tr>

                    </thead>

                    <tbody>

                        <?php foreach ($rekap as $baris): ?>

                            <?php

                            $bersih =
                                $baris['pembayaran']
                                + $baris['ganti_rugi']
                                - $baris['refund'];

                            ?>

                            <tr>

                                <td>
                                    <?= stEscape($baris['label']) ?>
                                </td>

                                <td class="angka">
                                    <?= stRupiah($baris['pembayaran']) ?>
                                </td>

                                <td class="angka"><?= stRupiah($baris['ganti_rugi']) ?></td>

                                <td class="angka">
                                    <?= stRupiah($baris['refund']) ?>
                                </td>

                                <td class="angka <?= $bersih < 0
                                    ? 'st-negatif'
                                    : '' ?>">

                                    <?= stRupiah($bersih) ?>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                    <tfoot>

                        <tr>

                            <td>Total periode</td>

                            <td class="angka">
                                <?= stRupiah($totalPembayaran) ?>
                            </td>

                            <td class="angka"><?= stRupiah($totalGantiRugi) ?></td>

                            <td class="angka">
                                <?= stRupiah($totalRefund) ?>
                            </td>

                            <td class="angka <?= $penerimaanBersih < 0
                                ? 'st-negatif'
                                : '' ?>">

                                <?= stRupiah($penerimaanBersih) ?>

                            </td>

                        </tr>

                    </tfoot>

                </table>

            </div>

            <p class="st-table-footnote">

                <?php if (
                    $totalPembayaran === 0
                    && $totalRefund === 0
                    && $totalGantiRugi === 0
                ): ?>

                    Tidak ada pembayaran, ganti rugi, atau refund
                    dalam periode ini.

                <?php endif; ?>

                Penerimaan bersih bukan laba. Hanya ganti rugi dalam bentuk uang
                yang sudah selesai dihitung. Denda keterlambatan dan biaya
                operasional belum diperhitungkan.

                Refund pada periode ini dapat berasal
                dari pembayaran periode sebelumnya.

                <?php if ($perBulan): ?>

                    Bulan pertama dan terakhir hanya
                    mencakup tanggal yang masuk dalam filter.

                <?php endif; ?>

            </p>

        </section>

        <!-- RINCIAN GANTI RUGI -->
        <section class="st-panel" aria-labelledby="judul-ganti-rugi">
            <div class="st-panel-head">
                <h2 id="judul-ganti-rugi">Rincian ganti rugi kerusakan / kehilangan</h2>
                <p class="st-note">Penggantian uang berstatus selesai pada periode terpilih.</p>
            </div>
            <div class="st-table-scroll">
                <table class="st-table">
                    <thead><tr>
                        <th scope="col">Tanggal selesai</th>
                        <th scope="col">Kode booking</th>
                        <th scope="col">Alat / unit</th>
                        <th scope="col">Jenis masalah</th>
                        <th scope="col" class="angka">Nominal</th>
                    </tr></thead>
                    <tbody>
                    <?php if (!$rincianGantiRugi): ?>
                        <tr><td colspan="5">Belum ada ganti rugi uang selesai pada periode ini.</td></tr>
                    <?php else: ?>
                        <?php foreach ($rincianGantiRugi as $detail): ?>
                            <tr>
                                <td><?= stEscape((new DateTimeImmutable($detail['diselesaikan_pada']))->format('d/m/Y H:i')) ?> WIB</td>
                                <td><?= stEscape($detail['kode_booking']) ?></td>
                                <td><?= stEscape($detail['nama_alat']) ?><br><small><?= stEscape($detail['kode_unit']) ?></small></td>
                                <td><?= stEscape(ucfirst($detail['jenis_masalah'])) ?></td>
                                <td class="angka"><?= stRupiah((int) $detail['nominal']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                    <tfoot><tr>
                        <td colspan="4">Total ganti rugi periode</td>
                        <td class="angka"><?= stRupiah($totalGantiRugi) ?></td>
                    </tr></tfoot>
                </table>
            </div>
            <p class="st-table-footnote">Penggantian barang, perbaikan, serta penggantian uang yang belum selesai tidak masuk penerimaan kas.</p>
        </section>

    <?php endif; ?>

</main>

<?php require $root . '/includes/admin/footer.php'; ?>

<script>

(() => {

    const awal = document.getElementById(
        'tanggal-awal'
    );

    const akhir = document.getElementById(
        'tanggal-akhir'
    );

    awal.addEventListener('change', () => {

        akhir.min = awal.value || '1000-01-01';

    });

})();

</script>

</body>
</html>