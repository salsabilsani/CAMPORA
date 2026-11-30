<?php
declare(strict_types=1);

define('CAMPORA_PEMBATALAN_STAF', true);

$root = dirname(__DIR__, 3);

require_once $root
    . '/admin/penyewaan/pembatalan/_fungsi.php';

$petugas = $admin;

$tabInput = $_GET['tab'] ?? 'menunggu';

$tab = is_string($tabInput)
    && in_array($tabInput, ['menunggu', 'riwayat', 'refund'], true)
        ? $tabInput
        : 'menunggu';

$pesanBerhasil = $_SESSION['pembatalan_berhasil'] ?? '';
$pesanError = $_SESSION['pembatalan_error'] ?? '';

unset(
    $_SESSION['pembatalan_berhasil'],
    $_SESSION['pembatalan_error']
);

$menunggu = [];
$riwayat = [];
$daftarRefund = [];
$itemPerPesanan = [];

$jumlahDiterima = 0;
$jumlahDitolak = 0;
$totalRefund = 0;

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
         FROM pengajuan_pembatalan AS pg
         INNER JOIN reservasi AS r
            ON r.id_reservasi = pg.id_reservasi
         LEFT JOIN pembayaran AS p
            ON p.id_reservasi = r.id_reservasi
         LEFT JOIN refund AS f
            ON f.id_pembayaran = p.id_pembayaran
         LEFT JOIN pengguna AS petugas
            ON petugas.id_pengguna = pg.diproses_oleh
         ORDER BY pg.diajukan_pada ASC, pg.id_pengajuan ASC"
    );

    foreach ($daftarPengajuan as $baris) {
        $dibuat = new DateTimeImmutable($baris['dibuat_pada']);
        $diajukan = new DateTimeImmutable($baris['diajukan_pada']);

        $selisih =
            $diajukan->getTimestamp() - $dibuat->getTimestamp();

        $kendala = [];

        if (
            $selisih < 0
            || $selisih > 1800
            || $diajukan > $sekarang
        ) {
            $kendala[] =
                'Waktu pengajuan tidak memenuhi batas '
                . '30 menit sejak pesanan dibuat.';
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
                'Pesanan sudah diambil atau statusnya '
                . 'tidak lagi dapat dibatalkan.';
        }

        if ($baris['id_refund'] !== null) {
            $kendala[] =
                'Pembayaran sudah memiliki refund. '
                . 'Refund tambahan tidak akan dibuat.';
        }

        if (
            $baris['id_pembayaran'] !== null
            && $baris['status_pembayaran'] !== 'berhasil'
        ) {
            $kendala[] =
                'Status pembayaran perlu diperiksa terlebih dahulu.';
        }

        $baris['kendala'] = $kendala;
        $baris['boleh_terima'] = $kendala === [];

        if ($baris['status_pengajuan'] === 'pending') {
            $menunggu[] = $baris;
        } else {
            $riwayat[] = $baris;

            if ($baris['status_pengajuan'] === 'approved') {
                $jumlahDiterima++;
            } elseif ($baris['status_pengajuan'] === 'rejected') {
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
                : (int) $b['id_pengajuan'] <=> (int) $a['id_pengajuan'];
        }
    );

    $daftarItem = pbRows(
        $koneksi,
        "SELECT
            d.id_reservasi,
            d.nama_item_saat_pesan,
            d.jumlah,
            d.subtotal
         FROM detail_reservasi AS d
         WHERE EXISTS (
             SELECT 1
             FROM pengajuan_pembatalan AS pg
             WHERE pg.id_reservasi = d.id_reservasi
         )
         ORDER BY d.id_reservasi, d.id_detail"
    );

    foreach ($daftarItem as $item) {
        $itemPerPesanan[(int) $item['id_reservasi']][] = $item;
    }

    $daftarRefund = pbRows(
        $koneksi,
        "SELECT
            f.id_refund,
            f.nominal AS nominal_refund,
            f.sumber_refund,
            f.diproses_pada,
            f.catatan_administrasi,
            p.nominal AS nominal_pembayaran,
            r.kode_booking,
            r.nama_kontak,
            petugas.nama AS nama_petugas
         FROM refund AS f
         INNER JOIN pembayaran AS p
            ON p.id_pembayaran = f.id_pembayaran
         INNER JOIN reservasi AS r
            ON r.id_reservasi = p.id_reservasi
         LEFT JOIN pengguna AS petugas
            ON petugas.id_pengguna = f.diproses_oleh
         ORDER BY f.diproses_pada DESC, f.id_refund DESC"
    );

    foreach ($daftarRefund as $refund) {
        $totalRefund += (int) $refund['nominal_refund'];
    }

    $koneksi->commit();
    $transaksiAktif = false;
} catch (mysqli_sql_exception $e) {
    if ($transaksiAktif) {
        try {
            $koneksi->rollback();
        } catch (mysqli_sql_exception $rollbackError) {
            error_log(
                'CAMPORA rollback daftar pembatalan staf: '
                . $rollbackError->getMessage()
            );
        }
    }

    error_log(
        'CAMPORA daftar pembatalan staf: ' . $e->getMessage()
    );

    http_response_code(500);
    $gagalMemuat = true;
}

$labelSumber = [
    'penolakan_admin' => 'Penolakan admin',
    'pembatalan_user' => 'Pembatalan penyewa',
];

$daftarTampil = $tab === 'menunggu' ? $menunggu : $riwayat;
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Pembatalan &amp; Refund Staf | CAMPORA</title>

    <style>
        * { box-sizing: border-box; }

        body {
            margin: 0;
            background: #f5efe9;
            color: #172636;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .sc-main {
            width: 100%;
            min-width: 0;
            max-width: 1600px;
            margin: 0 auto;
            padding: clamp(28px, 4.5vw, 64px)
                     clamp(16px, 4vw, 60px) 40px;
        }

        .sc-main h1 {
            margin: 0;
            font-size: clamp(30px, 3.2vw, 48px);
            line-height: 1.2;
        }

        .sc-summary {
            margin: 12px 0 26px;
            color: #66564c;
            line-height: 1.8;
        }

        .sc-tabs {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 22px;
        }

        .sc-button {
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
            text-decoration: none;
            cursor: pointer;
            white-space: nowrap;
        }

        .sc-button:hover {
            background: #f8dce8;
        }

        .sc-button[aria-current="page"],
        .sc-button.primary {
            border-color: #ff8db4;
            background: #ff8db4;
            color: #172636;
        }

        .sc-button:disabled {
            opacity: .55;
            cursor: not-allowed;
        }

        .sc-panel {
            overflow: hidden;
            border: 1px solid #e8cdbb;
            border-radius: 22px;
            background: #fffaf5;
        }

        .sc-filters {
            display: grid;
            grid-template-columns: minmax(0, 2fr) minmax(200px, 1fr);
            gap: 18px;
            padding: 24px;
        }

        .sc-label {
            display: block;
            margin-bottom: 8px;
            font-weight: 700;
        }

        .sc-input,
        .sc-select,
        .sc-textarea {
            width: 100%;
            padding: 11px 14px;
            border: 1px solid #ceab97;
            border-radius: 13px;
            background: #fffdf9;
            color: inherit;
            font: inherit;
        }

        .sc-textarea {
            min-height: 100px;
            resize: vertical;
        }

        .sc-main :focus-visible {
            outline: 3px solid #90315f;
            outline-offset: 3px;
        }

        .sc-scroll {
            overflow-x: auto;
        }

        .sc-table {
            width: 100%;
            min-width: 1000px;
            border-collapse: collapse;
            text-align: left;
        }

        .sc-table > thead > tr > th,
        .sc-table > tbody > tr > td {
            padding: 18px 16px;
            vertical-align: middle;
        }

        .sc-table > thead > tr > th {
            background: #f2e6da;
            font-size: .92rem;
            white-space: nowrap;
        }

        .sc-table > tbody > tr > td {
            border-top: 1px solid #ead9cf;
        }

        .sc-small {
            display: block;
            margin-top: 5px;
            color: #66564c;
            font-size: .85rem;
            line-height: 1.6;
        }

        .sc-badge {
            display: inline-block;
            padding: 6px 11px;
            border-radius: 999px;
            background: #faead1;
            color: #73480b;
            font-size: .83rem;
            font-weight: 700;
            white-space: nowrap;
        }

        .sc-badge.approved {
            background: #e1efe7;
            color: #205841;
        }

        .sc-badge.rejected {
            background: #f9e0e5;
            color: #982340;
        }

        .sc-detail {
            background: #fcf5ee;
        }

        .sc-detail > td {
            padding: 24px !important;
        }

        .sc-detail h2 {
            margin: 0 0 18px;
            font-size: 1.2rem;
        }

        .sc-detail h3 {
            margin: 20px 0 12px;
            font-size: 1rem;
        }

        .sc-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 16px;
        }

        .sc-card {
            padding: 16px;
            border: 1px solid #ead9cf;
            border-radius: 15px;
            background: #fffaf5;
            line-height: 1.6;
            overflow-wrap: anywhere;
        }

        .sc-card dl { margin: 0; }

        .sc-card dt {
            margin-top: 8px;
            color: #66564c;
            font-size: .85rem;
        }

        .sc-card dd {
            margin: 4px 0 0;
        }

        .sc-note {
            padding: 16px;
            border: 1px solid #ead9cf;
            border-radius: 14px;
            background: #fffaf5;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            line-height: 1.6;
        }

        .sc-notice {
            margin: 18px 0;
            padding: 16px 20px;
            border-radius: 15px;
            background: #faead1;
            color: #73480b;
            line-height: 1.6;
        }

        .sc-notice.success {
            background: #e1efe7;
            color: #205841;
        }

        .sc-notice.error {
            background: #f9e0e5;
            color: #982340;
        }

        .sc-notice ul {
            margin: 8px 0 0;
            padding-left: 20px;
        }

        .sc-form {
            margin-top: 22px;
            padding: 20px;
            border: 1px solid #e8cdbb;
            border-radius: 16px;
            background: #fffaf5;
        }

        .sc-form-grid {
            display: grid;
            grid-template-columns: 1fr 2fr;
            gap: 18px;
        }

        .sc-form-actions {
            display: flex;
            justify-content: flex-end;
            margin-top: 18px;
        }

        .sc-items {
            padding-left: 20px;
            line-height: 1.8;
        }

        .sc-empty {
            padding: 32px 20px !important;
            color: #66564c;
            text-align: center;
        }

        .sc-main [hidden] {
            display: none !important;
        }

        @media (max-width: 1000px) {
            .sc-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 760px) {
            .sc-main {
                padding: 26px 14px 30px;
            }

            .sc-filters,
            .sc-form-grid {
                grid-template-columns: 1fr;
            }

            .sc-filters {
                padding: 18px;
            }
        }
    </style>
</head>

<body class="campora-staff-layout">
<?php require $root . '/includes/staff/sidebar.php'; ?>

<main class="sc-main">
    <h1>Pembatalan &amp; refund</h1>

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
            Data pembatalan belum dapat dimuat.
            Silakan muat ulang halaman.
        </div>
    <?php else: ?>
        <p class="sc-summary">
            <?= count($menunggu) ?> menunggu keputusan
            · <?= $jumlahDiterima ?> diterima
            · <?= $jumlahDitolak ?> ditolak
            <br>
            Total refund tercatat:
            <strong><?= pbEscape(pbRupiah($totalRefund)) ?></strong>
        </p>

        <nav class="sc-tabs" aria-label="Kategori pembatalan">
            <a
                class="sc-button"
                href="?tab=menunggu"
                <?= $tab === 'menunggu' ? 'aria-current="page"' : '' ?>
            >Menunggu keputusan (<?= count($menunggu) ?>)</a>

            <a
                class="sc-button"
                href="?tab=riwayat"
                <?= $tab === 'riwayat' ? 'aria-current="page"' : '' ?>
            >Riwayat pengajuan (<?= count($riwayat) ?>)</a>

            <a
                class="sc-button"
                href="?tab=refund"
                <?= $tab === 'refund' ? 'aria-current="page"' : '' ?>
            >Riwayat refund (<?= count($daftarRefund) ?>)</a>
        </nav>

        <section class="sc-panel" aria-label="Data pembatalan dan refund">
            <div class="sc-filters">
                <div>
                    <label class="sc-label" for="sc-search">
                        Cari data
                    </label>
                    <input
                        class="sc-input"
                        type="search"
                        id="sc-search"
                        placeholder="Kode pesanan atau nama penyewa"
                        aria-controls="sc-table"
                    >
                </div>

                <div>
                    <label class="sc-label" for="sc-filter">
                        <?= $tab === 'refund'
                            ? 'Sumber refund'
                            : 'Status pengajuan' ?>
                    </label>

                    <select class="sc-select" id="sc-filter">
                        <option value="">Semua</option>

                        <?php if ($tab === 'refund'): ?>
                            <?php foreach ($labelSumber as $nilai => $label): ?>
                                <option value="<?= pbEscape($nilai) ?>">
                                    <?= pbEscape($label) ?>
                                </option>
                            <?php endforeach; ?>
                        <?php elseif ($tab === 'menunggu'): ?>
                            <option value="pending">Menunggu keputusan</option>
                        <?php else: ?>
                            <option value="approved">Diterima</option>
                            <option value="rejected">Ditolak</option>
                        <?php endif; ?>
                    </select>
                </div>
            </div>

            <div class="sc-scroll">
                <table class="sc-table" id="sc-table">
                    <thead>
                    <tr>
                        <th scope="col">Kode pesanan</th>
                        <th scope="col">Penyewa</th>
                        <th scope="col">
                            <?= $tab === 'refund' ? 'Refund' : 'Diajukan' ?>
                        </th>
                        <th scope="col">
                            <?= $tab === 'refund' ? 'Sumber' : 'Status' ?>
                        </th>
                        <th scope="col">
                            <?= $tab === 'refund'
                                ? 'Waktu refund'
                                : 'Pembayaran' ?>
                        </th>
                        <th scope="col">Aksi</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if ($tab !== 'refund'): ?>
                        <?php foreach ($daftarTampil as $baris): ?>
                            <?php
                            $id = (int) $baris['id_pengajuan'];
                            $idReservasi = (int) $baris['id_reservasi'];
                            $pending = $baris['status_pengajuan'] === 'pending';
                            $adaPembayaran = $baris['id_pembayaran'] !== null;
                            ?>

                            <tr
                                data-row
                                data-search="<?= pbEscape(
                                    $baris['kode_booking']
                                    . ' ' . $baris['nama_kontak']
                                ) ?>"
                                data-filter="<?= pbEscape(
                                    $baris['status_pengajuan']
                                ) ?>"
                            >
                                <td>
                                    <strong><?= pbEscape(
                                        $baris['kode_booking']
                                    ) ?></strong>
                                    <span class="sc-small">
                                        Pengajuan #<?= $id ?>
                                    </span>
                                </td>

                                <td><?= pbEscape($baris['nama_kontak']) ?></td>

                                <td><?= pbEscape(pbTanggal(
                                    $baris['diajukan_pada']
                                )) ?></td>

                                <td>
                                    <span class="sc-badge <?= pbEscape(
                                        $baris['status_pengajuan']
                                    ) ?>">
                                        <?= pbEscape(pbLabelStatus(
                                            $baris['status_pengajuan']
                                        )) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= $adaPembayaran
                                        ? pbEscape(pbRupiah($baris['nominal']))
                                        : 'Belum ada pembayaran' ?>
                                </td>

                                <td>
                                    <button
                                        type="button"
                                        class="sc-button"
                                        data-detail
                                        data-label="<?= $pending
                                            ? 'Detail & keputusan'
                                            : 'Detail' ?>"
                                        aria-expanded="false"
                                        aria-controls="sc-request-<?= $id ?>"
                                    ><?= $pending
                                        ? 'Detail & keputusan'
                                        : 'Detail' ?></button>
                                </td>
                            </tr>

                            <tr
                                class="sc-detail"
                                id="sc-request-<?= $id ?>"
                                hidden
                            >
                                <td colspan="6">
                                    <h2>
                                        Pengajuan pembatalan
                                        <?= pbEscape($baris['kode_booking']) ?>
                                    </h2>

                                    <div class="sc-grid">
                                        <div class="sc-card">
                                            <dl>
                                                <dt>Penyewa</dt>
                                                <dd><?= pbEscape(
                                                    $baris['nama_kontak']
                                                ) ?></dd>

                                                <dt>Nomor telepon</dt>
                                                <dd><?= pbEscape(
                                                    $baris['telepon_kontak']
                                                ) ?></dd>

                                                <dt>Status pesanan</dt>
                                                <dd><?= pbEscape(pbLabelStatus(
                                                    $baris['status_reservasi']
                                                )) ?></dd>
                                            </dl>
                                        </div>

                                        <div class="sc-card">
                                            <dl>
                                                <dt>Pesanan dibuat</dt>
                                                <dd><?= pbEscape(pbTanggal(
                                                    $baris['dibuat_pada']
                                                )) ?></dd>

                                                <dt>Pembatalan diajukan</dt>
                                                <dd><?= pbEscape(pbTanggal(
                                                    $baris['diajukan_pada']
                                                )) ?></dd>

                                                <dt>Masa sewa</dt>
                                                <dd>
                                                    <?= pbEscape(
                                                        (new DateTimeImmutable(
                                                            $baris['tanggal_mulai']
                                                        ))->format('d/m/Y')
                                                    ) ?>
                                                    –
                                                    <?= pbEscape(
                                                        (new DateTimeImmutable(
                                                            $baris['tanggal_akhir']
                                                        ))->format('d/m/Y')
                                                    ) ?>
                                                </dd>
                                            </dl>
                                        </div>

                                        <div class="sc-card">
                                            <dl>
                                                <dt>Pembayaran tercatat</dt>
                                                <dd><?= $adaPembayaran
                                                    ? pbEscape(pbRupiah(
                                                        $baris['nominal']
                                                    ))
                                                    : 'Belum ada pembayaran' ?></dd>

                                                <dt>Diproses oleh</dt>
                                                <dd><?= pbEscape(
                                                    $baris['nama_petugas'] ?? '—'
                                                ) ?></dd>

                                                <dt>Waktu keputusan</dt>
                                                <dd><?= pbEscape(pbTanggal(
                                                    $baris['diproses_pada']
                                                )) ?></dd>
                                            </dl>
                                        </div>
                                    </div>

                                    <h3>Alasan penyewa</h3>
                                    <div class="sc-note"><?= pbEscape(
                                        $baris['alasan_user']
                                    ) ?></div>

                                    <h3>Item pesanan</h3>
                                    <ul class="sc-items">
                                        <?php foreach (
                                            $itemPerPesanan[$idReservasi] ?? []
                                            as $item
                                        ): ?>
                                            <li>
                                                <?= pbEscape(
                                                    $item['nama_item_saat_pesan']
                                                ) ?>
                                                × <?= (int) $item['jumlah'] ?>
                                                ·
                                                <?= pbEscape(pbRupiah(
                                                    $item['subtotal']
                                                )) ?>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>

                                    <?php if ($pending): ?>
                                        <?php if (!$baris['boleh_terima']): ?>
                                            <div class="sc-notice">
                                                <strong>
                                                    Pengajuan belum dapat diterima:
                                                </strong>
                                                <ul>
                                                    <?php foreach ($baris['kendala'] as $kendala): ?>
                                                        <li><?= pbEscape($kendala) ?></li>
                                                    <?php endforeach; ?>
                                                </ul>
                                            </div>
                                        <?php else: ?>
                                            <div class="sc-notice">
                                                <?php if ($adaPembayaran): ?>
                                                    Jika diterima, pesanan dibatalkan,
                                                    alokasi unit dilepas, dan refund penuh
                                                    <strong><?= pbEscape(pbRupiah(
                                                        $baris['nominal']
                                                    )) ?></strong>
                                                    dicatat.
                                                <?php else: ?>
                                                    Jika diterima, pesanan dibatalkan
                                                    dan alokasi unit dilepas.
                                                    Tidak ada refund karena belum
                                                    ada pembayaran.
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>

                                        <form
                                            class="sc-form"
                                            action="proses.php"
                                            method="post"
                                            data-decision-form
                                            data-kode="<?= pbEscape(
                                                $baris['kode_booking']
                                            ) ?>"
                                            data-refund="<?= pbEscape(
                                                $adaPembayaran
                                                    ? pbRupiah($baris['nominal'])
                                                    : 'Tidak ada pembayaran'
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
                                                        for="sc-action-<?= $id ?>"
                                                    >Keputusan</label>

                                                    <select
                                                        class="sc-select"
                                                        id="sc-action-<?= $id ?>"
                                                        name="aksi"
                                                        data-action
                                                        required
                                                    >
                                                        <option value="">
                                                            Pilih keputusan
                                                        </option>

                                                        <?php if ($baris['boleh_terima']): ?>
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
                                                        for="sc-note-<?= $id ?>"
                                                    >Catatan keputusan</label>

                                                    <textarea
                                                        class="sc-textarea"
                                                        id="sc-note-<?= $id ?>"
                                                        name="catatan"
                                                        maxlength="1000"
                                                        placeholder="Wajib diisi jika menolak pengajuan"
                                                        data-note
                                                    ></textarea>
                                                </div>
                                            </div>

                                            <div class="sc-form-actions">
                                                <button
                                                    class="sc-button primary"
                                                    type="submit"
                                                    data-submit
                                                    disabled
                                                >Simpan keputusan</button>
                                            </div>
                                        </form>
                                    <?php else: ?>
                                        <h3>Catatan keputusan</h3>
                                        <div class="sc-note"><?= pbEscape(
                                            $baris['catatan_staff'] ?? '—'
                                        ) ?></div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>

                    <?php else: ?>
                        <?php foreach ($daftarRefund as $refund): ?>
                            <?php $id = (int) $refund['id_refund']; ?>

                            <tr
                                data-row
                                data-search="<?= pbEscape(
                                    $refund['kode_booking']
                                    . ' ' . $refund['nama_kontak']
                                ) ?>"
                                data-filter="<?= pbEscape(
                                    $refund['sumber_refund']
                                ) ?>"
                            >
                                <td>
                                    <strong><?= pbEscape(
                                        $refund['kode_booking']
                                    ) ?></strong>
                                </td>

                                <td><?= pbEscape(
                                    $refund['nama_kontak']
                                ) ?></td>

                                <td><?= pbEscape(pbRupiah(
                                    $refund['nominal_refund']
                                )) ?></td>

                                <td><?= pbEscape(
                                    $labelSumber[$refund['sumber_refund']]
                                    ?? $refund['sumber_refund']
                                ) ?></td>

                                <td><?= pbEscape(pbTanggal(
                                    $refund['diproses_pada']
                                )) ?></td>

                                <td>
                                    <button
                                        class="sc-button"
                                        type="button"
                                        data-detail
                                        data-label="Detail"
                                        aria-expanded="false"
                                        aria-controls="sc-refund-<?= $id ?>"
                                    >Detail</button>
                                </td>
                            </tr>

                            <tr
                                class="sc-detail"
                                id="sc-refund-<?= $id ?>"
                                hidden
                            >
                                <td colspan="6">
                                    <h2>
                                        Refund
                                        <?= pbEscape($refund['kode_booking']) ?>
                                    </h2>

                                    <div class="sc-grid">
                                        <div class="sc-card">
                                            <span class="sc-small">
                                                Pembayaran awal
                                            </span>
                                            <strong><?= pbEscape(pbRupiah(
                                                $refund['nominal_pembayaran']
                                            )) ?></strong>
                                        </div>

                                        <div class="sc-card">
                                            <span class="sc-small">
                                                Nominal refund
                                            </span>
                                            <strong><?= pbEscape(pbRupiah(
                                                $refund['nominal_refund']
                                            )) ?></strong>
                                        </div>

                                        <div class="sc-card">
                                            <span class="sc-small">
                                                Diproses oleh
                                            </span>
                                            <strong><?= pbEscape(
                                                $refund['nama_petugas']
                                                ?? 'Nama petugas tidak tersedia'
                                            ) ?></strong>
                                        </div>
                                    </div>

                                    <h3>Catatan refund</h3>
                                    <div class="sc-note"><?= pbEscape(
                                        $refund['catatan_administrasi'] ?? '—'
                                    ) ?></div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>

                    <?php
                    $jumlahBaris = $tab === 'refund'
                        ? count($daftarRefund)
                        : count($daftarTampil);
                    ?>

                    <?php if ($jumlahBaris === 0): ?>
                        <tr>
                            <td colspan="6" class="sc-empty">
                                Belum ada data pada tab ini.
                            </td>
                        </tr>
                    <?php else: ?>
                        <tr id="sc-empty-search" hidden>
                            <td colspan="6" class="sc-empty">
                                Tidak ada data yang sesuai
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
    const pencarian = document.getElementById('sc-search');
    const pilihanFilter = document.getElementById('sc-filter');
    const kosong = document.getElementById('sc-empty-search');
    const daftarBaris = [
        ...document.querySelectorAll('[data-row]')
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
        if (!pencarian || !pilihanFilter) return;

        const kataKunci = normalisasi(pencarian.value);
        const filter = pilihanFilter.value;
        let jumlahCocok = 0;

        for (const baris of daftarBaris) {
            const cocokKata = normalisasi(
                baris.dataset.search || ''
            ).includes(kataKunci);

            const cocokFilter =
                filter === ''
                || baris.dataset.filter === filter;

            const tampil = cocokKata && cocokFilter;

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
    pilihanFilter?.addEventListener('change', terapkanFilter);

    for (const baris of daftarBaris) {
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

    for (const form of document.querySelectorAll('[data-decision-form]')) {
        const aksi = form.querySelector('[data-action]');
        const catatan = form.querySelector('[data-note]');
        const tombol = form.querySelector('[data-submit]');

        const perbaruiForm = () => {
            const menolak = aksi.value === 'tolak';

            catatan.required = menolak;

            catatan.setCustomValidity(
                menolak && catatan.value.trim() === ''
                    ? 'Alasan penolakan wajib diisi.'
                    : ''
            );

            if (form.dataset.sending !== 'true') {
                tombol.disabled = aksi.value === '';

                tombol.textContent = aksi.value === 'terima'
                    ? 'Terima pembatalan'
                    : aksi.value === 'tolak'
                        ? 'Tolak pengajuan'
                        : 'Simpan keputusan';
            }
        };

        aksi.addEventListener('change', perbaruiForm);
        catatan.addEventListener('input', perbaruiForm);

        form.addEventListener('submit', (event) => {
            if (form.dataset.sending === 'true') {
                event.preventDefault();
                return;
            }

            perbaruiForm();

            if (!form.reportValidity()) {
                event.preventDefault();
                return;
            }

            const pesan = aksi.value === 'terima'
                ? `Terima pembatalan pesanan ${form.dataset.kode}?\n\n`
                  + 'Pesanan akan dibatalkan dan alokasi unit dilepas.\n'
                  + `Refund: ${form.dataset.refund}.`
                : `Tolak pengajuan pembatalan ${form.dataset.kode}?\n\n`
                  + 'Status pesanan dan alokasi unit tetap dipertahankan.';

            if (!window.confirm(pesan)) {
                event.preventDefault();
                return;
            }

            form.dataset.sending = 'true';
            tombol.disabled = true;
            tombol.textContent = 'Menyimpan…';
        });

        perbaruiForm();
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