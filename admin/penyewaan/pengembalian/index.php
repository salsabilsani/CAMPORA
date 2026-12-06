<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$admin = wajibRole($koneksi, ['admin']);

$escape = static function ($nilai): string {
    return htmlspecialchars(
        (string) $nilai,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
};

$rupiah = static function (int $nominal): string {
    return 'Rp' . number_format($nominal, 0, ',', '.');
};

$formatTanggal = static function (?string $nilai): string {
    if (!$nilai) {
        return '—';
    }

    return (new DateTimeImmutable($nilai))->format('d/m/Y H:i') . ' WIB';
};

if (empty($_SESSION['csrf_pengembalian'])) {
    $_SESSION['csrf_pengembalian'] = bin2hex(random_bytes(32));
}

$token = $_SESSION['csrf_pengembalian'];

$pesanBerhasil = $_SESSION['pengembalian_berhasil'] ?? '';
$pesanError = $_SESSION['pengembalian_error'] ?? '';

unset(
    $_SESSION['pengembalian_berhasil'],
    $_SESSION['pengembalian_error']
);

$sekarang = new DateTimeImmutable();
$jam = $sekarang->format('H:i:s');
$jamLayanan = $jam >= '06:00:00' && $jam <= '23:00:00';

$sqlPesanan = "
    SELECT
        r.id_reservasi,
        r.kode_booking,
        r.nama_kontak,
        r.telepon_kontak,
        r.batas_kembali,
        r.diambil_pada,
        r.status_reservasi,
        p.id_pengembalian,
        p.status_pengembalian,
        p.waktu_akhir_denda
    FROM reservasi AS r
    LEFT JOIN pengembalian AS p
        ON p.id_reservasi = r.id_reservasi
    WHERE r.status_reservasi IN ('diambil', 'pengembalian')
    ORDER BY
        r.batas_kembali ASC,
        r.id_reservasi ASC
";

$daftarPesanan = $koneksi->query($sqlPesanan)->fetch_all(MYSQLI_ASSOC);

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
        d.hilang_dikonfirmasi_pada,
        d.catatan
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
    WHERE r.status_reservasi IN ('diambil', 'pengembalian')
    ORDER BY
        au.id_reservasi,
        a.nama_alat,
        u.kode_unit
";

$unitPerPesanan = [];

foreach ($koneksi->query($sqlUnit)->fetch_all(MYSQLI_ASSOC) as $unit) {
    $unitPerPesanan[(int) $unit['id_reservasi']][] = $unit;
}

$jumlahAntrean = 0;
$jumlahMenungguPemeriksaan = 0;

foreach ($daftarPesanan as &$pesanan) {
    $idReservasi = (int) $pesanan['id_reservasi'];
    $daftarUnit = $unitPerPesanan[$idReservasi] ?? [];

    $jumlahDiterima = 0;
    $jumlahHilang = 0;
    $jumlahBelumKembali = 0;

    foreach ($daftarUnit as $unit) {
        $status = $unit['status_penerimaan'] ?? 'belum_kembali';

        if ($status === 'diterima') {
            $jumlahDiterima++;
        } elseif ($status === 'hilang') {
            $jumlahHilang++;
        } else {
            $jumlahBelumKembali++;
        }
    }

    $pesanan['jumlah_unit'] = count($daftarUnit);
    $pesanan['jumlah_diterima'] = $jumlahDiterima;
    $pesanan['jumlah_hilang'] = $jumlahHilang;
    $pesanan['jumlah_belum'] = $jumlahBelumKembali;

    $statusPengembalian = $pesanan['status_pengembalian'];

    if ($statusPengembalian === 'selesai') {
        $pesanan['filter_status'] = 'selesai';
        $pesanan['label_status'] = 'Penerimaan selesai';
    } elseif ($statusPengembalian === 'menunggu_pemeriksaan') {
        $pesanan['filter_status'] = 'pemeriksaan';
        $pesanan['label_status'] = 'Menunggu pemeriksaan';
        $jumlahMenungguPemeriksaan++;
    } elseif ($pesanan['id_pengembalian'] !== null) {
        $pesanan['filter_status'] = 'sebagian';
        $pesanan['label_status'] = 'Pengembalian terbuka';
        $jumlahAntrean++;
    } else {
        $pesanan['filter_status'] = 'belum';
        $pesanan['label_status'] = 'Belum dikembalikan';
        $jumlahAntrean++;
    }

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

    $pesanan['hari_denda'] = $hariDenda;
    $pesanan['nominal_denda'] = $hariDenda * 20000;

    $pesanan['boleh_menerima'] =
        $jumlahBelumKembali > 0
        && (
            $statusPengembalian === null
            || $statusPengembalian === 'terbuka'
        );
}
unset($pesanan);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Pengembalian Alat | CAMPORA</title>

    <style>
        * {
            box-sizing: border-box;
        }

        [hidden] {
            display: none !important;
        }

        body {
            margin: 0;
            background: #f5efe9;
            color: #172636;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .return-layout {
            display: flex;
            min-height: 100vh;
        }

        .return-content {
            flex: 1;
            min-width: 0;
            display: flex;
            flex-direction: column;
        }

        .return-main {
            flex: 1;
            width: 100%;
            max-width: 1600px;
            margin: 0 auto;
            padding: clamp(32px, 5vw, 76px)
                     clamp(20px, 4vw, 64px) 88px;
        }

        .return-main h1 {
            margin: 0;
            font-size: clamp(32px, 3.2vw, 48px);
            line-height: 1.15;
        }

        .return-summary {
            margin: 12px 0 26px;
            color: #66564c;
        }

        .return-notice {
            margin-bottom: 18px;
            padding: 16px 20px;
            border-radius: 14px;
            line-height: 1.6;
        }

        .return-notice.success {
            background: #e0efe7;
            color: #215a47;
        }

        .return-notice.error {
            background: #f9e0e5;
            color: #a82240;
        }

        .return-notice.info {
            background: #f7ead7;
            color: #785329;
        }

        .return-panel {
            overflow: hidden;
            background: #fffaf5;
            border: 1px solid #e8cdbb;
            border-radius: 20px;
        }

        .return-filters {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 18px;
            padding: 24px;
        }

        .return-filters label,
        .return-label {
            display: block;
            margin-bottom: 8px;
            font-weight: 700;
        }

        .return-input,
        .return-select,
        .return-textarea {
            width: 100%;
            padding: 11px 14px;
            border: 1px solid #ceab97;
            border-radius: 12px;
            background: #fffdf9;
            color: #172636;
            font: inherit;
        }

        .return-textarea {
            min-height: 88px;
            resize: vertical;
        }

        .return-input:focus-visible,
        .return-select:focus-visible,
        .return-textarea:focus-visible,
        .return-button:focus-visible {
            outline: 2px solid #90315f;
            outline-offset: 3px;
        }

        .return-table-wrap {
            overflow-x: auto;
        }

        .return-table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
        }

        .return-table th,
        .return-table td {
            padding: 16px;
            vertical-align: middle;
        }

        .return-table th {
            background: #f2e6da;
            font-size: .92rem;
            white-space: nowrap;
        }

        .return-table td {
            border-top: 1px solid #ead9cf;
        }

        .return-muted {
            display: block;
            margin-top: 6px;
            color: #756156;
            font-size: .88rem;
            line-height: 1.5;
        }

        .return-badge {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 999px;
            background: #f7ead7;
            color: #80501b;
            font-size: .85rem;
            font-weight: 700;
        }

        .return-badge.ready {
            background: #e0efe7;
            color: #215a47;
        }

        .return-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 10px 15px;
            border: 1px solid #ddbdcc;
            border-radius: 999px;
            background: #f2e4db;
            color: #90315f;
            font: inherit;
            font-size: .9rem;
            font-weight: 700;
            cursor: pointer;
            white-space: nowrap;
        }

        .return-button.primary {
            border-color: #ff7ba5;
            background: #ff7ba5;
            color: #172636;
        }

        .return-button:disabled {
            opacity: .55;
            cursor: not-allowed;
        }

        .return-detail-cell {
            background: #fcf5ee;
        }

        .return-detail h2 {
            margin: 4px 0 14px;
            font-size: 1.15rem;
        }

        .return-detail p {
            line-height: 1.6;
        }

        .return-facts {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 16px;
            margin-bottom: 20px;
        }

        .return-fact {
            padding: 14px;
            border: 1px solid #ead9cf;
            border-radius: 12px;
            background: #fffaf5;
        }

        .return-fact span {
            display: block;
            margin-bottom: 6px;
            color: #756156;
            font-size: .88rem;
        }

        .return-units {
            margin: 0 0 18px;
            padding: 0;
            list-style: none;
        }

        .return-unit {
            display: grid;
            grid-template-columns: minmax(240px, 1fr) minmax(160px, auto);
            align-items: center;
            gap: 16px;
            padding: 15px 0;
            border-bottom: 1px solid #ead9cf;
        }

        .return-unit label {
            display: flex;
            align-items: center;
            gap: 12px;
            cursor: pointer;
        }

        .return-unit input[type="checkbox"] {
            width: 19px;
            height: 19px;
            flex: 0 0 auto;
            accent-color: #90315f;
        }

        .return-unit-state {
            color: #66564c;
            font-size: .9rem;
        }

        .return-unit-note {
            margin-top: 6px;
            color: #756156;
            font-size: .88rem;
            white-space: pre-wrap;
        }

        .return-submit {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            margin-top: 18px;
        }

        .return-submit p {
            flex: 1;
            min-width: 220px;
            margin: 0;
            color: #66564c;
            font-size: .9rem;
        }

        .return-empty {
            padding: 30px 20px !important;
            text-align: center;
            color: #66564c;
        }

        @media (max-width: 900px) {
            .return-facts {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 760px) {
            .return-layout {
                flex-direction: column;
            }

            .return-main {
                padding: 24px 14px 80px;
            }

            .return-filters {
                grid-template-columns: 1fr;
                padding: 18px;
            }

            .return-unit {
                grid-template-columns: 1fr;
            }

            .return-table th,
            .return-table td {
                padding: 12px;
            }
        }
    </style>
</head>

<body>
<div class="campora-admin-layout return-layout">
    <?php require $root . '/includes/admin/sidebar.php'; ?>

    <div class="return-content">
        <main class="return-main">
            <h1>Pengembalian alat</h1>

            <p class="return-summary">
                <?= $jumlahAntrean ?> pesanan menunggu pengembalian
                ·
                <?= $jumlahMenungguPemeriksaan ?> menunggu pemeriksaan
            </p>

            <?php if ($pesanBerhasil !== ''): ?>
                <div class="return-notice success" role="status">
                    <?= $escape($pesanBerhasil) ?>
                </div>
            <?php endif; ?>

            <?php if ($pesanError !== ''): ?>
                <div class="return-notice error" role="alert">
                    <?= $escape($pesanError) ?>
                </div>
            <?php endif; ?>

            <?php if (!$jamLayanan): ?>
                <div class="return-notice info">
                    Penerimaan alat dilayani pukul 06.00–23.00 WIB.
                    Detail pesanan tetap dapat dilihat.
                </div>
            <?php endif; ?>

            <section class="return-panel" aria-label="Daftar pengembalian">
                <div class="return-filters">
                    <div>
                        <label for="cari-pengembalian">
                            Cari pengembalian
                        </label>

                        <input
                            class="return-input"
                            type="search"
                            id="cari-pengembalian"
                            placeholder="Kode pesanan atau nama penyewa"
                        >
                    </div>

                    <div>
                        <label for="status-pengembalian">
                            Status pengembalian
                        </label>

                        <select
                            class="return-select"
                            id="status-pengembalian"
                        >
                            <option value="">Semua status</option>
                            <option value="belum">Belum dikembalikan</option>
                            <option value="sebagian">Pengembalian terbuka</option>
                            <option value="pemeriksaan">Menunggu pemeriksaan</option>
                            <option value="selesai">Penerimaan selesai</option>
                        </select>
                    </div>
                </div>

                <div class="return-table-wrap">
                    <table class="return-table">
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
                            $detailId = 'detail-kembali-' . $id;
                            $bolehMenerima = (bool) $pesanan['boleh_menerima'];
                            $dendaFinal = $pesanan['waktu_akhir_denda'] !== null;
                            ?>

                            <tr
                                data-pesanan
                                data-cari="<?= $escape(
                                    $pesanan['kode_booking'] . ' ' .
                                    $pesanan['nama_kontak']
                                ) ?>"
                                data-status="<?= $escape($pesanan['filter_status']) ?>"
                                data-detail="<?= $escape($detailId) ?>"
                            >
                                <td>
                                    <strong>
                                        <?= $escape($pesanan['kode_booking']) ?>
                                    </strong>
                                </td>

                                <td>
                                    <?= $escape($pesanan['nama_kontak']) ?>
                                </td>

                                <td>
                                    <?= $escape($formatTanggal(
                                        $pesanan['batas_kembali']
                                    )) ?>
                                </td>

                                <td>
                                    <?= (int) $pesanan['jumlah_diterima'] ?>
                                    dari
                                    <?= (int) $pesanan['jumlah_unit'] ?>
                                    diterima

                                    <span class="return-muted">
                                        <?= (int) $pesanan['jumlah_belum'] ?>
                                        belum kembali

                                        <?php if ($pesanan['jumlah_hilang'] > 0): ?>
                                            · <?= (int) $pesanan['jumlah_hilang'] ?>
                                            hilang
                                        <?php endif; ?>
                                    </span>
                                </td>

                                <td>
                                    <span class="return-badge <?= !$bolehMenerima ? 'ready' : '' ?>">
                                        <?= $escape($pesanan['label_status']) ?>
                                    </span>
                                </td>

                                <td>
                                    <button
                                        type="button"
                                        class="return-button"
                                        data-buka-detail="<?= $escape($detailId) ?>"
                                        aria-expanded="false"
                                        aria-controls="<?= $escape($detailId) ?>"
                                    >
                                        Detail
                                    </button>
                                </td>
                            </tr>

                            <tr id="<?= $escape($detailId) ?>" hidden>
                                <td colspan="6" class="return-detail-cell">
                                    <div class="return-detail">
                                        <h2>
                                            Rincian <?= $escape($pesanan['kode_booking']) ?>
                                        </h2>

                                        <div class="return-facts">
                                            <div class="return-fact">
                                                <span>Nomor telepon</span>
                                                <strong>
                                                    <?= $escape($pesanan['telepon_kontak']) ?>
                                                </strong>
                                            </div>

                                            <div class="return-fact">
                                                <span>Waktu pengambilan</span>
                                                <strong>
                                                    <?= $escape($formatTanggal(
                                                        $pesanan['diambil_pada']
                                                    )) ?>
                                                </strong>
                                            </div>

                                            <div class="return-fact">
                                                <span>
                                                    <?= $dendaFinal
                                                        ? 'Denda keterlambatan'
                                                        : 'Estimasi denda saat halaman dibuka' ?>
                                                </span>

                                                <strong>
                                                    <?= $rupiah((int) $pesanan['nominal_denda']) ?>
                                                </strong>

                                                <small class="return-muted">
                                                    <?= (int) $pesanan['hari_denda'] ?>
                                                    hari × Rp20.000 per pesanan
                                                </small>
                                            </div>
                                        </div>

                                        <?php if ($dendaFinal): ?>
                                            <p>
                                                Penghitungan keterlambatan berhenti pada
                                                <strong>
                                                    <?= $escape($formatTanggal(
                                                        $pesanan['waktu_akhir_denda']
                                                    )) ?>
                                                </strong>.
                                            </p>
                                        <?php endif; ?>

                                        <form
                                            action="proses_terima.php"
                                            method="post"
                                            class="return-form"
                                        >
                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= $escape($token) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="kode_booking"
                                                value="<?= $escape($pesanan['kode_booking']) ?>"
                                            >

                                            <?php if ($bolehMenerima): ?>
                                                <p>
                                                    Centang unit yang benar-benar sudah
                                                    diterima dan cocokkan kode unitnya.
                                                    Unit lain boleh dikembalikan menyusul.
                                                </p>
                                            <?php endif; ?>

                                            <ul class="return-units">
                                                <?php foreach ($daftarUnit as $unit): ?>
                                                    <?php
                                                    $statusUnit =
                                                        $unit['status_penerimaan']
                                                        ?? 'belum_kembali';

                                                    $bisaDicentang =
                                                        $bolehMenerima
                                                        && $statusUnit === 'belum_kembali'
                                                        && $unit['status_fisik'] === 'disewa'
                                                        && $unit['dilepas_pada'] === null;
                                                    ?>

                                                    <li class="return-unit">
                                                        <div>
                                                            <?php if ($bisaDicentang): ?>
                                                                <label>
                                                                    <input
                                                                        type="checkbox"
                                                                        name="alokasi[]"
                                                                        value="<?= (int) $unit['id_alokasi'] ?>"
                                                                        <?= !$jamLayanan ? 'disabled' : '' ?>
                                                                    >

                                                                    <span>
                                                                        <strong>
                                                                            <?= $escape($unit['kode_unit']) ?>
                                                                        </strong>
                                                                        ·
                                                                        <?= $escape($unit['nama_alat']) ?>
                                                                    </span>
                                                                </label>
                                                            <?php else: ?>
                                                                <strong>
                                                                    <?= $escape($unit['kode_unit']) ?>
                                                                </strong>
                                                                ·
                                                                <?= $escape($unit['nama_alat']) ?>
                                                            <?php endif; ?>

                                                            <?php if (!empty($unit['catatan'])): ?>
                                                                <div class="return-unit-note"><?= $escape($unit['catatan']) ?></div>
                                                            <?php endif; ?>
                                                        </div>

                                                        <div class="return-unit-state">
                                                            <?php if ($statusUnit === 'diterima'): ?>
                                                                Diterima
                                                                <span class="return-muted">
                                                                    <?= $escape($formatTanggal(
                                                                        $unit['diterima_pada']
                                                                    )) ?>
                                                                </span>
                                                            <?php elseif ($statusUnit === 'hilang'): ?>
                                                                Hilang dikonfirmasi
                                                                <span class="return-muted">
                                                                    <?= $escape($formatTanggal(
                                                                        $unit['hilang_dikonfirmasi_pada']
                                                                    )) ?>
                                                                </span>
                                                            <?php else: ?>
                                                                Belum kembali

                                                                <?php if (!$bisaDicentang && $bolehMenerima): ?>
                                                                    <span class="return-muted">
                                                                        Status unit perlu diperiksa.
                                                                    </span>
                                                                <?php endif; ?>
                                                            <?php endif; ?>
                                                        </div>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ul>

                                            <?php if ($daftarUnit === []): ?>
                                                <p>
                                                    Tidak ada alokasi unit pada pesanan ini.
                                                </p>
                                            <?php endif; ?>

                                            <?php if ($bolehMenerima): ?>
                                                <label
                                                    class="return-label"
                                                    for="catatan-<?= $id ?>"
                                                >
                                                    Catatan penerimaan (opsional)
                                                </label>

                                                <textarea
                                                    class="return-textarea"
                                                    id="catatan-<?= $id ?>"
                                                    name="catatan"
                                                    maxlength="1000"
                                                    placeholder="Catatan ini disimpan pada unit yang dicentang."
                                                ></textarea>

                                                <div class="return-submit">
                                                    <p>
                                                        Unit yang belum kembali tetap
                                                        terbuka. Konfirmasi kehilangan
                                                        dilakukan melalui menu
                                                        Kerusakan &amp; penggantian.
                                                    </p>

                                                    <button
                                                        type="submit"
                                                        class="return-button primary"
                                                        <?= !$jamLayanan ? 'disabled' : '' ?>
                                                    >
                                                        Simpan penerimaan
                                                    </button>
                                                </div>
                                            <?php endif; ?>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>

                        <?php if ($daftarPesanan === []): ?>
                            <tr>
                                <td colspan="6" class="return-empty">
                                    Belum ada pesanan yang sudah diambil
                                    atau sedang dalam proses pengembalian.
                                </td>
                            </tr>
                        <?php else: ?>
                            <tr id="hasil-kosong" hidden>
                                <td colspan="6" class="return-empty">
                                    Tidak ada pesanan yang cocok dengan pencarian.
                                </td>
                            </tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </main>

        <?php require $root . '/includes/admin/footer.php'; ?>
    </div>
</div>

<script>
(() => {
    const cari = document.getElementById('cari-pengembalian');
    const status = document.getElementById('status-pengembalian');
    const barisPesanan = document.querySelectorAll('[data-pesanan]');
    const hasilKosong = document.getElementById('hasil-kosong');

    function saringPesanan() {
        const kata = cari.value.trim().toLocaleLowerCase('id');
        const pilihan = status.value;
        let jumlahCocok = 0;

        barisPesanan.forEach(baris => {
            const cocokNama = baris.dataset.cari
                .toLocaleLowerCase('id')
                .includes(kata);

            const cocokStatus = pilihan === ''
                || baris.dataset.status === pilihan;

            const tampil = cocokNama && cocokStatus;

            baris.hidden = !tampil;

            const detail = document.getElementById(baris.dataset.detail);
            const tombol = baris.querySelector('[data-buka-detail]');

            detail.hidden = !tampil
                || tombol.getAttribute('aria-expanded') !== 'true';

            if (tampil) {
                jumlahCocok++;
            }
        });

        if (hasilKosong) {
            hasilKosong.hidden = jumlahCocok > 0;
        }
    }

    cari.addEventListener('input', saringPesanan);
    status.addEventListener('change', saringPesanan);

    document.querySelectorAll('[data-buka-detail]').forEach(tombol => {
        tombol.addEventListener('click', () => {
            const detail = document.getElementById(
                tombol.dataset.bukaDetail
            );

            const sedangTerbuka =
                tombol.getAttribute('aria-expanded') === 'true';

            tombol.setAttribute(
                'aria-expanded',
                sedangTerbuka ? 'false' : 'true'
            );

            tombol.textContent = sedangTerbuka ? 'Detail' : 'Tutup detail';
            detail.hidden = sedangTerbuka;
        });
    });

    document.querySelectorAll('.return-form').forEach(form => {
        form.addEventListener('submit', event => {
            const pilihan = form.querySelectorAll(
                'input[name="alokasi[]"]:checked'
            );

            if (pilihan.length === 0) {
                event.preventDefault();
                alert('Centang minimal satu unit yang sudah diterima.');
                return;
            }

            const setuju = confirm(
                `Catat penerimaan ${pilihan.length} unit yang dicentang? ` +
                'Pastikan kode unit sudah cocok dengan alat fisiknya.'
            );

            if (!setuju) {
                event.preventDefault();
                return;
            }

            const tombol = form.querySelector('button[type="submit"]');
            tombol.disabled = true;
            tombol.textContent = 'Menyimpan...';
        });
    });
})();
</script>
</body>
</html>