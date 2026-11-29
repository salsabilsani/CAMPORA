<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/akses.php';

$admin = wajibRole($koneksi, ['admin']);

$sekarang = new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
$hariIni = $sekarang->format('Y-m-d');

$periode = ($_GET['periode'] ?? '') === 'minggu' ? 'minggu' : 'bulan';

if ($periode === 'minggu') {
    $awalPeriode = $sekarang->modify('monday this week')->setTime(0, 0);
} else {
    $awalPeriode = $sekarang->modify('first day of this month')->setTime(0, 0);
}

$mulai = $awalPeriode->format('Y-m-d H:i:s');
$sampai = $sekarang->format('Y-m-d H:i:s');

$escape = static function (string $teks): string {
    return htmlspecialchars($teks, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$rupiah = static function ($nominal): string {
    $nilai = (int) $nominal;
    return ($nilai < 0 ? '-Rp' : 'Rp') . number_format(abs($nilai), 0, ',', '.');
};

$formatTanggal = static function (string $tanggal): string {
    return (new DateTimeImmutable($tanggal))->format('d/m/Y');
};

$kartu = [
    ['Menunggu persetujuan', 'menunggu_persetujuan', 'pesanan'],
    ['Pengambilan hari ini', 'pengambilan_hari_ini', 'pesanan'],
    ['Sedang disewa', 'sedang_disewa', 'pesanan'],
    ['Menunggu pemeriksaan', 'menunggu_pemeriksaan', 'unit'],
    ['Rusak atau hilang', 'rusak_hilang', 'unit'],
];

$ringkasan = null;
$antrean = null;
$pemasukan = null;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $stmt = $koneksi->prepare("
        SELECT
            COUNT(CASE WHEN status_reservasi = 'menunggu_persetujuan'
                       THEN 1 END) AS menunggu_persetujuan,
            COUNT(CASE WHEN status_reservasi = 'confirmed' AND tanggal_mulai = ?
                       THEN 1 END) AS pengambilan_hari_ini,
            COUNT(CASE WHEN status_reservasi = 'diambil'
                       THEN 1 END) AS sedang_disewa
        FROM reservasi
    ");
    $stmt->bind_param('s', $hariIni);
    $stmt->execute();
    $pesanan = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $unit = $koneksi->query("
        SELECT
            COUNT(CASE WHEN status_fisik = 'menunggu_pemeriksaan'
                       THEN 1 END) AS menunggu_pemeriksaan,
            COUNT(CASE WHEN status_fisik IN ('rusak', 'hilang')
                       THEN 1 END) AS rusak_hilang
        FROM unit_alat
        WHERE dinonaktifkan_pada IS NULL
    ")->fetch_assoc();

    $ringkasan = array_merge($pesanan, $unit);

    $antrean = $koneksi->query("
        SELECT kode_booking, nama_kontak, tanggal_mulai, tanggal_akhir, total_sewa
        FROM reservasi
        WHERE status_reservasi = 'menunggu_persetujuan'
        ORDER BY dibuat_pada ASC, id_reservasi ASC
        LIMIT 10
    ")->fetch_all(MYSQLI_ASSOC);
} catch (mysqli_sql_exception $error) {
    error_log('CAMPORA ringkasan admin: ' . $error->getMessage());
}

try {
    // Pembayaran dan refund masing-masing mengikuti tanggal pencatatannya.
    $stmt = $koneksi->prepare("
        SELECT
            (
                SELECT COALESCE(SUM(nominal), 0)
                FROM pembayaran
                WHERE status_pembayaran = 'berhasil'
                  AND dibayar_pada BETWEEN ? AND ?
            )
            -
            (
                SELECT COALESCE(SUM(nominal), 0)
                FROM refund
                WHERE diproses_pada BETWEEN ? AND ?
            ) AS pemasukan_bersih
    ");
    $stmt->bind_param('ssss', $mulai, $sampai, $mulai, $sampai);
    $stmt->execute();
    $hasil = $stmt->get_result()->fetch_assoc();
    $pemasukan = $hasil['pemasukan_bersih'];
    $stmt->close();
} catch (mysqli_sql_exception $error) {
    error_log('CAMPORA pemasukan admin: ' . $error->getMessage());
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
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
            padding: clamp(24px, 4vw, 64px);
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

        .dashboard-kartu {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(100%, 175px), 1fr));
            gap: 14px;
            margin-bottom: 24px;
        }

        .dashboard-kartu article,
        .dashboard-panel {
            background: #fffaf5;
            border: 1px solid #e1cdbf;
            border-radius: 20px;
            box-shadow: 0 4px 14px rgba(52, 29, 20, .04);
        }

        .dashboard-kartu article {
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            gap: 20px;
            padding: 20px;
        }

        .dashboard-kartu article:first-child {
            color: #fffaf5;
            background: linear-gradient(135deg, #172334, #783252);
            border-color: #513549;
        }

        .dashboard-kartu h2 {
            font-size: 16px;
            line-height: 1.4;
        }

        .dashboard-kartu strong {
            margin-right: 5px;
            font-size: 36px;
            line-height: 1;
        }

        .dashboard-panel {
            margin-bottom: 24px;
            padding: clamp(18px, 3vw, 32px);
        }

        .dashboard-panel h2 {
            font-size: 26px;
            letter-spacing: -.03em;
        }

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
    </style>
</head>
<body class="campora-admin-layout">
    <?php require $root . '/includes/admin/sidebar.php'; ?>

    <main class="dashboard">
        <header class="dashboard-header">
            <div>
                <h1>Dashboard admin</h1>
                <p>Selamat datang, <?= $escape((string) $admin['nama']) ?>.</p>
            </div>

            <time class="dashboard-tanggal" datetime="<?= $hariIni ?>">
                <?= $sekarang->format('d/m/Y') ?> · WIB
            </time>
        </header>

        <?php if ($ringkasan === null): ?>
            <p class="dashboard-error" role="alert">Ringkasan operasional gagal dimuat.</p>
        <?php else: ?>
            <section class="dashboard-kartu" aria-label="Ringkasan operasional">
                <?php foreach ($kartu as [$judul, $kolom, $satuan]): ?>
                    <article>
                        <h2><?= $escape($judul) ?></h2>
                        <p>
                            <strong><?= (int) $ringkasan[$kolom] ?></strong>
                            <?= $escape($satuan) ?>
                        </p>
                    </article>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>

        <section class="dashboard-panel" id="pemasukan" aria-labelledby="judul-pemasukan">
            <div class="pemasukan-header">
                <div>
                    <h2 id="judul-pemasukan">Pemasukan sewa</h2>
                    <p class="keterangan">
                        <?= $awalPeriode->format('d/m/Y') ?> – <?= $sekarang->format('d/m/Y') ?>
                    </p>
                </div>

                <nav class="pilihan-periode" aria-label="Periode pemasukan">
                    <a href="?periode=minggu#pemasukan"
                       <?= $periode === 'minggu' ? 'aria-current="true"' : '' ?>>
                        Minggu ini
                    </a>
                    <a href="?periode=bulan#pemasukan"
                       <?= $periode === 'bulan' ? 'aria-current="true"' : '' ?>>
                        Bulan ini
                    </a>
                </nav>
            </div>

            <?php if ($pemasukan === null): ?>
                <p class="dashboard-error" role="alert">Data pemasukan gagal dimuat.</p>
            <?php else: ?>
                <p class="nominal"><?= $rupiah($pemasukan) ?></p>
                <p class="keterangan">Pembayaran QRIS simulasi setelah refund.</p>
            <?php endif; ?>
        </section>

        <section class="dashboard-panel" aria-labelledby="judul-antrean">
            <h2 id="judul-antrean">Antrean persetujuan</h2>

            <?php if ($antrean === null): ?>
                <p class="dashboard-error" role="alert">Antrean persetujuan gagal dimuat.</p>
            <?php elseif (!$antrean): ?>
                <div class="dashboard-kosong">
                    <strong>Belum ada pesanan yang menunggu persetujuan.</strong>
                    <p>Pesanan yang perlu diperiksa admin akan muncul di sini.</p>
                </div>
            <?php else: ?>
                <div class="dashboard-tabel">
                    <table aria-labelledby="judul-antrean">
                        <thead>
                            <tr>
                                <th scope="col">Kode booking</th>
                                <th scope="col">Nama penyewa</th>
                                <th scope="col">Mulai sewa</th>
                                <th scope="col">Akhir sewa</th>
                                <th scope="col">Total sewa</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($antrean as $pesananAntrean): ?>
                                <tr>
                                    <td><?= $escape($pesananAntrean['kode_booking']) ?></td>
                                    <td><?= $escape($pesananAntrean['nama_kontak']) ?></td>
                                    <td><?= $formatTanggal($pesananAntrean['tanggal_mulai']) ?></td>
                                    <td><?= $formatTanggal($pesananAntrean['tanggal_akhir']) ?></td>
                                    <td><?= $rupiah($pesananAntrean['total_sewa']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ((int) $ringkasan['menunggu_persetujuan'] > count($antrean)): ?>
                    <p class="keterangan">
                        Menampilkan <?= count($antrean) ?> pesanan paling lama dari
                        <?= (int) $ringkasan['menunggu_persetujuan'] ?> pesanan dalam antrean.
                    </p>
                <?php endif; ?>
            <?php endif; ?>
        </section>

        <?php require $root . '/includes/admin/footer.php'; ?>
    </main>
</body>
</html>