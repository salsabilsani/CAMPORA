<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

wajibRole($koneksi, ['admin']);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if (
    !isset($_SESSION['csrf_pengambilan'])
    || !is_string($_SESSION['csrf_pengambilan'])
    || $_SESSION['csrf_pengambilan'] === ''
) {
    $_SESSION['csrf_pengambilan'] = bin2hex(random_bytes(32));
}

$escape = static function ($nilai): string {
    return htmlspecialchars(
        (string) $nilai,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
};

$tanggal = static function (
    string $nilai,
    bool $denganJam = false
): string {
    return (new DateTimeImmutable($nilai))->format(
        $denganJam ? 'd/m/Y H:i' : 'd/m/Y'
    );
};

$sekarang = new DateTimeImmutable('now');
$hariIni = $sekarang->format('Y-m-d');
$jamSekarang = $sekarang->format('H:i:s');

$dalamJamLayanan =
    $jamSekarang >= '06:00:00'
    && $jamSekarang <= '23:00:00';

$prosesTersedia = is_file(__DIR__ . '/proses_serahkan.php');

$sqlPesanan = "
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
        ) AS pembatalan_pending
    FROM reservasi AS r
    WHERE r.status_reservasi = 'confirmed'
      AND r.diambil_pada IS NULL
    ORDER BY r.tanggal_mulai ASC, r.id_reservasi ASC
";

$daftarPesanan = $koneksi
    ->query($sqlPesanan)
    ->fetch_all(MYSQLI_ASSOC);

$sqlRincian = "
    SELECT
        d.id_reservasi,
        d.id_detail,
        d.id_paket,
        d.nama_item_saat_pesan,
        d.jumlah,
        u.id_unit,
        u.kode_unit,
        u.status_fisik,
        u.dinonaktifkan_pada,
        a.nama_alat
    FROM detail_reservasi AS d
    INNER JOIN reservasi AS r
        ON r.id_reservasi = d.id_reservasi
    LEFT JOIN alokasi_unit AS au
        ON au.id_reservasi = d.id_reservasi
       AND au.id_detail = d.id_detail
       AND au.dilepas_pada IS NULL
    LEFT JOIN unit_alat AS u
        ON u.id_unit = au.id_unit
    LEFT JOIN alat AS a
        ON a.id_alat = u.id_alat
    WHERE r.status_reservasi = 'confirmed'
      AND r.diambil_pada IS NULL
    ORDER BY d.id_reservasi, d.id_detail, a.nama_alat, u.kode_unit
";

$rincianPerPesanan = [];
$hasilRincian = $koneksi->query($sqlRincian);

while ($baris = $hasilRincian->fetch_assoc()) {
    $idPesanan = (int) $baris['id_reservasi'];
    $idDetail = (int) $baris['id_detail'];

    if (!isset($rincianPerPesanan[$idPesanan][$idDetail])) {
        $rincianPerPesanan[$idPesanan][$idDetail] = [
            'nama' => $baris['nama_item_saat_pesan'],
            'jumlah' => (int) $baris['jumlah'],
            'paket' => $baris['id_paket'] !== null,
            'unit' => [],
        ];
    }

    if ($baris['id_unit'] !== null) {
        $rincianPerPesanan[$idPesanan][$idDetail]['unit'][] = [
            'id' => (int) $baris['id_unit'],
            'kode' => $baris['kode_unit'],
            'nama' => $baris['nama_alat'],
            'kondisi' => $baris['status_fisik'],
            'aktif' => $baris['dinonaktifkan_pada'] === null,
        ];
    }
}

$hasilRincian->free();

$jumlahPesanan = count($daftarPesanan);
$jumlahDitahan = 0;

foreach ($daftarPesanan as $pesanan) {
    if ((int) $pesanan['pembatalan_pending'] === 1) {
        $jumlahDitahan++;
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Pengambilan Alat | CAMPORA</title>

    <style>
        * { box-sizing: border-box; }
        [hidden] { display: none !important; }

        body {
            margin: 0;
            background: #f5efe9;
            color: #172636;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .ambil-layout {
            display: flex;
            min-height: 100vh;
        }

        .ambil-content {
            display: flex;
            flex: 1;
            flex-direction: column;
            min-width: 0;
        }

        .ambil-main {
            flex: 1;
            width: 100%;
            max-width: 1600px;
            margin: 0 auto;
            padding: clamp(32px, 5vw, 76px)
                     clamp(20px, 4vw, 64px) 88px;
        }

        .ambil-main h1 {
            margin: 0;
            font-size: clamp(32px, 3.2vw, 48px);
            line-height: 1.15;
        }

        .ambil-ringkasan {
            margin: 10px 0 24px;
            color: #66564c;
        }

        .ambil-panel,
        .ambil-dialog {
            background: #fffaf5;
            border: 1px solid #e8cdbb;
            border-radius: 20px;
        }

        .ambil-panel { overflow: hidden; }

        .ambil-filter {
            display: grid;
            grid-template-columns: minmax(0, 2fr) minmax(200px, 1fr);
            gap: 16px;
            padding: 22px 24px;
        }

        .ambil-filter label {
            display: block;
            margin-bottom: 8px;
            font-weight: 700;
        }

        .ambil-filter input,
        .ambil-filter select {
            width: 100%;
            min-height: 44px;
            padding: 10px 14px;
            border: 1px solid #ceab97;
            border-radius: 12px;
            background: #fffdf9;
            color: inherit;
            font: inherit;
        }

        .ambil-main :focus-visible {
            outline: 2px solid #90315f;
            outline-offset: 3px;
        }

        .ambil-scroll { overflow-x: auto; }

        .ambil-tabel {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
        }

        .ambil-tabel th,
        .ambil-tabel td {
            padding: 15px 16px;
            vertical-align: middle;
        }

        .ambil-tabel th {
            background: #f2e6da;
            font-size: .92rem;
            white-space: nowrap;
        }

        .ambil-tabel td {
            border-top: 1px solid #ead9cf;
        }

        .ambil-kode { white-space: nowrap; }

        .ambil-catatan {
            display: block;
            margin-top: 5px;
            color: #66564c;
            font-size: .86rem;
            line-height: 1.5;
        }

        .ambil-aksi {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }

        .ambil-btn {
            padding: 8px 14px;
            border: 1px solid #ddbdcc;
            border-radius: 999px;
            background: #f3e4da;
            color: #81264f;
            font: inherit;
            font-size: .88rem;
            font-weight: 700;
            white-space: nowrap;
            cursor: pointer;
        }

        .ambil-btn:hover { background: #f8dce8; }

        .ambil-btn.utama {
            border-color: #e790af;
            background: #ff8db4;
            color: #262032;
        }

        .ambil-btn.utama:hover { background: #ff78a7; }

        .ambil-btn:disabled {
            opacity: .55;
            cursor: not-allowed;
        }

        .ambil-detail { background: #fcf5ee; }

        .ambil-detail h2,
        .ambil-dialog h2 {
            margin: 0 0 12px;
        }

        .ambil-detail h2 { font-size: 1.05rem; }

        .ambil-detail p,
        .ambil-dialog p {
            margin: 8px 0;
            line-height: 1.6;
        }

        .ambil-item {
            margin: 12px 0;
            padding-left: 20px;
            line-height: 1.6;
        }

        .ambil-item ul { padding-left: 20px; }

        .ambil-kosong {
            text-align: center;
            color: #66564c;
        }

        .ambil-dialog {
            width: min(540px, calc(100% - 32px));
            max-height: calc(100vh - 48px);
            padding: 24px;
            overflow-y: auto;
            color: #172636;
            box-shadow: 0 16px 48px rgb(23 38 54 / 18%);
        }

        .ambil-dialog::backdrop {
            background: rgb(18 29 40 / 46%);
        }

        .ambil-dialog fieldset {
            min-width: 0;
            margin: 18px 0;
            padding: 12px 16px;
            border: 1px solid #e8cdbb;
            border-radius: 14px;
        }

        .ambil-dialog legend { font-weight: 700; }

        .ambil-unit {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 8px 0;
        }

        .ambil-unit input {
            margin-top: 4px;
            accent-color: #81264f;
        }

        .ambil-info {
            padding: 12px 14px;
            border-radius: 12px;
            background: #f7ebdd;
            color: #674922;
            line-height: 1.6;
        }

        .ambil-pemberitahuan { margin-bottom: 18px; }

        .ambil-status {
            display: inline-block;
            margin-top: 8px;
            padding: 5px 9px;
            border-radius: 9px;
            background: #faeacf;
            color: #805017;
            font-size: .82rem;
            line-height: 1.45;
        }

        .ambil-dialog .ambil-aksi {
            justify-content: flex-end;
            margin-top: 18px;
        }

        @media (max-width: 760px) {
            .ambil-layout { flex-direction: column; }
            .ambil-main { padding: 24px 14px 80px; }

            .ambil-filter {
                grid-template-columns: 1fr;
                padding: 16px;
            }

            .ambil-tabel th,
            .ambil-tabel td {
                padding: 12px;
            }
        }
    </style>
</head>
<body>
<div class="campora-admin-layout ambil-layout">
    <?php require $root . '/includes/admin/sidebar.php'; ?>

    <div class="ambil-content">
        <main class="ambil-main">
            <h1>Pengambilan alat</h1>

            <p
                class="ambil-ringkasan"
                id="ringkasan-ambil"
                aria-live="polite"
            >
                <?= $jumlahPesanan ?> pesanan menunggu pengambilan
            </p>

            <?php if ($jumlahDitahan > 0): ?>
                <div class="ambil-info ambil-pemberitahuan">
                    <strong><?= $jumlahDitahan ?> pesanan ditahan sementara.</strong>
                    Pengajuan pembatalannya masih menunggu keputusan.
                    Detail pesanan tetap dapat dilihat.
                </div>
            <?php endif; ?>

            <section
                class="ambil-panel"
                aria-label="Daftar pengambilan alat"
            >
                <div class="ambil-filter">
                    <div>
                        <label for="cari-ambil">Cari pengambilan</label>
                        <input
                            type="search"
                            id="cari-ambil"
                            placeholder="Kode pesanan atau nama penyewa"
                            aria-controls="tabel-ambil"
                        >
                    </div>

                    <div>
                        <label for="filter-jadwal">Jadwal pengambilan</label>
                        <select
                            id="filter-jadwal"
                            aria-controls="tabel-ambil"
                        >
                            <option value="">Semua jadwal</option>
                            <option value="hari_ini">
                                Dalam masa sewa hari ini
                            </option>
                            <option value="mendatang">Mendatang</option>
                            <option value="lewat">Masa sewa berakhir</option>
                        </select>
                    </div>
                </div>

                <div class="ambil-scroll">
                    <table class="ambil-tabel" id="tabel-ambil">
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
                            $daftarItem = $rincianPerPesanan[$id] ?? [];
                            $pembatalanPending =
                                (int) $pesanan['pembatalan_pending'] === 1;

                            $jumlahUnit = 0;
                            $alokasiSiap = !empty($daftarItem);

                            foreach ($daftarItem as $item) {
                                $jumlahUnit += count($item['unit']);

                                if (
                                    empty($item['unit'])
                                    || (
                                        !$item['paket']
                                        && count($item['unit']) !== $item['jumlah']
                                    )
                                ) {
                                    $alokasiSiap = false;
                                }

                                foreach ($item['unit'] as $unit) {
                                    if (
                                        !$unit['aktif']
                                        || $unit['kondisi'] !== 'layak'
                                    ) {
                                        $alokasiSiap = false;
                                    }
                                }
                            }

                            $jadwal = 'hari_ini';
                            $keterangan = 'Dalam masa sewa';
                            $pesanWaktu = '';

                            if ($hariIni < $pesanan['tanggal_mulai']) {
                                $jadwal = 'mendatang';
                                $keterangan = 'Mendatang';
                                $pesanWaktu =
                                    'Pengambilan dibuka pada '
                                    . $tanggal($pesanan['tanggal_mulai'])
                                    . ' pukul 06.00 WIB.';
                            } elseif ($hariIni > $pesanan['tanggal_akhir']) {
                                $jadwal = 'lewat';
                                $keterangan = 'Masa sewa berakhir';
                                $pesanWaktu =
                                    'Masa sewa pesanan ini sudah berakhir.';
                            } elseif (!$dalamJamLayanan) {
                                $pesanWaktu =
                                    'Penyerahan alat dilayani pukul '
                                    . '06.00–23.00 WIB.';
                            }

                            $bolehKonfirmasi =
                                !$pembatalanPending
                                && $pesanWaktu === ''
                                && $alokasiSiap
                                && $prosesTersedia;
                            ?>

                            <tr
                                data-pesanan
                                data-kode="<?= $escape($pesanan['kode_booking']) ?>"
                                data-nama="<?= $escape($pesanan['nama_kontak']) ?>"
                                data-jadwal="<?= $escape($jadwal) ?>"
                            >
                                <td class="ambil-kode">
                                    <strong>
                                        <?= $escape($pesanan['kode_booking']) ?>
                                    </strong>
                                </td>

                                <td>
                                    <?= $escape($pesanan['nama_kontak']) ?>
                                </td>

                                <td>
                                    <?= $escape($tanggal($pesanan['tanggal_mulai'])) ?>
                                    <span class="ambil-catatan">
                                        <?= $escape($keterangan) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= $escape($tanggal($pesanan['batas_kembali'], true)) ?>
                                    WIB
                                </td>

                                <td><?= $jumlahUnit ?></td>

                                <td>
                                    <div class="ambil-aksi">
                                        <button
                                            type="button"
                                            class="ambil-btn"
                                            data-detail
                                            aria-expanded="false"
                                            aria-controls="rincian-<?= $id ?>"
                                        >Detail</button>

                                        <button
                                            type="button"
                                            class="ambil-btn utama"
                                            data-dialog="dialog-<?= $id ?>"
                                            aria-haspopup="dialog"
                                            <?= $pembatalanPending
                                                ? 'disabled aria-describedby="status-batal-' . $id . '"'
                                                : '' ?>
                                        >Serahkan alat</button>
                                    </div>

                                    <?php if ($pembatalanPending): ?>
                                        <span
                                            class="ambil-status"
                                            id="status-batal-<?= $id ?>"
                                        >
                                            Pembatalan menunggu keputusan
                                        </span>
                                    <?php endif; ?>

                                    <dialog
                                        class="ambil-dialog"
                                        id="dialog-<?= $id ?>"
                                        aria-labelledby="judul-dialog-<?= $id ?>"
                                    >
                                        <h2 id="judul-dialog-<?= $id ?>">
                                            Serahkan alat
                                        </h2>

                                        <p>
                                            <strong>
                                                <?= $escape($pesanan['kode_booking']) ?>
                                            </strong>
                                            · <?= $escape($pesanan['nama_kontak']) ?>
                                        </p>

                                        <p>
                                            Batas pengembalian
                                            <strong>
                                                <?= $escape($tanggal($pesanan['batas_kembali'], true)) ?>
                                                WIB
                                            </strong>
                                        </p>

                                        <form
                                            action="proses_serahkan.php"
                                            method="post"
                                            data-form-serahkan
                                        >
                                            <input
                                                type="hidden"
                                                name="kode_booking"
                                                value="<?= $escape($pesanan['kode_booking']) ?>"
                                            >
                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= $escape($_SESSION['csrf_pengambilan']) ?>"
                                            >

                                            <fieldset>
                                                <legend>Cocokkan unit fisik</legend>

                                                <?php foreach ($daftarItem as $item): ?>
                                                    <?php foreach ($item['unit'] as $unit): ?>
                                                        <label class="ambil-unit">
                                                            <input
                                                                type="checkbox"
                                                                name="unit[]"
                                                                value="<?= $unit['id'] ?>"
                                                                <?= $bolehKonfirmasi
                                                                    ? 'required'
                                                                    : 'disabled' ?>
                                                            >
                                                            <span>
                                                                <strong>
                                                                    <?= $escape($unit['kode']) ?>
                                                                </strong>
                                                                · <?= $escape($unit['nama']) ?>

                                                                <?php if (
                                                                    !$unit['aktif']
                                                                    || $unit['kondisi'] !== 'layak'
                                                                ): ?>
                                                                    <span class="ambil-catatan">
                                                                        <?= $unit['aktif']
                                                                            ? 'Aktif'
                                                                            : 'Nonaktif' ?>
                                                                        ·
                                                                        <?= $escape(str_replace(
                                                                            '_',
                                                                            ' ',
                                                                            $unit['kondisi']
                                                                        )) ?>
                                                                    </span>
                                                                <?php endif; ?>
                                                            </span>
                                                        </label>
                                                    <?php endforeach; ?>
                                                <?php endforeach; ?>

                                                <?php if ($jumlahUnit === 0): ?>
                                                    <p>Belum ada unit yang dialokasikan.</p>
                                                <?php endif; ?>
                                            </fieldset>

                                            <?php if ($pembatalanPending): ?>
                                                <p class="ambil-info">
                                                    Penyerahan ditahan karena pengajuan
                                                    pembatalan masih menunggu keputusan.
                                                    Proses pengajuannya melalui menu
                                                    Pembatalan & refund.
                                                </p>
                                            <?php endif; ?>

                                            <?php if ($pesanWaktu !== ''): ?>
                                                <p class="ambil-info">
                                                    <?= $escape($pesanWaktu) ?>
                                                </p>
                                            <?php endif; ?>

                                            <?php if (!$alokasiSiap): ?>
                                                <p class="ambil-info">
                                                    Periksa alokasi dan kondisi unit
                                                    sebelum penyerahan.
                                                </p>
                                            <?php endif; ?>

                                            <?php if (!$prosesTersedia): ?>
                                                <p class="ambil-info">
                                                    Penyerahan belum dapat diproses.
                                                    Hubungi pengelola aplikasi.
                                                </p>
                                            <?php endif; ?>

                                            <div class="ambil-aksi">
                                                <button
                                                    type="button"
                                                    class="ambil-btn"
                                                    data-tutup
                                                >Tutup</button>

                                                <?php if ($bolehKonfirmasi): ?>
                                                    <button
                                                        type="submit"
                                                        class="ambil-btn utama"
                                                    >
                                                        Konfirmasi penyerahan
                                                    </button>
                                                <?php endif; ?>
                                            </div>
                                        </form>
                                    </dialog>
                                </td>
                            </tr>

                            <tr
                                class="ambil-detail"
                                id="rincian-<?= $id ?>"
                                hidden
                            >
                                <td colspan="6">
                                    <h2>
                                        Rincian <?= $escape($pesanan['kode_booking']) ?>
                                    </h2>

                                    <?php if ($pembatalanPending): ?>
                                        <p class="ambil-info">
                                            Pengajuan pembatalan masih menunggu keputusan.
                                            Alokasi unit tetap tersimpan,
                                            tetapi alat belum boleh diserahkan.
                                        </p>
                                    <?php endif; ?>

                                    <p>
                                        Nomor telepon:
                                        <?= $escape($pesanan['telepon_kontak']) ?>
                                    </p>

                                    <p>
                                        Masa sewa:
                                        <?= $escape($tanggal($pesanan['tanggal_mulai'])) ?>
                                        –
                                        <?= $escape($tanggal($pesanan['tanggal_akhir'])) ?>
                                    </p>

                                    <?php if ($daftarItem): ?>
                                        <ul class="ambil-item">
                                            <?php foreach ($daftarItem as $item): ?>
                                                <li>
                                                    <strong>
                                                        <?= $escape($item['nama']) ?>
                                                    </strong>
                                                    × <?= $item['jumlah'] ?>

                                                    <?php if ($item['unit']): ?>
                                                        <ul>
                                                            <?php foreach ($item['unit'] as $unit): ?>
                                                                <li>
                                                                    <?= $escape($unit['nama']) ?>
                                                                    · <?= $escape($unit['kode']) ?>
                                                                </li>
                                                            <?php endforeach; ?>
                                                        </ul>
                                                    <?php else: ?>
                                                        <span class="ambil-catatan">
                                                            Belum ada unit yang dialokasikan.
                                                        </span>
                                                    <?php endif; ?>
                                                </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php else: ?>
                                        <p>Rincian item belum tersedia.</p>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>

                            <tr
                                id="ambil-kosong"
                                <?= $jumlahPesanan > 0 ? 'hidden' : '' ?>
                            >
                                <td colspan="6" class="ambil-kosong">
                                    <?= $jumlahPesanan > 0
                                        ? 'Tidak ada pengambilan yang cocok dengan pencarian dan jadwal.'
                                        : 'Belum ada pesanan yang menunggu pengambilan.' ?>
                                </td>
                            </tr>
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
    const tabel = document.getElementById('tabel-ambil');
    const cari = document.getElementById('cari-ambil');
    const filter = document.getElementById('filter-jadwal');
    const ringkasan = document.getElementById('ringkasan-ambil');
    const kosong = document.getElementById('ambil-kosong');
    const daftarBaris = tabel.querySelectorAll('tr[data-pesanan]');

    function ubahDetail(tombol, terbuka) {
        const rincian = document.getElementById(
            tombol.getAttribute('aria-controls')
        );

        rincian.hidden = !terbuka;
        tombol.setAttribute('aria-expanded', String(terbuka));
        tombol.textContent = terbuka ? 'Tutup detail' : 'Detail';
    }

    function terapkanFilter() {
        const kata = cari.value.trim().toLocaleLowerCase('id');
        let jumlah = 0;

        for (const baris of daftarBaris) {
            const identitas =
                `${baris.dataset.kode} ${baris.dataset.nama}`;

            const cocokKata = identitas
                .toLocaleLowerCase('id')
                .includes(kata);

            const cocokJadwal =
                !filter.value
                || baris.dataset.jadwal === filter.value;

            const tampil = cocokKata && cocokJadwal;
            baris.hidden = !tampil;

            if (tampil) {
                jumlah++;
            } else {
                ubahDetail(
                    baris.querySelector('[data-detail]'),
                    false
                );
            }
        }

        kosong.hidden = jumlah > 0;

        ringkasan.textContent = kata || filter.value
            ? `${jumlah} dari ${daftarBaris.length} pesanan`
            : `${jumlah} pesanan menunggu pengambilan`;
    }

    cari.addEventListener('input', terapkanFilter);
    filter.addEventListener('change', terapkanFilter);

    tabel.addEventListener('click', (event) => {
        const tombol = event.target.closest('button');

        if (!tombol || tombol.disabled) return;

        if (tombol.hasAttribute('data-detail')) {
            ubahDetail(
                tombol,
                tombol.getAttribute('aria-expanded') !== 'true'
            );
        } else if (tombol.hasAttribute('data-dialog')) {
            const dialog = document.getElementById(
                tombol.dataset.dialog
            );

            const form = dialog.querySelector('form');
            form.reset();

            const submit = form.querySelector('[type="submit"]');

            if (submit) {
                submit.disabled = false;
                submit.textContent = 'Konfirmasi penyerahan';
            }

            dialog.showModal();
        } else if (tombol.hasAttribute('data-tutup')) {
            tombol.closest('dialog').close();
        }
    });

    document.querySelectorAll('[data-form-serahkan]').forEach((form) => {
        form.addEventListener('submit', () => {
            const tombol = form.querySelector('[type="submit"]');

            if (tombol) {
                tombol.disabled = true;
                tombol.textContent = 'Memproses…';
            }
        });
    });

    window.addEventListener('pageshow', () => {
        document.querySelectorAll(
            '[data-form-serahkan] [type="submit"]'
        ).forEach((tombol) => {
            tombol.disabled = false;
            tombol.textContent = 'Konfirmasi penyerahan';
        });
    });
})();
</script>
</body>
</html>