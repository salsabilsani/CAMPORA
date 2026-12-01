<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);

require_once $root . '/includes/akses.php';

date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/*
 * Pengalihan login menggunakan path absolut karena halaman
 * berada di dalam folder bertingkat.
 */
$idLogin = (int) ($_SESSION['pengguna']['id_pengguna'] ?? 0);

$stmt = $koneksi->prepare(
    'SELECT id_pengguna
     FROM pengguna
     WHERE id_pengguna = ? AND aktif = 1'
);
$stmt->bind_param('i', $idLogin);
$stmt->execute();

$akunAktif = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$akunAktif) {
    unset($_SESSION['pengguna'], $_SESSION['auth_token']);
    session_regenerate_id(true);

    header('Location: /campora/auth/login.php', true, 303);
    exit;
}

$petugas = wajibRole($koneksi, ['staff']);

if (
    !isset($_SESSION['csrf_pengambilan'])
    || !is_string($_SESSION['csrf_pengambilan'])
    || $_SESSION['csrf_pengambilan'] === ''
) {
    $_SESSION['csrf_pengambilan'] = bin2hex(random_bytes(32));
}

function spEscape($nilai): string
{
    return htmlspecialchars(
        (string) $nilai,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function spTanggal(?string $nilai, bool $jam = false): string
{
    if ($nilai === null || $nilai === '') {
        return '—';
    }

    return (new DateTimeImmutable($nilai))->format(
        $jam ? 'd/m/Y H:i \W\I\B' : 'd/m/Y'
    );
}

function spRupiah($nilai): string
{
    return 'Rp' . number_format((float) $nilai, 0, ',', '.');
}

$sekarang = new DateTimeImmutable('now');
$hariIni = $sekarang->format('Y-m-d');
$jamSekarang = $sekarang->format('H:i:s');

$dalamJamLayanan =
    $jamSekarang >= '06:00:00'
    && $jamSekarang <= '23:00:00';

$daftarPesanan = [];
$itemPerReservasi = [];
$unitPerReservasi = [];

$gagalMemuat = false;
$transaksiAktif = false;

try {
    $koneksi->query(
        'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'
    );

    $koneksi->begin_transaction(
        MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT
    );

    $transaksiAktif = true;

    $sqlPesanan = "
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
            r.diputuskan_pada,
            pemutus.nama AS nama_pemutus,
            p.id_pembayaran,
            p.status_pembayaran,
            EXISTS (
                SELECT 1
                FROM refund AS f
                WHERE f.id_pembayaran = p.id_pembayaran
            ) AS memiliki_refund,
            EXISTS (
                SELECT 1
                FROM pengajuan_pembatalan AS pp
                WHERE pp.id_reservasi = r.id_reservasi
                  AND pp.status_pengajuan = 'pending'
            ) AS pembatalan_pending,
            EXISTS (
                SELECT 1
                FROM pengajuan_pembatalan AS pp
                WHERE pp.id_reservasi = r.id_reservasi
                  AND pp.status_pengajuan = 'approved'
            ) AS pembatalan_diterima
        FROM reservasi AS r
        LEFT JOIN pengguna AS pemutus
            ON pemutus.id_pengguna = r.diputuskan_oleh
        LEFT JOIN pembayaran AS p
            ON p.id_reservasi = r.id_reservasi
        WHERE r.status_reservasi = 'confirmed'
          AND r.diambil_pada IS NULL
        ORDER BY r.tanggal_mulai ASC, r.id_reservasi ASC
    ";

    $daftarPesanan = $koneksi
        ->query($sqlPesanan)
        ->fetch_all(MYSQLI_ASSOC);

    $sqlItem = "
        SELECT
            dr.id_detail,
            dr.id_reservasi,
            dr.id_paket,
            dr.nama_item_saat_pesan,
            dr.jumlah
        FROM detail_reservasi AS dr
        INNER JOIN reservasi AS r
            ON r.id_reservasi = dr.id_reservasi
        WHERE r.status_reservasi = 'confirmed'
          AND r.diambil_pada IS NULL
        ORDER BY dr.id_reservasi, dr.id_detail
    ";

    $hasilItem = $koneksi->query($sqlItem);

    while ($item = $hasilItem->fetch_assoc()) {
        $idReservasi = (int) $item['id_reservasi'];
        $itemPerReservasi[$idReservasi][] = $item;
    }

    $hasilItem->free();

    $sqlUnit = "
        SELECT
            au.id_reservasi,
            au.id_detail,
            au.id_unit,
            u.kode_unit,
            u.status_fisik,
            u.dinonaktifkan_pada,
            a.nama_alat
        FROM alokasi_unit AS au
        INNER JOIN reservasi AS r
            ON r.id_reservasi = au.id_reservasi
        INNER JOIN unit_alat AS u
            ON u.id_unit = au.id_unit
        INNER JOIN alat AS a
            ON a.id_alat = u.id_alat
        WHERE r.status_reservasi = 'confirmed'
          AND r.diambil_pada IS NULL
          AND au.dilepas_pada IS NULL
        ORDER BY au.id_reservasi, au.id_detail, u.kode_unit
    ";

    $hasilUnit = $koneksi->query($sqlUnit);

    while ($unit = $hasilUnit->fetch_assoc()) {
        $idReservasi = (int) $unit['id_reservasi'];
        $unitPerReservasi[$idReservasi][] = $unit;
    }

    $hasilUnit->free();

    $koneksi->commit();
    $transaksiAktif = false;
} catch (mysqli_sql_exception $e) {
    if ($transaksiAktif) {
        try {
            $koneksi->rollback();
        } catch (mysqli_sql_exception $rollbackError) {
            error_log(
                'CAMPORA - rollback pengambilan staf: '
                . $rollbackError->getMessage()
            );
        }
    }

    error_log(
        'CAMPORA - daftar pengambilan staf: ' . $e->getMessage()
    );

    http_response_code(500);

    $gagalMemuat = true;
    $daftarPesanan = [];
    $itemPerReservasi = [];
    $unitPerReservasi = [];
}

$labelJadwal = [
    'hari_ini' => 'Mulai hari ini',
    'masa_sewa' => 'Masih dalam masa sewa',
    'mendatang' => 'Mendatang',
    'berakhir' => 'Masa sewa berakhir',
];

$labelFisik = [
    'layak' => 'Layak',
    'disewa' => 'Sedang disewa',
    'menunggu_pemeriksaan' => 'Menunggu pemeriksaan',
    'rusak' => 'Rusak',
    'hilang' => 'Hilang',
];

/*
 * Alasan pada halaman membantu staf memahami kondisi pesanan.
 * Proses penyerahan tetap memeriksa ulang seluruh syarat di server.
 */
foreach ($daftarPesanan as &$pesanan) {
    $idReservasi = (int) $pesanan['id_reservasi'];

    $daftarUnit = $unitPerReservasi[$idReservasi] ?? [];
    $daftarItem = $itemPerReservasi[$idReservasi] ?? [];

    if ($hariIni > $pesanan['tanggal_akhir']) {
        $jadwal = 'berakhir';
    } elseif ($hariIni < $pesanan['tanggal_mulai']) {
        $jadwal = 'mendatang';
    } elseif ($hariIni === $pesanan['tanggal_mulai']) {
        $jadwal = 'hari_ini';
    } else {
        $jadwal = 'masa_sewa';
    }

    $alasan = [];

    if ((int) $pesanan['pembatalan_pending'] === 1) {
        $alasan[] =
            'Pengajuan pembatalan masih menunggu keputusan. '
            . 'Proses melalui menu Pembatalan & refund terlebih dahulu.';
    }

    if ((int) $pesanan['pembatalan_diterima'] === 1) {
        $alasan[] =
            'Pesanan memiliki pembatalan yang sudah diterima. '
            . 'Minta admin memeriksa status pesanan.';
    }

    if (
        $pesanan['id_pembayaran'] === null
        || $pesanan['status_pembayaran'] !== 'berhasil'
    ) {
        $alasan[] = 'Pembayaran berhasil belum tercatat.';
    }

    if ((int) $pesanan['memiliki_refund'] === 1) {
        $alasan[] =
            'Pembayaran sudah memiliki catatan refund. '
            . 'Alat tidak dapat diserahkan.';
    }

    if ($jadwal === 'mendatang') {
        $alasan[] =
            'Pengambilan dibuka pada '
            . spTanggal($pesanan['tanggal_mulai'])
            . ' pukul 06.00 WIB.';
    } elseif ($jadwal === 'berakhir') {
        $alasan[] =
            'Masa sewa pesanan sudah berakhir. '
            . 'Penyerahan alat tidak dapat diproses.';
    } elseif (
        $sekarang >= new DateTimeImmutable($pesanan['batas_kembali'])
    ) {
        $alasan[] = 'Batas pengembalian pesanan sudah terlewati.';
    }

    if (!$dalamJamLayanan) {
        $alasan[] = 'Penyerahan alat dilayani pukul 06.00–23.00 WIB.';
    }

    if ($daftarItem === []) {
        $alasan[] = 'Rincian item pesanan belum tersedia.';
    }

    if ($daftarUnit === []) {
        $alasan[] = 'Belum ada unit aktif yang dialokasikan.';
    }

    $detailTerisi = [];

    foreach ($daftarUnit as $unit) {
        $detailTerisi[(int) $unit['id_detail']] = true;

        if (
            $unit['status_fisik'] !== 'layak'
            || $unit['dinonaktifkan_pada'] !== null
        ) {
            $alasan[] =
                'Unit ' . $unit['kode_unit']
                . ' belum layak diserahkan atau sedang dinonaktifkan.';
        }
    }

    foreach ($daftarItem as $item) {
        if (!isset($detailTerisi[(int) $item['id_detail']])) {
            $alasan[] =
                'Item ' . $item['nama_item_saat_pesan']
                . ' belum memiliki alokasi unit aktif.';
        }
    }

    $pesanan['jadwal'] = $jadwal;
    $pesanan['alasan'] = array_values(array_unique($alasan));
    $pesanan['boleh_diserahkan'] = $alasan === [];
}
unset($pesanan);

$jumlahPesanan = count($daftarPesanan);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Pengambilan Alat Staf | CAMPORA</title>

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

        body.sp-modal-open {
            overflow: hidden;
        }

        .sp-main {
            width: 100%;
            min-width: 0;
            max-width: 1600px;
            margin: 0 auto;
            padding: clamp(28px, 4.5vw, 64px)
                     clamp(16px, 4vw, 60px) 40px;
        }

        .sp-main h1 {
            margin: 0;
            font-size: clamp(30px, 3.2vw, 48px);
            line-height: 1.2;
        }

        .sp-summary {
            margin: 12px 0 26px;
            color: #66564c;
            line-height: 1.6;
        }

        .sp-panel {
            overflow: hidden;
            border: 1px solid #e8cdbb;
            border-radius: 22px;
            background: #fffaf5;
        }

        .sp-filters {
            display: grid;
            grid-template-columns: minmax(0, 2fr) minmax(200px, 1fr);
            gap: 18px;
            padding: 24px;
        }

        .sp-filters label {
            display: block;
            margin-bottom: 8px;
            font-weight: 700;
        }

        .sp-filters input,
        .sp-filters select {
            width: 100%;
            min-height: 46px;
            padding: 11px 14px;
            border: 1px solid #ceab97;
            border-radius: 13px;
            background: #fffdf9;
            color: inherit;
            font: inherit;
        }

        .sp-main :focus-visible,
        .sp-dialog :focus-visible {
            outline: 3px solid #90315f;
            outline-offset: 3px;
        }

        .sp-scroll {
            overflow-x: auto;
        }

        .sp-table {
            width: 100%;
            min-width: 1000px;
            border-collapse: collapse;
            text-align: left;
        }

        .sp-table > thead > tr > th,
        .sp-table > tbody > tr > td {
            padding: 18px 16px;
            vertical-align: middle;
        }

        .sp-table > thead > tr > th {
            background: #f2e6da;
            font-size: .92rem;
            white-space: nowrap;
        }

        .sp-table > tbody > tr > td {
            border-top: 1px solid #ead9cf;
        }

        .sp-code {
            white-space: nowrap;
        }

        .sp-small {
            display: block;
            margin-top: 5px;
            color: #66564c;
            font-size: .85rem;
            line-height: 1.5;
        }

        .sp-badge {
            display: inline-block;
            margin-top: 7px;
            padding: 5px 10px;
            border-radius: 999px;
            background: #ece5de;
            color: #594940;
            font-size: .8rem;
            font-weight: 700;
            white-space: nowrap;
        }

        .sp-badge.hari_ini,
        .sp-badge.masa_sewa {
            background: #e1efe7;
            color: #205841;
        }

        .sp-badge.mendatang {
            background: #e0edf8;
            color: #264f73;
        }

        .sp-badge.berakhir {
            background: #f9e0e5;
            color: #982340;
        }

        .sp-actions {
            display: flex;
            gap: 8px;
            align-items: center;
        }

        .sp-button {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            padding: 10px 15px;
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

        .sp-button:hover {
            background: #f8dce8;
        }

        .sp-button-primary {
            border-color: #ff8db4;
            background: #ff8db4;
            color: #172636;
        }

        .sp-button-primary:hover {
            border-color: #ff71a3;
            background: #ff71a3;
        }

        .sp-button:disabled {
            opacity: .55;
            cursor: not-allowed;
        }

        .sp-detail {
            background: #fcf5ee;
        }

        .sp-detail > td {
            padding: 24px !important;
        }

        .sp-detail h2 {
            margin: 0 0 18px;
            font-size: 1.15rem;
        }

        .sp-detail h3 {
            margin: 0 0 12px;
            font-size: 1rem;
        }

        .sp-detail-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 20px;
            margin-bottom: 22px;
        }

        .sp-detail dl {
            margin: 0;
        }

        .sp-detail dt {
            margin-top: 10px;
            color: #66564c;
            font-size: .85rem;
        }

        .sp-detail dd {
            margin: 4px 0 0;
            overflow-wrap: anywhere;
            line-height: 1.5;
        }

        .sp-items {
            margin: 0;
            padding-left: 20px;
            line-height: 1.7;
        }

        .sp-items > li + li {
            margin-top: 12px;
        }

        .sp-items ul {
            margin-top: 5px;
            padding-left: 20px;
        }

        .sp-notice {
            margin: 0 0 20px;
            padding: 16px 18px;
            border-radius: 14px;
            background: #faead1;
            color: #73480b;
            line-height: 1.6;
        }

        .sp-error {
            background: #f9e0e5;
            color: #982340;
        }

        .sp-empty {
            padding: 32px 20px !important;
            color: #66564c;
            text-align: center;
            line-height: 1.6;
        }

        .sp-main [hidden] {
            display: none !important;
        }

        .sp-dialog {
            width: min(640px, calc(100% - 28px));
            max-height: calc(100dvh - 40px);
            padding: 28px;
            overflow-y: auto;
            border: 1px solid #e8cdbb;
            border-radius: 22px;
            background: #fffaf5;
            color: #172636;
            box-shadow: 0 24px 70px rgb(23 38 54 / 20%);
        }

        .sp-dialog::backdrop {
            background: rgb(15 25 35 / 48%);
        }

        .sp-dialog h2 {
            margin: 0 0 16px;
            font-size: 1.6rem;
        }

        .sp-dialog p {
            line-height: 1.6;
            overflow-wrap: anywhere;
        }

        .sp-checklist {
            min-width: 0;
            margin: 24px 0 18px;
            padding: 12px 16px;
            border: 1px solid #e8cdbb;
            border-radius: 15px;
        }

        .sp-checklist legend {
            padding: 0 6px;
            font-weight: 700;
        }

        .sp-check {
            display: flex;
            gap: 12px;
            align-items: flex-start;
            padding: 12px 0;
            line-height: 1.5;
            cursor: pointer;
        }

        .sp-check + .sp-check {
            border-top: 1px solid #ead9cf;
        }

        .sp-check input {
            flex: 0 0 auto;
            width: 18px;
            height: 18px;
            margin: 3px 0 0;
            accent-color: #90315f;
        }

        .sp-dialog-help {
            color: #66564c;
            font-size: .9rem;
        }

        .sp-dialog .sp-notice ul {
            margin: 8px 0 0;
            padding-left: 20px;
        }

        .sp-dialog-actions {
            display: flex;
            flex-wrap: wrap;
            justify-content: flex-end;
            gap: 10px;
            margin-top: 24px;
        }

        @media (max-width: 760px) {
            .sp-main {
                padding: 26px 14px 30px;
            }

            .sp-filters {
                grid-template-columns: 1fr;
                padding: 18px;
            }

            .sp-detail-grid {
                grid-template-columns: 1fr;
            }

            .sp-dialog {
                padding: 22px;
            }
        }
    </style>
</head>

<body class="campora-staff-layout">
<?php require $root . '/includes/staff/sidebar.php'; ?>

<main class="sp-main">
    <h1>Pengambilan alat</h1>

    <?php if ($gagalMemuat): ?>
        <p class="sp-notice sp-error" role="alert">
            Data pengambilan belum dapat dimuat.
            Silakan muat ulang halaman.
        </p>
    <?php else: ?>
        <p class="sp-summary" id="sp-summary" aria-live="polite">
            <?= $jumlahPesanan ?> pesanan disetujui dan belum diambil
        </p>

        <?php if (!$dalamJamLayanan): ?>
            <p class="sp-notice">
                <strong>Di luar jam layanan.</strong>
                Penyerahan alat dilayani pukul 06.00–23.00 WIB.
                Detail pesanan tetap dapat dilihat.
            </p>
        <?php endif; ?>

        <section class="sp-panel" aria-label="Daftar pengambilan alat">
            <div class="sp-filters">
                <div>
                    <label for="sp-search">Cari pengambilan</label>
                    <input
                        type="search"
                        id="sp-search"
                        placeholder="Kode pesanan atau nama penyewa"
                        aria-controls="sp-table"
                    >
                </div>

                <div>
                    <label for="sp-schedule">Jadwal pengambilan</label>
                    <select id="sp-schedule" aria-controls="sp-table">
                        <option value="">Semua jadwal</option>
                        <option value="hari_ini">Mulai hari ini</option>
                        <option value="masa_sewa">
                            Masih dalam masa sewa
                        </option>
                        <option value="mendatang">Mendatang</option>
                        <option value="berakhir">
                            Masa sewa berakhir
                        </option>
                    </select>
                </div>
            </div>

            <div class="sp-scroll">
                <table class="sp-table" id="sp-table">
                    <thead>
                    <tr>
                        <th scope="col">Kode pesanan</th>
                        <th scope="col">Nama penyewa</th>
                        <th scope="col">Mulai sewa</th>
                        <th scope="col">Batas pengembalian</th>
                        <th scope="col">Unit fisik</th>
                        <th scope="col">Aksi</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php foreach ($daftarPesanan as $pesanan): ?>
                        <?php
                        $id = (int) $pesanan['id_reservasi'];
                        $daftarItem = $itemPerReservasi[$id] ?? [];
                        $daftarUnit = $unitPerReservasi[$id] ?? [];
                        $jadwal = $pesanan['jadwal'];
                        ?>

                        <tr
                            data-pesanan
                            data-pencarian="<?= spEscape(
                                $pesanan['kode_booking']
                                . ' '
                                . $pesanan['nama_kontak']
                            ) ?>"
                            data-jadwal="<?= spEscape($jadwal) ?>"
                        >
                            <td>
                                <strong class="sp-code">
                                    <?= spEscape($pesanan['kode_booking']) ?>
                                </strong>
                            </td>

                            <td>
                                <?= spEscape($pesanan['nama_kontak']) ?>

                                <?php if (
                                    (int) $pesanan['pembatalan_pending'] === 1
                                ): ?>
                                    <span class="sp-small">
                                        Pembatalan menunggu keputusan
                                    </span>
                                <?php endif; ?>
                            </td>

                            <td>
                                <?= spEscape(spTanggal(
                                    $pesanan['tanggal_mulai']
                                )) ?>

                                <br>

                                <span class="sp-badge <?= spEscape($jadwal) ?>">
                                    <?= spEscape($labelJadwal[$jadwal]) ?>
                                </span>
                            </td>

                            <td>
                                <?= spEscape(spTanggal(
                                    $pesanan['batas_kembali'],
                                    true
                                )) ?>
                            </td>

                            <td><?= count($daftarUnit) ?></td>

                            <td>
                                <div class="sp-actions">
                                    <button
                                        type="button"
                                        class="sp-button"
                                        data-detail
                                        aria-expanded="false"
                                        aria-controls="sp-detail-<?= $id ?>"
                                    >Detail</button>

                                    <button
                                        type="button"
                                        class="sp-button <?= $pesanan['boleh_diserahkan']
                                            ? 'sp-button-primary'
                                            : '' ?>"
                                        data-open-dialog="sp-dialog-<?= $id ?>"
                                        aria-haspopup="dialog"
                                        aria-controls="sp-dialog-<?= $id ?>"
                                    ><?= $pesanan['boleh_diserahkan']
                                        ? 'Serahkan alat'
                                        : 'Lihat kendala' ?></button>
                                </div>
                            </td>
                        </tr>

                        <tr
                            class="sp-detail"
                            id="sp-detail-<?= $id ?>"
                            hidden
                        >
                            <td colspan="6">
                                <h2>
                                    Rincian
                                    <?= spEscape($pesanan['kode_booking']) ?>
                                </h2>

                                <div class="sp-detail-grid">
                                    <section>
                                        <h3>Kontak penyewa</h3>

                                        <dl>
                                            <dt>Nama penyewa</dt>
                                            <dd><?= spEscape(
                                                $pesanan['nama_kontak']
                                            ) ?></dd>

                                            <dt>Email</dt>
                                            <dd><?= spEscape(
                                                $pesanan['email_kontak']
                                            ) ?></dd>

                                            <dt>Nomor telepon</dt>
                                            <dd><?= spEscape(
                                                $pesanan['telepon_kontak']
                                            ) ?></dd>
                                        </dl>
                                    </section>

                                    <section>
                                        <h3>Jadwal dan persetujuan</h3>

                                        <dl>
                                            <dt>Masa sewa</dt>
                                            <dd>
                                                <?= spEscape(spTanggal(
                                                    $pesanan['tanggal_mulai']
                                                )) ?>
                                                –
                                                <?= spEscape(spTanggal(
                                                    $pesanan['tanggal_akhir']
                                                )) ?>
                                            </dd>

                                            <dt>Batas pengembalian</dt>
                                            <dd><?= spEscape(spTanggal(
                                                $pesanan['batas_kembali'],
                                                true
                                            )) ?></dd>

                                            <dt>Total sewa</dt>
                                            <dd><?= spEscape(spRupiah(
                                                $pesanan['total_sewa']
                                            )) ?></dd>

                                            <dt>Disetujui oleh</dt>
                                            <dd><?= spEscape(
                                                $pesanan['nama_pemutus']
                                                ?? 'Nama petugas tidak tersedia'
                                            ) ?></dd>

                                            <dt>Waktu persetujuan</dt>
                                            <dd><?= spEscape(spTanggal(
                                                $pesanan['diputuskan_pada'],
                                                true
                                            )) ?></dd>
                                        </dl>
                                    </section>
                                </div>

                                <h3>Alat, paket, dan alokasi unit</h3>

                                <?php if (!$daftarItem): ?>
                                    <p>Rincian item belum tersedia.</p>
                                <?php else: ?>
                                    <ul class="sp-items">
                                        <?php foreach ($daftarItem as $item): ?>
                                            <?php
                                            $unitItem = array_filter(
                                                $daftarUnit,
                                                static function (array $unit) use ($item): bool {
                                                    return (int) $unit['id_detail']
                                                        === (int) $item['id_detail'];
                                                }
                                            );
                                            ?>

                                            <li>
                                                <strong><?= spEscape(
                                                    $item['nama_item_saat_pesan']
                                                ) ?></strong>
                                                × <?= (int) $item['jumlah'] ?>

                                                <span class="sp-small">
                                                    <?= $item['id_paket'] !== null
                                                        ? 'Paket'
                                                        : 'Alat' ?>
                                                </span>

                                                <?php if (!$unitItem): ?>
                                                    <span class="sp-small">
                                                        Belum ada alokasi unit aktif.
                                                    </span>
                                                <?php else: ?>
                                                    <ul>
                                                        <?php foreach ($unitItem as $unit): ?>
                                                            <li>
                                                                <?= spEscape($unit['kode_unit']) ?>
                                                                ·
                                                                <?= spEscape($unit['nama_alat']) ?>

                                                                <span class="sp-small">
                                                                    Kondisi:
                                                                    <?= spEscape(
                                                                        $labelFisik[
                                                                            $unit['status_fisik']
                                                                        ] ?? $unit['status_fisik']
                                                                    ) ?>

                                                                    <?php if (
                                                                        $unit['dinonaktifkan_pada'] !== null
                                                                    ): ?>
                                                                        · Dinonaktifkan
                                                                    <?php endif; ?>
                                                                </span>
                                                            </li>
                                                        <?php endforeach; ?>
                                                    </ul>
                                                <?php endif; ?>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if ($jumlahPesanan === 0): ?>
                        <tr>
                            <td colspan="6" class="sp-empty">
                                Belum ada pesanan disetujui
                                yang menunggu pengambilan.
                            </td>
                        </tr>
                    <?php else: ?>
                        <tr id="sp-empty-search" hidden>
                            <td colspan="6" class="sp-empty">
                                Tidak ada pesanan yang sesuai
                                dengan pencarian dan jadwal yang dipilih.
                            </td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <?php foreach ($daftarPesanan as $pesanan): ?>
            <?php
            $id = (int) $pesanan['id_reservasi'];
            $daftarUnit = $unitPerReservasi[$id] ?? [];
            $boleh = (bool) $pesanan['boleh_diserahkan'];
            ?>

            <dialog
                class="sp-dialog"
                id="sp-dialog-<?= $id ?>"
                aria-labelledby="sp-dialog-title-<?= $id ?>"
            >
                <h2 id="sp-dialog-title-<?= $id ?>">
                    <?= $boleh
                        ? 'Serahkan alat'
                        : 'Penyerahan belum dapat diproses' ?>
                </h2>

                <p>
                    <strong><?= spEscape(
                        $pesanan['kode_booking']
                    ) ?></strong>
                    ·
                    <?= spEscape($pesanan['nama_kontak']) ?>
                </p>

                <p>
                    Batas pengembalian
                    <strong><?= spEscape(spTanggal(
                        $pesanan['batas_kembali'],
                        true
                    )) ?></strong>
                </p>

                <form
                    action="proses_serahkan.php"
                    method="post"
                    data-handover-form
                >
                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= spEscape(
                            $_SESSION['csrf_pengambilan']
                        ) ?>"
                    >

                    <input
                        type="hidden"
                        name="kode_booking"
                        value="<?= spEscape(
                            $pesanan['kode_booking']
                        ) ?>"
                    >

                    <fieldset class="sp-checklist">
                        <legend>Cocokkan unit fisik</legend>

                        <?php if (!$daftarUnit): ?>
                            <p>Belum ada alokasi unit aktif.</p>
                        <?php else: ?>
                            <?php foreach ($daftarUnit as $unit): ?>
                                <label class="sp-check">
                                    <input
                                        type="checkbox"
                                        name="unit[]"
                                        value="<?= (int) $unit['id_unit'] ?>"
                                        <?= $boleh ? 'required' : 'disabled' ?>
                                    >

                                    <span>
                                        <strong><?= spEscape(
                                            $unit['kode_unit']
                                        ) ?></strong>
                                        ·
                                        <?= spEscape($unit['nama_alat']) ?>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </fieldset>

                    <?php if ($boleh): ?>
                        <p class="sp-dialog-help" data-check-progress aria-live="polite">
                            Centang seluruh unit setelah dicocokkan
                            dengan barang yang akan diserahkan.
                        </p>

                        <p class="sp-dialog-help">
                            Setelah disimpan, pesanan menjadi
                            <strong>Sedang disewa</strong>.
                            Batas pengembalian tetap sesuai pesanan.
                        </p>
                    <?php else: ?>
                        <div class="sp-notice">
                            <strong>Penyerahan ditahan karena:</strong>

                            <ul>
                                <?php foreach ($pesanan['alasan'] as $alasan): ?>
                                    <li><?= spEscape($alasan) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>

                    <div class="sp-dialog-actions">
                        <button
                            type="button"
                            class="sp-button"
                            data-close-dialog
                        ><?= $boleh ? 'Batal' : 'Tutup' ?></button>

                        <?php if ($boleh): ?>
                            <button
                                type="submit"
                                class="sp-button sp-button-primary"
                                data-submit-handover
                                disabled
                            >Ya, serahkan alat</button>
                        <?php endif; ?>
                    </div>
                </form>
            </dialog>
        <?php endforeach; ?>
    <?php endif; ?>
</main>

<?php require $root . '/includes/staff/footer.php'; ?>

<script>
(() => {
    const pencarian = document.getElementById('sp-search');
    const pilihanJadwal = document.getElementById('sp-schedule');
    const ringkasan = document.getElementById('sp-summary');
    const pencarianKosong = document.getElementById('sp-empty-search');

    const daftarBaris = [
        ...document.querySelectorAll('[data-pesanan]')
    ];

    const normalisasi = (nilai) => nilai
        .normalize('NFKC')
        .toLocaleLowerCase('id-ID')
        .trim();

    const tutupRincian = (baris) => {
        const tombol = baris.querySelector('[data-detail]');

        if (!tombol) return;

        const rincian = document.getElementById(
            tombol.getAttribute('aria-controls')
        );

        if (!rincian) return;

        rincian.hidden = true;
        tombol.setAttribute('aria-expanded', 'false');
        tombol.textContent = 'Detail';
    };

    const terapkanFilter = () => {
        if (!pencarian || !pilihanJadwal || !ringkasan) return;

        const kataKunci = normalisasi(pencarian.value);
        const jadwalDipilih = pilihanJadwal.value;

        let jumlahTampil = 0;

        for (const baris of daftarBaris) {
            const cocokKata = normalisasi(
                baris.dataset.pencarian || ''
            ).includes(kataKunci);

            const jadwalBaris = baris.dataset.jadwal;

            /*
             * Filter "Masih dalam masa sewa" juga mencakup
             * pesanan yang baru mulai hari ini.
             */
            const cocokJadwal =
                jadwalDipilih === ''
                || jadwalDipilih === jadwalBaris
                || (
                    jadwalDipilih === 'masa_sewa'
                    && jadwalBaris === 'hari_ini'
                );

            const tampil = cocokKata && cocokJadwal;

            baris.hidden = !tampil;

            if (tampil) {
                jumlahTampil++;
            } else {
                tutupRincian(baris);
            }
        }

        const total = daftarBaris.length;
        const difilter = kataKunci !== '' || jadwalDipilih !== '';

        ringkasan.textContent = difilter
            ? `${jumlahTampil} dari ${total} pesanan ditampilkan`
            : `${total} pesanan disetujui dan belum diambil`;

        if (pencarianKosong) {
            pencarianKosong.hidden = jumlahTampil > 0;
        }
    };

    pencarian?.addEventListener('input', terapkanFilter);
    pilihanJadwal?.addEventListener('change', terapkanFilter);

    for (const baris of daftarBaris) {
        const tombol = baris.querySelector('[data-detail]');

        tombol?.addEventListener('click', () => {
            const rincian = document.getElementById(
                tombol.getAttribute('aria-controls')
            );

            if (!rincian) return;

            const buka =
                tombol.getAttribute('aria-expanded') !== 'true';

            rincian.hidden = !buka;
            tombol.setAttribute('aria-expanded', String(buka));
            tombol.textContent = buka ? 'Tutup detail' : 'Detail';
        });
    }

    const pemicuDialog = new WeakMap();

    for (const tombol of document.querySelectorAll('[data-open-dialog]')) {
        tombol.addEventListener('click', () => {
            const dialog = document.getElementById(
                tombol.dataset.openDialog
            );

            if (!dialog) return;

            const form = dialog.querySelector('[data-handover-form]');

            if (form && form.dataset.sending !== 'true') {
                form.reset();
                form.dispatchEvent(new Event('change'));
            }

            pemicuDialog.set(dialog, tombol);

            dialog.showModal();
            document.body.classList.add('sp-modal-open');
        });
    }

    for (const dialog of document.querySelectorAll('.sp-dialog')) {
        const tombolTutup = dialog.querySelector('[data-close-dialog]');
        const form = dialog.querySelector('[data-handover-form]');

        tombolTutup?.addEventListener('click', () => {
            if (form?.dataset.sending === 'true') return;
            dialog.close();
        });

        dialog.addEventListener('cancel', (event) => {
            if (form?.dataset.sending === 'true') {
                event.preventDefault();
            }
        });

        dialog.addEventListener('close', () => {
            document.body.classList.remove('sp-modal-open');
            pemicuDialog.get(dialog)?.focus();
        });
    }

    for (const form of document.querySelectorAll('[data-handover-form]')) {
        const tombolSimpan = form.querySelector('[data-submit-handover]');
        const tombolTutup = form.querySelector('[data-close-dialog]');
        const progres = form.querySelector('[data-check-progress]');

        const checklist = [
            ...form.querySelectorAll('input[name="unit[]"]:not(:disabled)')
        ];

        if (!tombolSimpan) continue;

        const perbaruiChecklist = () => {
            if (form.dataset.sending === 'true') return;

            const dicentang = checklist.filter(
                (input) => input.checked
            ).length;

            tombolSimpan.disabled =
                checklist.length === 0
                || dicentang !== checklist.length;

            if (progres) {
                progres.textContent =
                    `${dicentang} dari ${checklist.length} unit sudah dicocokkan.`;
            }
        };

        form.addEventListener('change', perbaruiChecklist);

        form.addEventListener('submit', (event) => {
            if (form.dataset.sending === 'true') {
                event.preventDefault();
                return;
            }

            const semuaDicentang =
                checklist.length > 0
                && checklist.every((input) => input.checked);

            if (!semuaDicentang || !form.reportValidity()) {
                event.preventDefault();
                perbaruiChecklist();
                return;
            }

            form.dataset.sending = 'true';

            tombolSimpan.disabled = true;
            tombolSimpan.textContent = 'Menyimpan…';

            if (tombolTutup) {
                tombolTutup.disabled = true;
            }
        });

        perbaruiChecklist();
    }

    /*
     * Muat ulang jika pengguna kembali dari halaman hasil melalui
     * tombol Back, supaya status pengambilan tidak memakai cache lama.
     */
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            window.location.reload();
        }
    });

    terapkanFilter();
})();
</script>
</body>
</html>