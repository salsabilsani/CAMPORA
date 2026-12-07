<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/akses.php';

$admin = wajibRole($koneksi, ['admin']);

$sekarang = new DateTimeImmutable(
    'now',
    new DateTimeZone('Asia/Jakarta')
);

$hariIni = $sekarang->format('Y-m-d');

$periode = ($_GET['periode'] ?? '') === 'minggu'
    ? 'minggu'
    : 'bulan';

if ($periode === 'minggu') {
    $awalPeriode = $sekarang
        ->modify('monday this week')
        ->setTime(0, 0);
} else {
    $awalPeriode = $sekarang
        ->modify('first day of this month')
        ->setTime(0, 0);
}

$mulai = $awalPeriode->format('Y-m-d H:i:s');
$sampai = $sekarang->format('Y-m-d H:i:s');

$escape = static function (string $teks): string {
    return htmlspecialchars(
        $teks,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
};

$rupiah = static function ($nominal): string {
    $nilai = (int) $nominal;

    return ($nilai < 0 ? '-Rp' : 'Rp')
        . number_format(abs($nilai), 0, ',', '.');
};

$formatTanggal = static function (string $tanggal): string {
    return (new DateTimeImmutable($tanggal))
        ->format('d/m/Y');
};

// ==================================================
// DAFTAR KARTU DASHBOARD
// ==================================================

$kartu = [
    'Antrean prioritas' => [
        [
            'Menunggu persetujuan',
            'menunggu_persetujuan',
            'pesanan',
            'penyewaan/persetujuan/index.php',
            'Pembayaran sudah berhasil',
            'prioritas'
        ],
        [
            'Menunggu pembayaran',
            'menunggu_bayar',
            'pesanan',
            'penyewaan/transaksi/index.php',
            'Reservasi belum dibayar',
            ''
        ],
        [
            'Menunggu pengambilan',
            'menunggu_ambil',
            'pesanan',
            'penyewaan/pengambilan/index.php',
            'Semua jadwal disetujui',
            ''
        ],
        [
            'Pengajuan pembatalan',
            'pembatalan_pending',
            'pengajuan',
            'penyewaan/pembatalan/index.php?tab=menunggu',
            'Menunggu keputusan',
            'prioritas'
        ],
        [
            'Menunggu refund',
            'refund_pending',
            'transaksi',
            'penyewaan/pembatalan/index.php?tab=refund_pending',
            'Perlu bukti dan konfirmasi',
            'prioritas'
        ],
    ],

    'Operasional sewa' => [
        [
            'Pengambilan hari ini',
            'pengambilan_hari_ini',
            'pesanan',
            'penyewaan/pengambilan/index.php',
            'Jadwal mulai hari ini',
            ''
        ],
        [
            'Sedang disewa',
            'sedang_disewa',
            'pesanan',
            'penyewaan/transaksi/index.php',
            'Alat sudah diserahkan',
            ''
        ],
        [
            'Menunggu pengembalian',
            'menunggu_kembali',
            'pesanan',
            'penyewaan/pengembalian/index.php',
            'Belum atau sebagian kembali',
            ''
        ],
        [
            'Terlambat kembali',
            'terlambat',
            'pesanan',
            'penyewaan/pengembalian/index.php',
            'Melewati batas pengembalian',
            'prioritas'
        ],
        [
            'Menunggu pemeriksaan',
            'menunggu_pemeriksaan',
            'unit',
            'penyewaan/pemeriksaan/index.php',
            'Unit diterima, belum diperiksa',
            'prioritas'
        ],
    ],

    'Pemantauan transaksi dan inventaris' => [
        [
            'Penggantian belum selesai',
            'penggantian_pending',
            'kasus',
            'penyewaan/kerusakan/index.php',
            'Perlu penyelesaian',
            'prioritas'
        ],
        [
            'Unit rusak / hilang',
            'rusak_hilang',
            'unit',
            'master/unit/index.php',
            'Inventaris aktif bermasalah',
            ''
        ],
        [
            'Refund berhasil',
            'refund_berhasil',
            'transaksi',
            'penyewaan/pembatalan/index.php?tab=refund',
            'Seluruh refund selesai',
            ''
        ],
        [
            'Reservasi selesai',
            'selesai',
            'pesanan',
            'penyewaan/transaksi/index.php',
            'Seluruh riwayat selesai',
            ''
        ],
        [
            'Total reservasi',
            'total_reservasi',
            'pesanan',
            'penyewaan/transaksi/index.php',
            'Seluruh status reservasi',
            ''
        ],
    ],
];

$ringkasan = null;
$antrean = null;
$pemasukan = null;
$keuangan = null;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// ==================================================
// STATISTIK OPERASIONAL
// ==================================================

try {
    $stmt = $koneksi->prepare("
        SELECT
            COUNT(*) AS total_reservasi,

            COUNT(CASE
                WHEN r.status_reservasi = 'menunggu_persetujuan'
                AND p.status_pembayaran = 'berhasil'
                THEN 1 END
            ) AS menunggu_persetujuan,

            COUNT(CASE
                WHEN r.status_reservasi = 'menunggu_persetujuan'
                AND p.status_pembayaran = 'menunggu'
                THEN 1 END
            ) AS menunggu_bayar,

            COUNT(CASE
                WHEN r.status_reservasi = 'confirmed'
                AND r.diambil_pada IS NULL
                THEN 1 END
            ) AS menunggu_ambil,

            COUNT(CASE
                WHEN r.status_reservasi = 'confirmed'
                AND r.diambil_pada IS NULL
                AND r.tanggal_mulai = ?
                THEN 1 END
            ) AS pengambilan_hari_ini,

            COUNT(CASE
                WHEN r.status_reservasi = 'diambil'
                THEN 1 END
            ) AS sedang_disewa,

            COUNT(CASE
                WHEN r.status_reservasi
                    IN ('diambil', 'pengembalian')
                AND (
                    k.status_pengembalian IS NULL
                    OR k.status_pengembalian = 'terbuka'
                )
                THEN 1 END
            ) AS menunggu_kembali,

            COUNT(CASE
                WHEN r.status_reservasi
                    IN ('diambil', 'pengembalian')
                AND (
                    k.status_pengembalian IS NULL
                    OR k.status_pengembalian = 'terbuka'
                )
                AND r.batas_kembali < ?
                THEN 1 END
            ) AS terlambat,

            COUNT(CASE
                WHEN r.status_reservasi = 'selesai'
                THEN 1 END
            ) AS selesai

        FROM reservasi r

        LEFT JOIN pembayaran p
            ON p.id_reservasi = r.id_reservasi

        LEFT JOIN pengembalian k
            ON k.id_reservasi = r.id_reservasi
    ");

    $stmt->bind_param(
        'ss',
        $hariIni,
        $sampai
    );

    $stmt->execute();

    $pesanan = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    $tambahan = $koneksi->query("
        SELECT

            (
                SELECT COUNT(*)
                FROM pengajuan_pembatalan
                WHERE status_pengajuan = 'pending'
            ) AS pembatalan_pending,

            (
                SELECT COUNT(*)
                FROM refund
                WHERE status_refund = 'diproses'
            ) AS refund_pending,

            (
                SELECT COUNT(*)
                FROM refund
                WHERE status_refund = 'berhasil'
            ) AS refund_berhasil,

            (
                SELECT COUNT(*)
                FROM penggantian
                WHERE status_penggantian = 'belum_selesai'
            ) AS penggantian_pending,

            (
                SELECT COUNT(*)
                FROM unit_alat
                WHERE dinonaktifkan_pada IS NULL
                AND status_fisik IN ('rusak', 'hilang')
            ) AS rusak_hilang,

            (
                SELECT COUNT(*)
                FROM detail_pengembalian d

                JOIN reservasi r
                    ON r.id_reservasi = d.id_reservasi

                WHERE r.status_reservasi = 'pengembalian'
                AND d.status_penerimaan = 'diterima'
                AND d.hasil_pemeriksaan IS NULL
            ) AS menunggu_pemeriksaan

    ")->fetch_assoc();

    $ringkasan = array_merge(
        $pesanan,
        $tambahan
    );

    // Antrean persetujuan yang sudah dibayar.

    $antrean = $koneksi->query("
        SELECT
            r.id_reservasi,
            r.kode_booking,
            r.nama_kontak,
            r.tanggal_mulai,
            r.tanggal_akhir,
            r.total_sewa

        FROM reservasi r

        JOIN pembayaran p
            ON p.id_reservasi = r.id_reservasi

        WHERE r.status_reservasi = 'menunggu_persetujuan'
        AND p.status_pembayaran = 'berhasil'

        ORDER BY
            r.tanggal_mulai,
            p.dibayar_pada,
            r.id_reservasi

        LIMIT 10

    ")->fetch_all(MYSQLI_ASSOC);

} catch (mysqli_sql_exception $error) {
    error_log(
        'CAMPORA ringkasan admin: '
        . $error->getMessage()
    );
}

// ==================================================
// RINGKASAN KEUANGAN
// ==================================================

$akhirKeuangan = $sekarang->modify('tomorrow')->format('Y-m-d 00:00:00');

try {
    $stmt = $koneksi->prepare("
        SELECT

            (
                SELECT COALESCE(SUM(nominal), 0)
                FROM pembayaran
                WHERE status_pembayaran = 'berhasil'
                AND dibayar_pada >= ? AND dibayar_pada < ?
            ) AS pembayaran,

            (
                SELECT COALESCE(SUM(nominal), 0)
                FROM refund
                WHERE status_refund = 'berhasil'
                AND diselesaikan_pada >= ? AND diselesaikan_pada < ?
            ) AS refund_selesai,

            (
                SELECT COALESCE(SUM(nominal), 0)
                FROM penggantian
                WHERE bentuk_penggantian = 'uang'
                AND status_penggantian = 'selesai'
                AND diselesaikan_pada >= ? AND diselesaikan_pada < ?
            ) AS ganti_rugi,

            (
                SELECT COUNT(*)
                FROM penggantian
                WHERE bentuk_penggantian = 'uang'
                AND status_penggantian = 'selesai'
                AND diselesaikan_pada IS NULL
            ) AS ganti_rugi_tanpa_tanggal,

            (
                SELECT COALESCE(SUM(nominal), 0)
                FROM refund
                WHERE status_refund = 'diproses'
            ) AS refund_pending,

            (
                SELECT COUNT(*)
                FROM refund
                WHERE status_refund = 'berhasil'
                AND diselesaikan_pada IS NULL
            ) AS refund_tanpa_tanggal
    ");

    $stmt->bind_param(
        'ssssss',
        $mulai, $akhirKeuangan,
        $mulai, $akhirKeuangan,
        $mulai, $akhirKeuangan
    );

    $stmt->execute();

    $keuangan = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    $pemasukan =
        (int) $keuangan['pembayaran']
        + (int) $keuangan['ganti_rugi']
        - (int) $keuangan['refund_selesai'];

} catch (mysqli_sql_exception $error) {
    error_log(
        'CAMPORA pemasukan admin: '
        . $error->getMessage()
    );
}
?>

<!DOCTYPE html>
<html lang="id">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1">

    <title>Dashboard Admin | CAMPORA</title>

    <style>

        body.campora-admin-layout {
            background: #f6efe8;
            color: #152232;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .dashboard,
        .dashboard * {
            box-sizing: border-box;
        }

        .dashboard {
            width: 100%;
            max-width: 1580px;
            margin: 0 auto;
            padding: clamp(18px, 2.5vw, 38px);
        }

        .dashboard h1,
        .dashboard h2,
        .dashboard p {
            margin: 0;
        }

        .dashboard-header,
        .pemasukan-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            flex-wrap: wrap;
            gap: 16px;
        }

        .dashboard-header {
            margin-bottom: 28px;
        }

        .dashboard h1 {
            font-size: clamp(32px, 4vw, 48px);
            line-height: 1.15;
            letter-spacing: -.04em;
        }

        .dashboard-header p,
        .dashboard .keterangan {
            margin-top: 8px;
            color: #655852;
        }

        .dashboard-tanggal {
            padding: 9px 14px;
            background: #fffaf5;
            border: 1px solid #dfcfc2;
            border-radius: 24px;
            font-size: 14px;
        }

        /* KARTU OPERASIONAL */

        .dashboard-grup {
            margin-bottom: 23px;
        }

        .dashboard-grup > h2 {
            font-size: 17px;
            margin-bottom: 12px;
        }

        .dashboard-kartu,
        .finance-grid {
            display: grid;
            grid-template-columns:
                repeat(5, minmax(0, 1fr));
            gap: 12px;
        }

        .dashboard-card,
        .dashboard-panel,
        .finance-card {
            background: #fffaf5;
            border: 1px solid #e1cdbf;
            border-radius: 18px;
            box-shadow:
                0 4px 14px rgba(52,29,20,.04);
        }

        .dashboard-card,
        .finance-card {
            display: flex;
            flex-direction: column;
            gap: 12px;
            min-width: 0;
            padding: 15px;
            text-decoration: none;
            color: inherit;

            transition:
                transform .18s,
                box-shadow .18s;
        }

        .dashboard-card:hover,
        .finance-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 9px 20px #43293d1c;
        }

        .dashboard-card:focus-visible,
        .finance-card:focus-visible,
        .dashboard-link:focus-visible {
            outline: 3px solid #a93168;
            outline-offset: 3px;
        }

        .dashboard-card h3 {
            font-size: 14px;
            line-height: 1.35;
            margin: 0;
            min-height: 38px;
        }

        .dashboard-card strong {
            font-size: 32px;
            line-height: 1;
            margin-right: 4px;
        }

        .dashboard-card p {
            font-size: 12px;
        }

        .dashboard-card small {
            font-size: 11px;
            color: #655852;
            line-height: 1.4;
        }

        .dashboard-card .card-bottom {
            margin-top: auto;

            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 5px;
        }

        .dashboard-card .card-arrow {
            color: #732553;
            font-weight: 800;
        }

        .dashboard-card.prioritas.ada {
            background: #fff0e9;
            border-color: #e8a8a6;
        }

        .dashboard-card.prioritas.ada strong {
            color: #a1324d;
        }

        /* KARTU KEUANGAN */

        .finance-grid {
            grid-template-columns:
                repeat(5, minmax(0, 1fr));

            margin-top: 20px;
        }

        .finance-card {
            gap: 8px;
        }

        .finance-card strong {
            font-size: clamp(18px, 1.7vw, 28px);
            overflow-wrap: anywhere;
        }

        .finance-card span {
            font-size: 13px;
            font-weight: 650;
        }

        .finance-card small {
            font-size: 12px;
            line-height: 1.4;
        }

        .finance-card.utama {
            color: #fffaf5;

            background: linear-gradient(
                135deg,
                #172334,
                #783252
            );

            border-color: #513549;
        }

        .dashboard-link {
            display: inline-block;
            margin-top: 12px;
            color: #732553;
            font-weight: 700;
            text-decoration: none;
            font-size: 14px;
        }

        .dashboard-link:hover {
            text-decoration: underline;
        }

        .dashboard-panel {
            margin-bottom: 24px;
            padding: clamp(18px, 3vw, 32px);
        }

        .dashboard-panel h2 {
            font-size: 26px;
            letter-spacing: -.03em;
        }

        /* FILTER PERIODE */

        .pilihan-periode {
            display: inline-flex;
            flex-wrap: wrap;
            gap: 4px;
            padding: 4px;
            border-radius: 20px;
            background: #f2e6dc;
        }

        .pilihan-periode a {
            padding: 8px 14px;
            border-radius: 16px;
            color: #583d48;
            font-size: 14px;
            font-weight: 650;
            text-decoration: none;
        }

        .pilihan-periode a[aria-current="true"] {
            background: #79325a;
            color: white;
        }

        .pilihan-periode a:focus-visible {
            outline: 2px solid #172334;
            outline-offset: 2px;
        }

        .dashboard .nominal {
            margin-top: 18px;
            font-size: clamp(32px, 4vw, 46px);
            font-weight: 750;
            line-height: 1.2;
            letter-spacing: -.04em;
            overflow-wrap: anywhere;
        }

        .dashboard .keterangan {
            font-size: 14px;
        }

        /* NOTIFIKASI */

        .dashboard-kosong,
        .dashboard-error {
            margin-top: 16px;
            padding: 20px;
            border-radius: 14px;
        }

        .dashboard-kosong {
            border: 1px dashed #d5bfb0;
            background: #f8f0e8;
            text-align: center;
        }

        .dashboard-kosong p {
            margin-top: 6px;
            color: #655852;
        }

        .dashboard .dashboard-error {
            margin: 16px 0;
            background: #ffe7e7;
            color: #7d2332;
        }

        /* TABEL ANTREAN */

        .dashboard-tabel {
            margin-top: 16px;
            overflow-x: auto;
        }

        .dashboard table {
            width: 100%;
            border-collapse: collapse;
            font-size: 15px;
        }

        .dashboard th,
        .dashboard td {
            padding: 14px 12px;
            border-bottom: 1px solid #eadbd0;
            text-align: left;
        }

        .dashboard th {
            background: #f3e7dc;
        }

        .dashboard td:first-child,
        .dashboard td:last-child {
            white-space: nowrap;
        }

        .dashboard td:last-child,
        .dashboard th:last-child {
            text-align: right;
        }

        /* RESPONSIVE */

        @media (max-width: 1190px) {
            .dashboard-kartu {
                grid-template-columns:
                    repeat(3, minmax(0, 1fr));
            }

            .finance-grid {
                grid-template-columns:
                    repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 620px) {
            .dashboard-kartu {
                grid-template-columns:
                    repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 350px) {
            .dashboard-kartu,
            .finance-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .dashboard-card,
            .finance-card {
                transition: none;
            }
        }

    </style>

</head>

<body class="campora-admin-layout">

<?php require $root . '/includes/admin/sidebar.php'; ?>

<main class="dashboard">

    <!-- HEADER DASHBOARD -->

    <header class="dashboard-header">

        <div>
            <h1>Dashboard admin</h1>

            <p>
                Selamat datang,
                <?= $escape((string) $admin['nama']) ?>.
            </p>
        </div>

        <time
            class="dashboard-tanggal"
            datetime="<?= $hariIni ?>"
        >
            <?= $sekarang->format('d/m/Y') ?> · WIB
        </time>

    </header>

    <!-- KARTU OPERASIONAL -->

    <?php if ($ringkasan === null): ?>

        <p class="dashboard-error" role="alert">
            Ringkasan operasional gagal dimuat.
        </p>

    <?php else: ?>

        <?php foreach ($kartu as $namaGrup => $daftarKartu): ?>

            <section
                class="dashboard-grup"
                aria-label="<?= $escape($namaGrup) ?>"
            >

                <h2><?= $escape($namaGrup) ?></h2>

                <div class="dashboard-kartu">

                    <?php foreach ($daftarKartu as [
                        $judul,
                        $kolom,
                        $satuan,
                        $url,
                        $catatan,
                        $kelas
                    ]): ?>

                        <a
                            class="dashboard-card
                            <?= $escape($kelas) ?>
                            <?= (int) $ringkasan[$kolom] > 0
                                ? 'ada'
                                : '' ?>"

                            href="<?= $escape($url) ?>"
                        >

                            <h3><?= $escape($judul) ?></h3>

                            <p>
                                <strong>
                                    <?= (int) $ringkasan[$kolom] ?>
                                </strong>

                                <?= $escape($satuan) ?>
                            </p>

                            <div class="card-bottom">

                                <small>
                                    <?= $escape($catatan) ?>
                                </small>

                                <span
                                    class="card-arrow"
                                    aria-hidden="true"
                                >
                                    →
                                </span>

                            </div>

                        </a>

                    <?php endforeach; ?>

                </div>

            </section>

        <?php endforeach; ?>

        <p class="keterangan" style="margin-bottom:24px">
            Kondisi terkini; beberapa kartu saling
            beririsan, misalnya sedang disewa dan
            menunggu pengembalian.
        </p>

    <?php endif; ?>

    <!-- RINGKASAN KEUANGAN -->

    <section
        class="dashboard-panel"
        id="pemasukan"
        aria-labelledby="judul-pemasukan"
    >

        <div class="pemasukan-header">

            <div>
                <h2 id="judul-pemasukan">
                    Ringkasan keuangan
                </h2>

                <p class="keterangan">
                    <?= $awalPeriode->format('d/m/Y') ?>
                    –
                    <?= $sekarang->format('d/m/Y') ?>
                </p>
            </div>

            <nav
                class="pilihan-periode"
                aria-label="Periode pemasukan"
            >

                <a
                    href="?periode=minggu#pemasukan"

                    <?= $periode === 'minggu'
                        ? 'aria-current="true"'
                        : '' ?>
                >
                    Minggu ini
                </a>

                <a
                    href="?periode=bulan#pemasukan"

                    <?= $periode === 'bulan'
                        ? 'aria-current="true"'
                        : '' ?>
                >
                    Bulan ini
                </a>

            </nav>

        </div>

        <?php if ($pemasukan === null): ?>

            <p class="dashboard-error" role="alert">
                Data pemasukan gagal dimuat.
            </p>

        <?php else: ?>

            <?php
            $laporanUrl =
                'master/statistik/index.php?awal='
                . $awalPeriode->format('Y-m-d')
                . '&akhir=' . $hariIni;
            ?>

            <div class="finance-grid">

                <a
                    class="finance-card"
                    href="<?= $escape($laporanUrl) ?>#judul-rekap"
                >
                    <span>Pembayaran masuk</span>

                    <strong>
                        <?= $rupiah($keuangan['pembayaran']) ?>
                    </strong>

                    <small>Periode terpilih</small>
                </a>

                <a class="finance-card"
                   href="<?= $escape($laporanUrl) ?>#judul-ganti-rugi">
                    <span>Ganti rugi diterima</span>
                    <strong><?= $rupiah($keuangan['ganti_rugi']) ?></strong>
                    <small>Kerusakan / kehilangan · uang selesai</small>
                </a>

                <a
                    class="finance-card"
                    href="<?= $escape($laporanUrl) ?>#judul-rekap"
                >
                    <span>Refund berhasil</span>

                    <strong>
                        <?= $rupiah($keuangan['refund_selesai']) ?>
                    </strong>

                    <small>
                        Waktu penyelesaian dalam periode
                    </small>
                </a>

                <a
                    class="finance-card"
                    href="penyewaan/pembatalan/index.php?tab=refund_pending"
                >
                    <span>Menunggu refund</span>

                    <strong>
                        <?= $rupiah($keuangan['refund_pending']) ?>
                    </strong>

                    <small>
                        Seluruh kewajiban saat ini
                    </small>
                </a>

                <a
                    class="finance-card utama"
                    href="<?= $escape($laporanUrl) ?>#judul-rekap"
                >
                    <span>Penerimaan bersih</span>

                    <strong>
                        <?= $rupiah($pemasukan) ?>
                    </strong>

                    <small>
                        Pembayaran + ganti rugi − refund berhasil
                    </small>
                </a>

            </div>

            <p class="keterangan">
                Penerimaan simulasi, bukan laba. Ganti rugi hanya mencakup
                penggantian uang yang sudah selesai. Denda keterlambatan
                dan biaya operasional belum diperhitungkan.
            </p>

            <?php if (
                (int) $keuangan['refund_tanpa_tanggal'] > 0
            ): ?>

                <p class="dashboard-error">
                    Ada
                    <?= (int) $keuangan['refund_tanpa_tanggal'] ?>
                    refund berhasil tanpa tanggal penyelesaian.
                    Data tersebut belum masuk rekap periode.
                </p>

            <?php endif; ?>

            <?php if ((int) $keuangan['ganti_rugi_tanpa_tanggal'] > 0): ?>
                <p class="dashboard-error">
                    Ada <?= (int) $keuangan['ganti_rugi_tanpa_tanggal'] ?>
                    ganti rugi uang selesai tanpa tanggal penyelesaian.
                    Data tersebut belum masuk rekap periode.
                </p>
            <?php endif; ?>

            <a
                class="dashboard-link"
                href="<?= $escape($laporanUrl) ?>"
            >
                Lihat statistik dan laporan keuangan →
            </a>

        <?php endif; ?>

    </section>

    <!-- ANTREAN PERSETUJUAN -->

    <section
        class="dashboard-panel"
        aria-labelledby="judul-antrean"
    >

        <h2 id="judul-antrean">
            Antrean persetujuan
        </h2>

        <a
            class="dashboard-link"
            href="penyewaan/persetujuan/index.php"
        >
            Buka seluruh antrean →
        </a>

        <?php if ($antrean === null): ?>

            <p class="dashboard-error" role="alert">
                Antrean persetujuan gagal dimuat.
            </p>

        <?php elseif (!$antrean): ?>

            <div class="dashboard-kosong">

                <strong>
                    Belum ada pesanan yang menunggu persetujuan.
                </strong>

                <p>
                    Pesanan yang perlu diperiksa admin
                    akan muncul di sini.
                </p>

            </div>

        <?php else: ?>

            <div class="dashboard-tabel">

                <table aria-labelledby="judul-antrean">

                    <thead>
                        <tr>
                            <th>Kode booking</th>
                            <th>Nama penyewa</th>
                            <th>Mulai sewa</th>
                            <th>Akhir sewa</th>
                            <th>Total sewa</th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php foreach ($antrean as $pesananAntrean): ?>

                            <tr>

                                <td>
                                    <a
                                        class="dashboard-link"
                                        style="margin:0"
                                        href="penyewaan/persetujuan/detail.php?kode=<?= rawurlencode($pesananAntrean['kode_booking']) ?>"
                                    >
                                        <?= $escape(
                                            $pesananAntrean['kode_booking']
                                        ) ?>
                                    </a>
                                </td>

                                <td>
                                    <?= $escape(
                                        $pesananAntrean['nama_kontak']
                                    ) ?>
                                </td>

                                <td>
                                    <?= $formatTanggal(
                                        $pesananAntrean['tanggal_mulai']
                                    ) ?>
                                </td>

                                <td>
                                    <?= $formatTanggal(
                                        $pesananAntrean['tanggal_akhir']
                                    ) ?>
                                </td>

                                <td>
                                    <?= $rupiah(
                                        $pesananAntrean['total_sewa']
                                    ) ?>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

            <?php if (
                $ringkasan !== null
                && (int) $ringkasan['menunggu_persetujuan']
                    > count($antrean)
            ): ?>

                <p class="keterangan">
                    Menampilkan <?= count($antrean) ?>
                    pesanan dari
                    <?= (int) $ringkasan['menunggu_persetujuan'] ?>
                    pesanan dalam antrean.
                </p>

            <?php endif; ?>

        <?php endif; ?>

    </section>

    <?php require $root . '/includes/admin/footer.php'; ?>

</main>

</body>
</html>