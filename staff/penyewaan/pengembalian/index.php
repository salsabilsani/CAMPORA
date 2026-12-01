<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function srEscape($nilai): string
{
    return htmlspecialchars(
        (string) $nilai,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function srTanggal(?string $nilai): string
{
    if (!$nilai) {
        return '—';
    }

    return (new DateTimeImmutable($nilai))
        ->format('d/m/Y H:i \W\I\B');
}

function srRupiah(int $nominal): string
{
    return 'Rp' . number_format($nominal, 0, ',', '.');
}

/*
 * Pastikan pengalihan login benar dari folder bertingkat.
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
    !isset($_SESSION['csrf_pengembalian'])
    || !is_string($_SESSION['csrf_pengembalian'])
    || $_SESSION['csrf_pengembalian'] === ''
) {
    $_SESSION['csrf_pengembalian'] = bin2hex(random_bytes(32));
}

$pesanBerhasil = $_SESSION['pengembalian_berhasil'] ?? '';
$pesanError = $_SESSION['pengembalian_error'] ?? '';

unset(
    $_SESSION['pengembalian_berhasil'],
    $_SESSION['pengembalian_error']
);

$sekarang = new DateTimeImmutable('now');
$jam = $sekarang->format('H:i:s');

$jamLayanan = $jam >= '06:00:00' && $jam <= '23:00:00';

$daftarPesanan = [];
$unitPerPesanan = [];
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
            r.batas_kembali,
            r.diambil_pada,
            r.status_reservasi,
            p.id_pengembalian,
            p.status_pengembalian,
            p.waktu_akhir_denda,
            p.total_denda
        FROM reservasi AS r
        LEFT JOIN pengembalian AS p
            ON p.id_reservasi = r.id_reservasi
        WHERE r.status_reservasi IN ('diambil', 'pengembalian')
          AND r.diambil_pada IS NOT NULL
        ORDER BY r.batas_kembali ASC, r.id_reservasi ASC
    ";

    $daftarPesanan = $koneksi
        ->query($sqlPesanan)
        ->fetch_all(MYSQLI_ASSOC);

    $sqlUnit = "
        SELECT
            au.id_reservasi,
            au.id_alokasi,
            au.dilepas_pada,
            u.kode_unit,
            u.status_fisik,
            a.nama_alat,
            d.status_penerimaan,
            d.diterima_pada,
            d.hasil_pemeriksaan,
            d.hilang_dikonfirmasi_pada,
            d.catatan,
            penerima.nama AS nama_penerima
        FROM alokasi_unit AS au
        INNER JOIN reservasi AS r
            ON r.id_reservasi = au.id_reservasi
        INNER JOIN unit_alat AS u
            ON u.id_unit = au.id_unit
        INNER JOIN alat AS a
            ON a.id_alat = u.id_alat
        LEFT JOIN detail_pengembalian AS d
            ON d.id_alokasi = au.id_alokasi
           AND d.id_reservasi = au.id_reservasi
        LEFT JOIN pengguna AS penerima
            ON penerima.id_pengguna = d.diterima_oleh
        WHERE r.status_reservasi IN ('diambil', 'pengembalian')
          AND r.diambil_pada IS NOT NULL
        ORDER BY au.id_reservasi, a.nama_alat, u.kode_unit
    ";

    $hasilUnit = $koneksi->query($sqlUnit);

    while ($unit = $hasilUnit->fetch_assoc()) {
        $unitPerPesanan[(int) $unit['id_reservasi']][] = $unit;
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
                'CAMPORA rollback daftar pengembalian staf: '
                . $rollbackError->getMessage()
            );
        }
    }

    error_log(
        'CAMPORA daftar pengembalian staf: '
        . $e->getMessage()
    );

    http_response_code(500);
    $gagalMemuat = true;
    $daftarPesanan = [];
    $unitPerPesanan = [];
}

$jumlahMenunggu = 0;
$jumlahUnitPemeriksaan = 0;

foreach ($daftarPesanan as &$pesanan) {
    $id = (int) $pesanan['id_reservasi'];
    $unitPesanan = $unitPerPesanan[$id] ?? [];

    $diterima = 0;
    $belum = 0;
    $hilang = 0;
    $menungguPemeriksaan = 0;
    $dapatDipilih = 0;

    foreach ($unitPesanan as $unit) {
        $status = $unit['status_penerimaan'] ?? 'belum_kembali';

        if ($status === 'diterima') {
            $diterima++;

            if ($unit['hasil_pemeriksaan'] === null) {
                $menungguPemeriksaan++;
            }
        } elseif ($status === 'hilang') {
            $hilang++;
        } else {
            $belum++;

            if (
                $unit['status_fisik'] === 'disewa'
                && $unit['dilepas_pada'] === null
            ) {
                $dapatDipilih++;
            }
        }
    }

    $pesanan['jumlah_unit'] = count($unitPesanan);
    $pesanan['diterima'] = $diterima;
    $pesanan['belum'] = $belum;
    $pesanan['hilang'] = $hilang;
    $pesanan['menunggu_pemeriksaan'] = $menungguPemeriksaan;

    if ($belum > 0) {
        $jumlahMenunggu++;

        if ($diterima > 0 || $hilang > 0) {
            $pesanan['filter_status'] = 'sebagian';
            $pesanan['label_status'] = 'Kembali sebagian';
        } else {
            $pesanan['filter_status'] = 'belum';
            $pesanan['label_status'] = 'Belum kembali';
        }
    } elseif ($menungguPemeriksaan > 0) {
        $pesanan['filter_status'] = 'pemeriksaan';
        $pesanan['label_status'] = 'Menunggu pemeriksaan';
    } elseif ($unitPesanan !== []) {
        $pesanan['filter_status'] = 'lanjutan';
        $pesanan['label_status'] = 'Penerimaan selesai';
    } else {
        $pesanan['filter_status'] = 'lanjutan';
        $pesanan['label_status'] = 'Perlu pemeriksaan data';
    }

    $jumlahUnitPemeriksaan += $menungguPemeriksaan;

    $akhirDenda = $pesanan['waktu_akhir_denda']
        ? new DateTimeImmutable($pesanan['waktu_akhir_denda'])
        : $sekarang;

    $batas = new DateTimeImmutable($pesanan['batas_kembali']);

    $detikTerlambat = max(
        0,
        $akhirDenda->getTimestamp() - $batas->getTimestamp()
    );

    $hariDenda = $detikTerlambat === 0
        ? 0
        : intdiv($detikTerlambat + 86399, 86400);

    /*
     * Setelah waktu akhir denda tercatat, gunakan nominal tersimpan.
     * Sebelum itu, tampilkan estimasi berdasarkan waktu halaman dimuat.
     */
    $pesanan['nominal_denda'] =
        $pesanan['waktu_akhir_denda'] !== null
            ? (int) $pesanan['total_denda']
            : $hariDenda * 20000;

    $pesanan['boleh_menerima'] =
        $belum > 0
        && $dapatDipilih > 0
        && $pesanan['waktu_akhir_denda'] === null
        && (
            $pesanan['status_pengembalian'] === null
            || $pesanan['status_pengembalian'] === 'terbuka'
        );
}
unset($pesanan);

$jumlahPesanan = count($daftarPesanan);

$labelHasil = [
    'layak' => 'Layak',
    'rusak' => 'Rusak',
    'hilang' => 'Hilang',
];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Pengembalian Alat Staf | CAMPORA</title>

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

        .sr-main {
            width: 100%;
            min-width: 0;
            max-width: 1600px;
            margin: 0 auto;
            padding: clamp(28px, 4.5vw, 64px)
                     clamp(16px, 4vw, 60px) 40px;
        }

        .sr-main h1 {
            margin: 0;
            font-size: clamp(30px, 3.2vw, 48px);
            line-height: 1.2;
        }

        .sr-summary {
            margin: 12px 0 26px;
            color: #66564c;
            line-height: 1.6;
        }

        .sr-notice {
            margin: 0 0 20px;
            padding: 16px 20px;
            border-radius: 15px;
            background: #faead1;
            color: #73480b;
            line-height: 1.6;
        }

        .sr-notice.success {
            background: #e1efe7;
            color: #205841;
        }

        .sr-notice.error {
            background: #f9e0e5;
            color: #982340;
        }

        .sr-panel {
            overflow: hidden;
            border: 1px solid #e8cdbb;
            border-radius: 22px;
            background: #fffaf5;
        }

        .sr-filters {
            display: grid;
            grid-template-columns: minmax(0, 2fr) minmax(200px, 1fr);
            gap: 18px;
            padding: 24px;
        }

        .sr-label {
            display: block;
            margin-bottom: 8px;
            font-weight: 700;
        }

        .sr-input,
        .sr-select,
        .sr-textarea {
            width: 100%;
            min-height: 46px;
            padding: 11px 14px;
            border: 1px solid #ceab97;
            border-radius: 13px;
            background: #fffdf9;
            color: inherit;
            font: inherit;
        }

        .sr-textarea {
            min-height: 90px;
            resize: vertical;
        }

        .sr-main :focus-visible {
            outline: 3px solid #90315f;
            outline-offset: 3px;
        }

        .sr-scroll {
            overflow-x: auto;
        }

        .sr-table {
            width: 100%;
            min-width: 1000px;
            border-collapse: collapse;
            text-align: left;
        }

        .sr-table > thead > tr > th,
        .sr-table > tbody > tr > td {
            padding: 18px 16px;
            vertical-align: middle;
        }

        .sr-table > thead > tr > th {
            background: #f2e6da;
            font-size: .92rem;
            white-space: nowrap;
        }

        .sr-table > tbody > tr > td {
            border-top: 1px solid #ead9cf;
        }

        .sr-code {
            white-space: nowrap;
        }

        .sr-small {
            display: block;
            margin-top: 5px;
            color: #66564c;
            font-size: .85rem;
            line-height: 1.5;
        }

        .sr-badge {
            display: inline-block;
            padding: 6px 11px;
            border-radius: 999px;
            background: #faead1;
            color: #73480b;
            font-size: .83rem;
            font-weight: 700;
            white-space: nowrap;
        }

        .sr-badge.pemeriksaan {
            background: #e0edf8;
            color: #264f73;
        }

        .sr-badge.lanjutan {
            background: #e1efe7;
            color: #205841;
        }

        .sr-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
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

        .sr-button:hover {
            background: #f8dce8;
        }

        .sr-button.primary {
            background: #ff8db4;
            border-color: #ff8db4;
            color: #172636;
        }

        .sr-button.primary:hover {
            background: #ff71a3;
        }

        .sr-button:disabled {
            opacity: .55;
            cursor: not-allowed;
        }

        .sr-detail {
            background: #fcf5ee;
        }

        .sr-detail > td {
            padding: 24px !important;
        }

        .sr-detail h2 {
            margin: 0 0 18px;
            font-size: 1.2rem;
        }

        .sr-detail h3 {
            margin: 20px 0 12px;
            font-size: 1rem;
        }

        .sr-facts {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 16px;
            margin-bottom: 20px;
        }

        .sr-fact {
            padding: 16px;
            border: 1px solid #ead9cf;
            border-radius: 15px;
            background: #fffaf5;
            overflow-wrap: anywhere;
            line-height: 1.6;
        }

        .sr-fact > span {
            display: block;
            margin-bottom: 5px;
            color: #66564c;
            font-size: .85rem;
        }

        .sr-units {
            margin: 0 0 20px;
            padding: 0;
            list-style: none;
        }

        .sr-unit {
            display: grid;
            grid-template-columns: minmax(240px, 1fr) minmax(250px, 1fr);
            gap: 20px;
            padding: 18px 0;
            border-bottom: 1px solid #ead9cf;
        }

        .sr-unit label {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            line-height: 1.5;
        }

        .sr-unit input[type="checkbox"] {
            width: 19px;
            height: 19px;
            flex: 0 0 auto;
            margin-top: 3px;
            accent-color: #90315f;
        }

        .sr-unit-state {
            color: #66564c;
            line-height: 1.6;
            font-size: .9rem;
        }

        .sr-unit-note {
            margin-top: 8px;
            color: #66564c;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            font-size: .85rem;
        }

        .sr-submit {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 16px;
            margin-top: 18px;
        }

        .sr-submit p {
            margin: 0;
            color: #66564c;
            font-size: .9rem;
            line-height: 1.6;
        }

        .sr-empty {
            padding: 32px 20px !important;
            color: #66564c;
            text-align: center;
            line-height: 1.6;
        }

        .sr-main [hidden] {
            display: none !important;
        }

        @media (max-width: 1000px) {
            .sr-facts {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 760px) {
            .sr-main {
                padding: 26px 14px 30px;
            }

            .sr-filters {
                grid-template-columns: 1fr;
                padding: 18px;
            }
        }
    </style>
</head>

<body class="campora-staff-layout">
<?php require $root . '/includes/staff/sidebar.php'; ?>

<main class="sr-main">
    <h1>Pengembalian alat</h1>

    <?php if ($pesanBerhasil !== ''): ?>
        <div class="sr-notice success" role="status">
            <?= srEscape($pesanBerhasil) ?>
        </div>
    <?php endif; ?>

    <?php if ($pesanError !== ''): ?>
        <div class="sr-notice error" role="alert">
            <?= srEscape($pesanError) ?>
        </div>
    <?php endif; ?>

    <?php if ($gagalMemuat): ?>
        <div class="sr-notice error" role="alert">
            Data pengembalian belum dapat dimuat.
            Silakan muat ulang halaman.
        </div>
    <?php else: ?>
        <p class="sr-summary">
            <?= $jumlahMenunggu ?> pesanan menunggu pengembalian
            ·
            <?= $jumlahUnitPemeriksaan ?> unit menunggu pemeriksaan
        </p>

        <?php if (!$jamLayanan): ?>
            <div class="sr-notice">
                Penerimaan alat dilayani pukul 06.00–23.00 WIB.
                Detail pesanan tetap dapat dilihat.
            </div>
        <?php endif; ?>

        <section class="sr-panel" aria-label="Daftar pengembalian alat">
            <div class="sr-filters">
                <div>
                    <label class="sr-label" for="sr-search">
                        Cari pengembalian
                    </label>
                    <input
                        class="sr-input"
                        type="search"
                        id="sr-search"
                        placeholder="Kode pesanan atau nama penyewa"
                        aria-controls="sr-table"
                    >
                </div>

                <div>
                    <label class="sr-label" for="sr-status">
                        Status pengembalian
                    </label>
                    <select
                        class="sr-select"
                        id="sr-status"
                        aria-controls="sr-table"
                    >
                        <option value="">Semua status</option>
                        <option value="belum">Belum kembali</option>
                        <option value="sebagian">Kembali sebagian</option>
                        <option value="pemeriksaan">
                            Menunggu pemeriksaan
                        </option>
                        <option value="lanjutan">
                            Penerimaan selesai / tindak lanjut
                        </option>
                    </select>
                </div>
            </div>

            <div class="sr-scroll">
                <table class="sr-table" id="sr-table">
                    <thead>
                    <tr>
                        <th scope="col">Kode pesanan</th>
                        <th scope="col">Nama penyewa</th>
                        <th scope="col">Batas pengembalian</th>
                        <th scope="col">Progres unit</th>
                        <th scope="col">Status</th>
                        <th scope="col">Aksi</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php foreach ($daftarPesanan as $pesanan): ?>
                        <?php
                        $id = (int) $pesanan['id_reservasi'];
                        $daftarUnit = $unitPerPesanan[$id] ?? [];

                        $bisaMenerima =
                            $pesanan['boleh_menerima']
                            && $jamLayanan;

                        $labelTombol = $bisaMenerima
                            ? 'Terima alat'
                            : 'Detail';
                        ?>

                        <tr
                            data-pesanan
                            data-pencarian="<?= srEscape(
                                $pesanan['kode_booking']
                                . ' '
                                . $pesanan['nama_kontak']
                            ) ?>"
                            data-status="<?= srEscape(
                                $pesanan['filter_status']
                            ) ?>"
                        >
                            <td>
                                <strong class="sr-code">
                                    <?= srEscape($pesanan['kode_booking']) ?>
                                </strong>
                            </td>

                            <td><?= srEscape(
                                $pesanan['nama_kontak']
                            ) ?></td>

                            <td>
                                <?= srEscape(srTanggal(
                                    $pesanan['batas_kembali']
                                )) ?>

                                <span class="sr-small">
                                    <?= $pesanan['waktu_akhir_denda'] !== null
                                        ? 'Denda tercatat: '
                                        : 'Estimasi denda: ' ?>
                                    <?= srEscape(srRupiah(
                                        $pesanan['nominal_denda']
                                    )) ?>
                                </span>
                            </td>

                            <td>
                                <?= (int) $pesanan['diterima'] ?>
                                / <?= (int) $pesanan['jumlah_unit'] ?>
                                diterima

                                <span class="sr-small">
                                    <?= (int) $pesanan['belum'] ?>
                                    belum kembali
                                </span>

                                <?php if ($pesanan['hilang'] > 0): ?>
                                    <span class="sr-small">
                                        <?= (int) $pesanan['hilang'] ?>
                                        kehilangan dikonfirmasi
                                    </span>
                                <?php endif; ?>
                            </td>

                            <td>
                                <span class="sr-badge <?= srEscape(
                                    $pesanan['filter_status']
                                ) ?>">
                                    <?= srEscape($pesanan['label_status']) ?>
                                </span>
                            </td>

                            <td>
                                <button
                                    type="button"
                                    class="sr-button <?= $bisaMenerima
                                        ? 'primary'
                                        : '' ?>"
                                    data-detail
                                    data-label="<?= srEscape($labelTombol) ?>"
                                    aria-expanded="false"
                                    aria-controls="sr-detail-<?= $id ?>"
                                ><?= srEscape($labelTombol) ?></button>
                            </td>
                        </tr>

                        <tr class="sr-detail" id="sr-detail-<?= $id ?>" hidden>
                            <td colspan="6">
                                <h2>
                                    Rincian
                                    <?= srEscape($pesanan['kode_booking']) ?>
                                </h2>

                                <div class="sr-facts">
                                    <div class="sr-fact">
                                        <span>Kontak penyewa</span>
                                        <strong><?= srEscape(
                                            $pesanan['nama_kontak']
                                        ) ?></strong>
                                        <br>
                                        <?= srEscape(
                                            $pesanan['telepon_kontak']
                                        ) ?>
                                        <br>
                                        <?= srEscape(
                                            $pesanan['email_kontak']
                                        ) ?>
                                    </div>

                                    <div class="sr-fact">
                                        <span>Waktu pengambilan</span>
                                        <?= srEscape(srTanggal(
                                            $pesanan['diambil_pada']
                                        )) ?>

                                        <span class="sr-small">
                                            Batas pengembalian
                                        </span>
                                        <?= srEscape(srTanggal(
                                            $pesanan['batas_kembali']
                                        )) ?>
                                    </div>

                                    <div class="sr-fact">
                                        <span>
                                            <?= $pesanan['waktu_akhir_denda'] !== null
                                                ? 'Denda keterlambatan tercatat'
                                                : 'Estimasi denda keterlambatan' ?>
                                        </span>

                                        <strong><?= srEscape(srRupiah(
                                            $pesanan['nominal_denda']
                                        )) ?></strong>

                                        <span class="sr-small">
                                            <?php if ($pesanan['waktu_akhir_denda']): ?>
                                                Perhitungan berhenti:
                                                <?= srEscape(srTanggal(
                                                    $pesanan['waktu_akhir_denda']
                                                )) ?>
                                            <?php else: ?>
                                                Dihitung sampai
                                                <?= srEscape(
                                                    $sekarang->format('d/m/Y H:i')
                                                ) ?> WIB.
                                                Nominal diperbarui saat penerimaan disimpan.
                                            <?php endif; ?>
                                        </span>
                                    </div>
                                </div>

                                <form
                                    action="proses_terima.php"
                                    method="post"
                                    data-return-form
                                    data-kode="<?= srEscape(
                                        $pesanan['kode_booking']
                                    ) ?>"
                                >
                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= srEscape(
                                            $_SESSION['csrf_pengembalian']
                                        ) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="kode_booking"
                                        value="<?= srEscape(
                                            $pesanan['kode_booking']
                                        ) ?>"
                                    >

                                    <h3>Unit pesanan</h3>

                                    <ul class="sr-units">
                                        <?php foreach ($daftarUnit as $unit): ?>
                                            <?php
                                            $statusUnit =
                                                $unit['status_penerimaan']
                                                ?? 'belum_kembali';

                                            $bolehCentang =
                                                $bisaMenerima
                                                && $statusUnit === 'belum_kembali'
                                                && $unit['status_fisik'] === 'disewa'
                                                && $unit['dilepas_pada'] === null;
                                            ?>

                                            <li class="sr-unit">
                                                <div>
                                                    <label>
                                                        <input
                                                            type="checkbox"
                                                            name="alokasi[]"
                                                            value="<?= (int) $unit['id_alokasi'] ?>"
                                                            <?= $bolehCentang ? '' : 'disabled' ?>
                                                        >

                                                        <span>
                                                            <strong><?= srEscape(
                                                                $unit['kode_unit']
                                                            ) ?></strong>
                                                            ·
                                                            <?= srEscape(
                                                                $unit['nama_alat']
                                                            ) ?>
                                                        </span>
                                                    </label>

                                                    <?php if (
                                                        trim((string) $unit['catatan']) !== ''
                                                    ): ?>
                                                        <div class="sr-unit-note"><?= srEscape(
                                                            $unit['catatan']
                                                        ) ?></div>
                                                    <?php endif; ?>
                                                </div>

                                                <div class="sr-unit-state">
                                                    <?php if ($statusUnit === 'diterima'): ?>
                                                        <strong>Sudah diterima</strong>
                                                        <br>
                                                        <?= srEscape(srTanggal(
                                                            $unit['diterima_pada']
                                                        )) ?>
                                                        <br>
                                                        Oleh:
                                                        <?= srEscape(
                                                            $unit['nama_penerima']
                                                            ?? 'Nama petugas tidak tersedia'
                                                        ) ?>

                                                        <span class="sr-small">
                                                            <?php if ($unit['hasil_pemeriksaan'] === null): ?>
                                                                Menunggu pemeriksaan
                                                            <?php else: ?>
                                                                Hasil pemeriksaan:
                                                                <?= srEscape(
                                                                    $labelHasil[
                                                                        $unit['hasil_pemeriksaan']
                                                                    ] ?? $unit['hasil_pemeriksaan']
                                                                ) ?>
                                                            <?php endif; ?>
                                                        </span>

                                                    <?php elseif ($statusUnit === 'hilang'): ?>
                                                        <strong>Kehilangan dikonfirmasi</strong>
                                                        <br>
                                                        <?= srEscape(srTanggal(
                                                            $unit['hilang_dikonfirmasi_pada']
                                                        )) ?>

                                                    <?php else: ?>
                                                        Belum kembali

                                                        <?php if (
                                                            $unit['status_fisik'] !== 'disewa'
                                                            || $unit['dilepas_pada'] !== null
                                                        ): ?>
                                                            <span class="sr-small">
                                                                Data unit perlu diperiksa admin
                                                                sebelum penerimaan.
                                                            </span>
                                                        <?php endif; ?>
                                                    <?php endif; ?>
                                                </div>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>

                                    <?php if (!$daftarUnit): ?>
                                        <div class="sr-notice">
                                            Alokasi unit tidak ditemukan.
                                            Minta admin memeriksa data pesanan.
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($bisaMenerima): ?>
                                        <label
                                            class="sr-label"
                                            for="sr-note-<?= $id ?>"
                                        >
                                            Catatan penerimaan (opsional)
                                        </label>

                                        <textarea
                                            class="sr-textarea"
                                            id="sr-note-<?= $id ?>"
                                            name="catatan"
                                            maxlength="1000"
                                            placeholder="Catatan untuk unit yang dicentang"
                                        ></textarea>

                                        <div class="sr-submit">
                                            <div>
                                                <p data-selection aria-live="polite">
                                                    Belum ada unit dipilih.
                                                </p>
                                                <p>
                                                    Centang hanya unit yang sudah diterima.
                                                    Unit lainnya tetap belum kembali.
                                                </p>
                                            </div>

                                            <button
                                                type="submit"
                                                class="sr-button primary"
                                                data-submit-return
                                                disabled
                                            >Simpan penerimaan</button>
                                        </div>

                                    <?php elseif ($pesanan['boleh_menerima']): ?>
                                        <div class="sr-notice">
                                            Penerimaan alat dilayani
                                            pukul 06.00–23.00 WIB.
                                        </div>

                                    <?php elseif ($pesanan['belum'] > 0): ?>
                                        <div class="sr-notice">
                                            Penerimaan belum dapat diproses.
                                            Minta admin memeriksa status
                                            pengembalian dan alokasi unit.
                                        </div>

                                    <?php elseif ($pesanan['menunggu_pemeriksaan'] > 0): ?>
                                        <div class="sr-notice">
                                            Penerimaan selesai. Lanjutkan pemeriksaan
                                            unit melalui menu Pemeriksaan alat.
                                        </div>

                                    <?php elseif ($daftarUnit): ?>
                                        <div class="sr-notice">
                                            Tidak ada unit yang perlu diterima.
                                            Pesanan dapat masih menunggu
                                            penyelesaian kerusakan atau penggantian.
                                        </div>
                                    <?php endif; ?>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if ($jumlahPesanan === 0): ?>
                        <tr>
                            <td colspan="6" class="sr-empty">
                                Belum ada pesanan yang sudah diambil
                                atau sedang dalam proses pengembalian.
                            </td>
                        </tr>
                    <?php else: ?>
                        <tr id="sr-empty-search" hidden>
                            <td colspan="6" class="sr-empty">
                                Tidak ada pesanan yang sesuai
                                dengan pencarian dan filter.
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
    const pencarian = document.getElementById('sr-search');
    const pilihanStatus = document.getElementById('sr-status');
    const kosong = document.getElementById('sr-empty-search');

    const barisPesanan = [
        ...document.querySelectorAll('[data-pesanan]')
    ];

    const normalisasi = (teks) => teks
        .normalize('NFKC')
        .toLocaleLowerCase('id-ID')
        .trim();

    const tutupDetail = (baris) => {
        const tombol = baris.querySelector('[data-detail]');

        if (!tombol) return;

        const detail = document.getElementById(
            tombol.getAttribute('aria-controls')
        );

        if (!detail) return;

        detail.hidden = true;
        tombol.setAttribute('aria-expanded', 'false');
        tombol.textContent = tombol.dataset.label;
    };

    const terapkanFilter = () => {
        if (!pencarian || !pilihanStatus) return;

        const kataKunci = normalisasi(pencarian.value);
        const status = pilihanStatus.value;

        let jumlahCocok = 0;

        for (const baris of barisPesanan) {
            const cocokKata = normalisasi(
                baris.dataset.pencarian || ''
            ).includes(kataKunci);

            const cocokStatus =
                status === ''
                || baris.dataset.status === status;

            const tampil = cocokKata && cocokStatus;

            baris.hidden = !tampil;

            if (tampil) {
                jumlahCocok++;
            } else {
                tutupDetail(baris);
            }
        }

        if (kosong) {
            kosong.hidden = jumlahCocok > 0;
        }
    };

    pencarian?.addEventListener('input', terapkanFilter);
    pilihanStatus?.addEventListener('change', terapkanFilter);

    for (const baris of barisPesanan) {
        const tombol = baris.querySelector('[data-detail]');

        tombol?.addEventListener('click', () => {
            const detail = document.getElementById(
                tombol.getAttribute('aria-controls')
            );

            if (!detail) return;

            const buka =
                tombol.getAttribute('aria-expanded') !== 'true';

            detail.hidden = !buka;
            tombol.setAttribute('aria-expanded', String(buka));
            tombol.textContent = buka
                ? 'Tutup detail'
                : tombol.dataset.label;
        });
    }

    for (const form of document.querySelectorAll('[data-return-form]')) {
        const tombol = form.querySelector('[data-submit-return]');
        const labelPilihan = form.querySelector('[data-selection]');

        if (!tombol) continue;

        const pilihan = [
            ...form.querySelectorAll(
                'input[name="alokasi[]"]:not(:disabled)'
            )
        ];

        const perbaruiPilihan = () => {
            if (form.dataset.sending === 'true') return;

            const jumlah = pilihan.filter(
                (input) => input.checked
            ).length;

            tombol.disabled = jumlah === 0;

            if (labelPilihan) {
                labelPilihan.textContent = jumlah === 0
                    ? 'Belum ada unit dipilih.'
                    : `${jumlah} unit akan dicatat sebagai diterima.`;
            }
        };

        form.addEventListener('change', perbaruiPilihan);

        form.addEventListener('submit', (event) => {
            if (form.dataset.sending === 'true') {
                event.preventDefault();
                return;
            }

            const jumlah = pilihan.filter(
                (input) => input.checked
            ).length;

            if (jumlah === 0 || !form.reportValidity()) {
                event.preventDefault();
                perbaruiPilihan();
                return;
            }

            const setuju = window.confirm(
                `Catat penerimaan ${jumlah} unit untuk pesanan `
                + `${form.dataset.kode}?\n\n`
                + 'Pastikan unit yang dicentang sudah benar-benar diterima. '
                + 'Unit tersebut akan masuk antrean pemeriksaan.'
            );

            if (!setuju) {
                event.preventDefault();
                return;
            }

            form.dataset.sending = 'true';
            tombol.disabled = true;
            tombol.textContent = 'Menyimpan…';
        });

        perbaruiPilihan();
    }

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