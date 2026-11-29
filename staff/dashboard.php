<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/akses.php';

$petugas = wajibRole($koneksi, ['staff']);

date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function sdEscape($nilai): string
{
    return htmlspecialchars(
        (string) $nilai,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function sdQuery(
    mysqli $db,
    string $sql,
    string $tipe = '',
    array $parameter = []
): array {
    $stmt = $db->prepare($sql);

    if ($tipe !== '') {
        $stmt->bind_param($tipe, ...$parameter);
    }

    $stmt->execute();
    $hasil = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $hasil;
}

function sdTanggal(?string $nilai, bool $jam = false): string
{
    if (!$nilai) {
        return '—';
    }

    return (new DateTimeImmutable($nilai))->format(
        $jam ? 'd/m/Y H:i' : 'd/m/Y'
    ) . ($jam ? ' WIB' : '');
}

$sekarang = new DateTimeImmutable('now');
$hariIni = $sekarang->format('Y-m-d');
$waktuSekarang = $sekarang->format('Y-m-d H:i:s');
$jamSekarang = $sekarang->format('H:i:s');

$jamLayanan = $jamSekarang >= '06:00:00'
    && $jamSekarang <= '23:00:00';

$menuTersedia = [
    'transaksi' => is_file(__DIR__ . '/penyewaan/transaksi/index.php'),
    'pengambilan' => is_file(__DIR__ . '/penyewaan/pengambilan/index.php'),
    'pengembalian' => is_file(__DIR__ . '/penyewaan/pengembalian/index.php'),
    'pemeriksaan' => is_file(__DIR__ . '/penyewaan/pemeriksaan/index.php'),
    'pembatalan' => is_file(__DIR__ . '/penyewaan/pembatalan/index.php'),
];

$pengambilanHariIni = 0;
$menungguPengembalian = 0;
$terlambatKembali = 0;
$unitMenungguPemeriksaan = 0;
$pesananMenungguPemeriksaan = 0;
$pengajuanPembatalan = 0;
$pengambilanDitahan = 0;

$antreanAmbil = [];
$antreanKembali = [];
$rincianPesanan = [];

$gagalMemuat = false;
$transaksiAktif = false;

try {
    $koneksi->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $koneksi->begin_transaction(MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    $transaksiAktif = true;

    /*
     * Antrean pengambilan:
     * confirmed, belum diambil, dan tanggal hari ini masih dalam masa sewa.
     * Pesanan pending pembatalan tetap ditampilkan dengan penanda tertahan.
     */
    $antreanAmbil = sdQuery(
        $koneksi,
        "
            SELECT
                r.id_reservasi,
                r.kode_booking,
                r.nama_kontak,
                r.telepon_kontak,
                r.tanggal_mulai,
                r.tanggal_akhir,
                r.batas_kembali,
                EXISTS (
                    SELECT 1
                    FROM pengajuan_pembatalan AS pp
                    WHERE pp.id_reservasi = r.id_reservasi
                      AND pp.status_pengajuan = 'pending'
                ) AS pembatalan_pending,
                (
                    SELECT COUNT(*)
                    FROM alokasi_unit AS au
                    WHERE au.id_reservasi = r.id_reservasi
                      AND au.dilepas_pada IS NULL
                ) AS jumlah_unit
            FROM reservasi AS r
            WHERE r.status_reservasi = 'confirmed'
              AND r.diambil_pada IS NULL
              AND r.tanggal_mulai <= ?
              AND r.tanggal_akhir >= ?
            ORDER BY r.tanggal_mulai ASC, r.id_reservasi ASC
        ",
        'ss',
        [$hariIni, $hariIni]
    );

    foreach ($antreanAmbil as $pesanan) {
        if ($pesanan['tanggal_mulai'] === $hariIni) {
            $pengambilanHariIni++;
        }

        if ((int) $pesanan['pembatalan_pending'] === 1) {
            $pengambilanDitahan++;
        }
    }

    /*
     * Hitung progres berdasarkan alokasi masing-masing pesanan.
     * Unit tanpa detail pengembalian dianggap belum kembali.
     * Unit berstatus hilang tidak dianggap sudah diterima secara fisik.
     */
    $antreanKembali = sdQuery(
        $koneksi,
        "
            SELECT
                r.id_reservasi,
                r.kode_booking,
                r.nama_kontak,
                r.telepon_kontak,
                r.tanggal_mulai,
                r.tanggal_akhir,
                r.batas_kembali,
                r.diambil_pada,
                COUNT(au.id_alokasi) AS jumlah_unit,
                SUM(
                    CASE
                        WHEN d.status_penerimaan = 'diterima' THEN 1
                        ELSE 0
                    END
                ) AS jumlah_diterima,
                SUM(
                    CASE
                        WHEN d.status_penerimaan = 'hilang' THEN 1
                        ELSE 0
                    END
                ) AS jumlah_hilang,
                SUM(
                    CASE
                        WHEN au.id_alokasi IS NOT NULL
                         AND (
                             d.status_penerimaan IS NULL
                             OR d.status_penerimaan = 'belum_kembali'
                         )
                        THEN 1
                        ELSE 0
                    END
                ) AS jumlah_belum
            FROM reservasi AS r
            LEFT JOIN alokasi_unit AS au
                ON au.id_reservasi = r.id_reservasi
            LEFT JOIN detail_pengembalian AS d
                ON d.id_alokasi = au.id_alokasi
               AND d.id_reservasi = r.id_reservasi
            WHERE r.status_reservasi IN ('diambil', 'pengembalian')
              AND r.diambil_pada IS NOT NULL
            GROUP BY
                r.id_reservasi,
                r.kode_booking,
                r.nama_kontak,
                r.telepon_kontak,
                r.tanggal_mulai,
                r.tanggal_akhir,
                r.batas_kembali,
                r.diambil_pada
            HAVING jumlah_belum > 0
            ORDER BY r.batas_kembali ASC, r.id_reservasi ASC
        "
    );

    $menungguPengembalian = count($antreanKembali);

    foreach ($antreanKembali as &$pesanan) {
        $pesanan['terlambat'] =
            $pesanan['batas_kembali'] < $waktuSekarang;

        if ($pesanan['terlambat']) {
            $terlambatKembali++;
        }
    }
    unset($pesanan);

    $hasilPemeriksaan = sdQuery(
        $koneksi,
        "
            SELECT
                COUNT(*) AS jumlah_unit,
                COUNT(DISTINCT d.id_reservasi) AS jumlah_pesanan
            FROM detail_pengembalian AS d
            INNER JOIN reservasi AS r
                ON r.id_reservasi = d.id_reservasi
            INNER JOIN pengembalian AS p
                ON p.id_pengembalian = d.id_pengembalian
               AND p.id_reservasi = d.id_reservasi
            WHERE r.status_reservasi = 'pengembalian'
              AND d.status_penerimaan = 'diterima'
              AND d.hasil_pemeriksaan IS NULL
        "
    );

    $unitMenungguPemeriksaan = (int) $hasilPemeriksaan[0]['jumlah_unit'];
    $pesananMenungguPemeriksaan = (int) $hasilPemeriksaan[0]['jumlah_pesanan'];

    $hasilPembatalan = sdQuery(
        $koneksi,
        "
            SELECT COUNT(*) AS jumlah
            FROM pengajuan_pembatalan
            WHERE status_pengajuan = 'pending'
        "
    );

    $pengajuanPembatalan = (int) $hasilPembatalan[0]['jumlah'];

    /*
     * Dashboard menampilkan maksimal 10 pesanan per antrean.
     * Jumlah kartu tetap dihitung dari seluruh antrean.
     */
    $ambilTampil = array_slice($antreanAmbil, 0, 10);
    $kembaliTampil = array_slice($antreanKembali, 0, 10);

    $idTampil = array_values(array_unique(array_merge(
        array_map(
            static fn (array $r): int => (int) $r['id_reservasi'],
            $ambilTampil
        ),
        array_map(
            static fn (array $r): int => (int) $r['id_reservasi'],
            $kembaliTampil
        )
    )));

    if ($idTampil) {
        $placeholder = implode(',', array_fill(0, count($idTampil), '?'));

        $rincian = sdQuery(
            $koneksi,
            "
                SELECT
                    id_reservasi,
                    nama_item_saat_pesan,
                    jumlah
                FROM detail_reservasi
                WHERE id_reservasi IN ($placeholder)
                ORDER BY id_reservasi, id_detail
            ",
            str_repeat('i', count($idTampil)),
            $idTampil
        );

        foreach ($rincian as $item) {
            $rincianPesanan[(int) $item['id_reservasi']][] = $item;
        }
    }

    $koneksi->commit();
    $transaksiAktif = false;
} catch (Throwable $e) {
    if ($transaksiAktif) {
        try {
            $koneksi->rollback();
        } catch (Throwable $rollbackError) {
            error_log(
                'CAMPORA rollback dashboard staf: '
                . $rollbackError->getMessage()
            );
        }
    }

    error_log('CAMPORA dashboard staf: ' . $e->getMessage());
    $gagalMemuat = true;
    http_response_code(500);
}

$kartu = [
    [
        'judul' => 'Pengambilan hari ini',
        'jumlah' => $pengambilanHariIni,
        'satuan' => 'pesanan',
        'tujuan' => '#antrean-pengambilan',
        'utama' => true,
    ],
    [
        'judul' => 'Menunggu pengembalian',
        'jumlah' => $menungguPengembalian,
        'satuan' => 'pesanan',
        'tujuan' => '#antrean-pengembalian',
        'utama' => false,
    ],
    [
        'judul' => 'Terlambat kembali',
        'jumlah' => $terlambatKembali,
        'satuan' => 'pesanan',
        'tujuan' => '#antrean-pengembalian',
        'utama' => false,
    ],
    [
        'judul' => 'Menunggu pemeriksaan',
        'jumlah' => $unitMenungguPemeriksaan,
        'satuan' => 'unit',
        'tujuan' => '#ringkasan-pemeriksaan',
        'utama' => false,
    ],
    [
        'judul' => 'Pengajuan pembatalan',
        'jumlah' => $pengajuanPembatalan,
        'satuan' => 'pengajuan',
        'tujuan' => '#ringkasan-pembatalan',
        'utama' => false,
    ],
];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dashboard Staf | CAMPORA</title>

    <style>
        body.campora-staff-layout {
            background: #f5efe9;
            color: #172636;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .sd-main,
        .sd-main * {
            box-sizing: border-box;
        }

        .sd-main {
            width: 100%;
            max-width: 1600px;
            margin: 0 auto;
            padding: clamp(24px, 4vw, 64px);
        }

        .sd-main section {
            scroll-margin-top: 85px;
        }

        .sd-header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 20px;
            margin-bottom: 26px;
        }

        .sd-header h1 {
            margin: 0;
            font-size: clamp(32px, 4vw, 48px);
            line-height: 1.15;
        }

        .sd-subtitle {
            margin: 12px 0 0;
            color: #66564c;
            line-height: 1.6;
        }

        .sd-date {
            padding: 10px 16px;
            border: 1px solid #e8cdbb;
            border-radius: 999px;
            background: #fffaf5;
            font-size: .9rem;
            white-space: nowrap;
        }

        .sd-notice {
            margin-bottom: 24px;
            padding: 16px 20px;
            border-radius: 14px;
            background: #faecd8;
            color: #795626;
            line-height: 1.6;
        }

        .sd-notice.open {
            background: #e2efe7;
            color: #245744;
        }

        .sd-notice.error {
            background: #fbe2e6;
            color: #8c243a;
        }

        .sd-cards {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: 16px;
            margin-bottom: 26px;
        }

        .sd-card {
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            min-height: 170px;
            padding: 21px;
            border: 1px solid #e8cdbb;
            border-radius: 20px;
            background: #fffaf5;
            color: inherit;
            text-decoration: none;
            box-shadow: 0 8px 20px rgb(23 38 54 / 4%);
        }

        .sd-card:hover {
            border-color: #d69bb4;
        }

        .sd-card.utama {
            background: linear-gradient(125deg, #282437, #71344f);
            color: #fffaf5;
        }

        .sd-card h2 {
            margin: 0;
            font-size: .98rem;
            line-height: 1.5;
        }

        .sd-card-value {
            margin-top: 22px;
            line-height: 1.2;
        }

        .sd-card-value strong {
            font-size: 36px;
        }

        .sd-card-value span {
            display: inline-block;
            margin-left: 5px;
            font-size: .9rem;
        }

        .sd-panel {
            margin-bottom: 24px;
            overflow: hidden;
            border: 1px solid #e8cdbb;
            border-radius: 20px;
            background: #fffaf5;
        }

        .sd-panel-head {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 16px;
            padding: 24px;
        }

        .sd-panel-head h2 {
            margin: 0;
            font-size: 1.45rem;
        }

        .sd-help {
            margin: 8px 0 0;
            color: #756458;
            font-size: .88rem;
            line-height: 1.65;
        }

        .sd-btn,
        .sd-detail summary {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 38px;
            padding: 8px 14px;
            border: 1px solid #ddbdcc;
            border-radius: 999px;
            background: #f3e4da;
            color: #81264f;
            font: inherit;
            font-size: .86rem;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
        }

        .sd-btn.utama {
            background: #ff84aa;
            border-color: #ff84aa;
            color: #172636;
        }

        .sd-main :focus-visible {
            outline: 2px solid #90315f;
            outline-offset: 3px;
        }

        .sd-scroll {
            overflow-x: auto;
        }

        .sd-table {
            width: 100%;
            min-width: 900px;
            border-collapse: collapse;
            text-align: left;
        }

        .sd-table th,
        .sd-table td {
            padding: 15px 18px;
            vertical-align: top;
            line-height: 1.5;
        }

        .sd-table th {
            background: #f2e6da;
            font-size: .9rem;
            white-space: nowrap;
        }

        .sd-table td {
            border-top: 1px solid #ead9cf;
        }

        .sd-code {
            white-space: nowrap;
        }

        .sd-muted {
            display: block;
            margin-top: 5px;
            color: #756458;
            font-size: .82rem;
            line-height: 1.5;
        }

        .sd-badge {
            display: inline-block;
            padding: 5px 10px;
            border-radius: 999px;
            background: #e2efe7;
            color: #245744;
            font-size: .8rem;
            font-weight: 700;
        }

        .sd-badge.warning {
            background: #faecd8;
            color: #795626;
        }

        .sd-badge.danger {
            background: #fbe2e6;
            color: #a42449;
        }

        .sd-detail {
            min-width: 100px;
        }

        .sd-detail summary {
            list-style: none;
        }

        .sd-detail summary::-webkit-details-marker {
            display: none;
        }

        .sd-detail[open] summary {
            margin-bottom: 12px;
            background: #f8dce8;
        }

        .sd-detail-body {
            min-width: 230px;
            padding: 14px;
            border: 1px solid #ead9cf;
            border-radius: 12px;
            background: #fcf5ee;
            font-size: .86rem;
        }

        .sd-detail-body p {
            margin: 0 0 10px;
        }

        .sd-detail-body ul {
            margin: 0;
            padding-left: 18px;
        }

        .sd-detail-body .sd-btn {
            margin-top: 14px;
        }

        .sd-empty {
            margin: 0;
            padding: 28px 24px;
            text-align: center;
            color: #756458;
            line-height: 1.7;
        }

        .sd-panel-foot {
            margin: 0;
            padding: 15px 24px;
            border-top: 1px solid #ead9cf;
            color: #756458;
            font-size: .85rem;
        }

        .sd-bottom-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 24px;
        }

        .sd-mini {
            padding: 24px;
        }

        .sd-mini h2 {
            margin: 0;
            font-size: 1.3rem;
        }

        .sd-mini-value {
            margin: 18px 0 10px;
            font-size: 1.1rem;
        }

        .sd-mini-value strong {
            font-size: 30px;
        }

        .sd-mini .sd-btn {
            margin-top: 16px;
        }

        @media (max-width: 1250px) {
            .sd-cards {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
        }

        @media (max-width: 950px) {
            .sd-cards {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .sd-bottom-grid {
                grid-template-columns: 1fr;
                gap: 0;
            }
        }

        @media (max-width: 760px) {
            .sd-main {
                padding: 24px 16px;
            }

            .sd-panel-head,
            .sd-mini {
                padding: 20px;
            }

            .sd-card {
                padding: 18px;
            }
        }

        @media (max-width: 440px) {
            .sd-cards {
                grid-template-columns: 1fr;
            }

            .sd-card {
                min-height: 140px;
            }
        }
    </style>
</head>

<body class="campora-staff-layout">
<?php require $root . '/includes/staff/sidebar.php'; ?>

<main class="sd-main">
    <header class="sd-header">
        <div>
            <h1>Dashboard staf</h1>
            <p class="sd-subtitle">
                Selamat datang, <?= sdEscape($petugas['nama']) ?>.
                <br>
                Ringkasan pekerjaan operasional CAMPORA.
            </p>
        </div>

        <span class="sd-date">
            <?= sdEscape($sekarang->format('d/m/Y · H:i')) ?> WIB
        </span>
    </header>

    <div class="sd-notice <?= $jamLayanan ? 'open' : '' ?>">
        <?php if ($jamLayanan): ?>
            <strong>Jam layanan sedang berlangsung.</strong>
            Penyerahan dan penerimaan alat dilayani pukul 06.00–23.00 WIB.
        <?php else: ?>
            <strong>Di luar jam layanan.</strong>
            Penyerahan dan penerimaan alat dilayani pukul 06.00–23.00 WIB.
            Ringkasan dan detail pesanan tetap dapat dilihat.
        <?php endif; ?>
    </div>

    <?php if ($gagalMemuat): ?>
        <div class="sd-notice error" role="alert">
            Data dashboard belum dapat dimuat. Silakan muat ulang halaman.
        </div>
    <?php else: ?>

        <section class="sd-cards" aria-label="Ringkasan pekerjaan staf">
            <?php foreach ($kartu as $item): ?>
                <a
                    class="sd-card <?= $item['utama'] ? 'utama' : '' ?>"
                    href="<?= sdEscape($item['tujuan']) ?>"
                >
                    <h2><?= sdEscape($item['judul']) ?></h2>
                    <div class="sd-card-value">
                        <strong>
                            <?= number_format($item['jumlah'], 0, ',', '.') ?>
                        </strong>
                        <span><?= sdEscape($item['satuan']) ?></span>
                    </div>
                </a>
            <?php endforeach; ?>
        </section>

        <section class="sd-panel" id="antrean-pengambilan">
            <header class="sd-panel-head">
                <div>
                    <h2>Antrean pengambilan</h2>
                    <p class="sd-help">
                        <?= count($antreanAmbil) ?> pesanan belum diambil
                        dan masih dalam masa sewa hari ini.
                        Termasuk pesanan yang tanggal mulainya sudah lewat.
                        <?php if ($pengambilanDitahan > 0): ?>
                            <br>
                            <?= $pengambilanDitahan ?> pesanan tertahan
                            karena pengajuan pembatalan.
                        <?php endif; ?>
                    </p>
                </div>

                <?php if ($menuTersedia['pengambilan']): ?>
                    <a class="sd-btn" href="penyewaan/pengambilan/index.php">
                        Lihat semua
                    </a>
                <?php endif; ?>
            </header>

            <?php if (!$antreanAmbil): ?>
                <p class="sd-empty">
                    Tidak ada pesanan yang menunggu pengambilan
                    dalam masa sewa hari ini.
                </p>
            <?php else: ?>
                <div class="sd-scroll">
                    <table class="sd-table">
                        <thead>
                            <tr>
                                <th scope="col">Kode pesanan</th>
                                <th scope="col">Penyewa</th>
                                <th scope="col">Mulai sewa</th>
                                <th scope="col">Batas pengembalian</th>
                                <th scope="col">Keterangan</th>
                                <th scope="col">Detail</th>
                            </tr>
                        </thead>

                        <tbody>
                        <?php foreach ($ambilTampil as $pesanan): ?>
                            <?php
                            $idPesanan = (int) $pesanan['id_reservasi'];
                            $ditahan = (int) $pesanan['pembatalan_pending'] === 1;
                            ?>
                            <tr>
                                <td class="sd-code">
                                    <strong>
                                        <?= sdEscape($pesanan['kode_booking']) ?>
                                    </strong>
                                    <span class="sd-muted">
                                        <?= (int) $pesanan['jumlah_unit'] ?> unit dialokasikan
                                    </span>
                                </td>

                                <td><?= sdEscape($pesanan['nama_kontak']) ?></td>

                                <td>
                                    <?= sdEscape(sdTanggal($pesanan['tanggal_mulai'])) ?>
                                    <span class="sd-muted">
                                        <?= $pesanan['tanggal_mulai'] === $hariIni
                                            ? 'Mulai hari ini'
                                            : 'Masih dalam masa sewa' ?>
                                    </span>
                                </td>

                                <td>
                                    <?= sdEscape(sdTanggal($pesanan['batas_kembali'], true)) ?>
                                </td>

                                <td>
                                    <?php if ($ditahan): ?>
                                        <span class="sd-badge warning">
                                            Pembatalan menunggu
                                        </span>
                                    <?php elseif (!$jamLayanan): ?>
                                        <span class="sd-badge warning">
                                            Di luar jam layanan
                                        </span>
                                    <?php else: ?>
                                        <span class="sd-badge">Menunggu pengambilan</span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <details class="sd-detail">
                                        <summary>Detail</summary>
                                        <div class="sd-detail-body">
                                            <p>
                                                <strong>Telepon</strong><br>
                                                <?= sdEscape($pesanan['telepon_kontak']) ?>
                                            </p>
                                            <p>
                                                <strong>Masa sewa</strong><br>
                                                <?= sdEscape(sdTanggal($pesanan['tanggal_mulai'])) ?>
                                                –
                                                <?= sdEscape(sdTanggal($pesanan['tanggal_akhir'])) ?>
                                            </p>

                                            <ul>
                                                <?php foreach ($rincianPesanan[$idPesanan] ?? [] as $item): ?>
                                                    <li>
                                                        <?= sdEscape($item['nama_item_saat_pesan']) ?>
                                                        × <?= (int) $item['jumlah'] ?>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ul>

                                            <?php if ($ditahan): ?>
                                                <p class="sd-help">
                                                    Alat belum boleh diserahkan
                                                    sebelum pengajuan diputuskan.
                                                </p>

                                                <?php if ($menuTersedia['pembatalan']): ?>
                                                    <a
                                                        class="sd-btn"
                                                        href="penyewaan/pembatalan/index.php"
                                                    >Buka pembatalan</a>
                                                <?php endif; ?>
                                            <?php elseif ($menuTersedia['pengambilan']): ?>
                                                <a
                                                    class="sd-btn utama"
                                                    href="penyewaan/pengambilan/index.php"
                                                >Buka pengambilan</a>
                                            <?php endif; ?>
                                        </div>
                                    </details>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <p class="sd-panel-foot">
                    Menampilkan <?= count($ambilTampil) ?>
                    dari <?= count($antreanAmbil) ?> pesanan.
                    Penyerahan tetap memerlukan pemeriksaan unit.
                </p>
            <?php endif; ?>
        </section>

        <section class="sd-panel" id="antrean-pengembalian">
            <header class="sd-panel-head">
                <div>
                    <h2>Antrean pengembalian</h2>
                    <p class="sd-help">
                        Pesanan yang masih memiliki unit belum kembali.
                        Batas pengembalian paling awal ditampilkan dahulu.
                    </p>
                </div>

                <?php if ($menuTersedia['pengembalian']): ?>
                    <a class="sd-btn" href="penyewaan/pengembalian/index.php">
                        Lihat semua
                    </a>
                <?php endif; ?>
            </header>

            <?php if (!$antreanKembali): ?>
                <p class="sd-empty">
                    Belum ada pesanan yang menunggu pengembalian alat.
                </p>
            <?php else: ?>
                <div class="sd-scroll">
                    <table class="sd-table">
                        <thead>
                            <tr>
                                <th scope="col">Kode pesanan</th>
                                <th scope="col">Penyewa</th>
                                <th scope="col">Batas pengembalian</th>
                                <th scope="col">Progres unit</th>
                                <th scope="col">Status</th>
                                <th scope="col">Detail</th>
                            </tr>
                        </thead>

                        <tbody>
                        <?php foreach ($kembaliTampil as $pesanan): ?>
                            <?php $idPesanan = (int) $pesanan['id_reservasi']; ?>
                            <tr>
                                <td class="sd-code">
                                    <strong>
                                        <?= sdEscape($pesanan['kode_booking']) ?>
                                    </strong>
                                </td>

                                <td><?= sdEscape($pesanan['nama_kontak']) ?></td>

                                <td>
                                    <?= sdEscape(sdTanggal($pesanan['batas_kembali'], true)) ?>
                                </td>

                                <td>
                                    <?= (int) $pesanan['jumlah_diterima'] ?>
                                    dari <?= (int) $pesanan['jumlah_unit'] ?> unit diterima

                                    <span class="sd-muted">
                                        <?= (int) $pesanan['jumlah_belum'] ?> belum kembali
                                    </span>

                                    <?php if ((int) $pesanan['jumlah_hilang'] > 0): ?>
                                        <span class="sd-muted">
                                            <?= (int) $pesanan['jumlah_hilang'] ?>
                                            dikonfirmasi hilang
                                        </span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <span class="sd-badge <?= $pesanan['terlambat'] ? 'danger' : '' ?>">
                                        <?= $pesanan['terlambat']
                                            ? 'Terlambat'
                                            : 'Belum melewati batas' ?>
                                    </span>
                                </td>

                                <td>
                                    <details class="sd-detail">
                                        <summary>Detail</summary>
                                        <div class="sd-detail-body">
                                            <p>
                                                <strong>Telepon</strong><br>
                                                <?= sdEscape($pesanan['telepon_kontak']) ?>
                                            </p>

                                            <p>
                                                <strong>Diambil pada</strong><br>
                                                <?= sdEscape(sdTanggal($pesanan['diambil_pada'], true)) ?>
                                            </p>

                                            <ul>
                                                <?php foreach ($rincianPesanan[$idPesanan] ?? [] as $item): ?>
                                                    <li>
                                                        <?= sdEscape($item['nama_item_saat_pesan']) ?>
                                                        × <?= (int) $item['jumlah'] ?>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ul>

                                            <?php if ($menuTersedia['pengembalian']): ?>
                                                <a
                                                    class="sd-btn utama"
                                                    href="penyewaan/pengembalian/index.php"
                                                >Buka pengembalian</a>
                                            <?php endif; ?>
                                        </div>
                                    </details>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <p class="sd-panel-foot">
                    Menampilkan <?= count($kembaliTampil) ?>
                    dari <?= count($antreanKembali) ?> pesanan.
                    Pengembalian sebagian tetap tercatat dalam antrean.
                </p>
            <?php endif; ?>
        </section>

        <div class="sd-bottom-grid">
            <section class="sd-panel sd-mini" id="ringkasan-pemeriksaan">
                <h2>Pemeriksaan alat</h2>

                <p class="sd-mini-value">
                    <strong><?= $unitMenungguPemeriksaan ?></strong>
                    unit menunggu pemeriksaan
                </p>

                <p class="sd-help">
                    Dari <?= $pesananMenungguPemeriksaan ?> pesanan.
                    Unit sudah diterima, tetapi hasil pemeriksaannya belum dicatat.
                </p>

                <?php if ($menuTersedia['pemeriksaan']): ?>
                    <a class="sd-btn" href="penyewaan/pemeriksaan/index.php">
                        Buka pemeriksaan
                    </a>
                <?php endif; ?>
            </section>

            <section class="sd-panel sd-mini" id="ringkasan-pembatalan">
                <h2>Pembatalan & refund</h2>

                <p class="sd-mini-value">
                    <strong><?= $pengajuanPembatalan ?></strong>
                    pengajuan menunggu keputusan
                </p>

                <p class="sd-help">
                    Periksa pengajuan sebelum memutuskan.
                    Selama menunggu keputusan, pengambilan alat ditahan.
                </p>

                <?php if ($menuTersedia['pembatalan']): ?>
                    <a class="sd-btn" href="penyewaan/pembatalan/index.php">
                        Buka pembatalan
                    </a>
                <?php endif; ?>
            </section>
        </div>

        <p class="sd-help">
            Data dibaca pada <?= sdEscape($sekarang->format('d/m/Y H:i:s')) ?> WIB.
            Muat ulang halaman untuk melihat perubahan terbaru.
        </p>

    <?php endif; ?>
</main>

<?php require $root . '/includes/staff/footer.php'; ?>
</body>
</html>