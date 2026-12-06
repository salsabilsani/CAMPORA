<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

wajibRole($koneksi, ['admin']);

$escape = static function ($nilai): string {
    return htmlspecialchars((string) $nilai, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$rupiah = static function ($nilai): string {
    return 'Rp' . number_format((float) $nilai, 0, ',', '.');
};

$tanggal = static function (string $nilai, bool $denganJam = false): string {
    return (new DateTimeImmutable($nilai))->format(
        $denganJam ? 'd/m/Y H:i' : 'd/m/Y'
    );
};

$labelStatus = [
    'menunggu_persetujuan' => 'Menunggu persetujuan',
    'confirmed'            => 'Disetujui',
    'ditolak_admin'        => 'Ditolak admin',
    'cancelled'            => 'Dibatalkan',
    'diambil'              => 'Sudah diambil',
    'pengembalian'         => 'Proses pengembalian',
    'selesai'              => 'Selesai',
];

$labelSumberRefund = [
    'penolakan_admin' => 'Penolakan admin',
    'pembatalan_user' => 'Pembatalan penyewa',
];

// Satu baris per reservasi. Pembayaran dan refund masing-masing
// memiliki paling banyak satu catatan terkait pada skema CAMPORA.
$sqlTransaksi = "
    SELECT
        r.id_reservasi,
        r.kode_booking,
        r.nama_kontak,
        r.email_kontak,
        r.telepon_kontak,
        r.dibuat_pada,
        r.tanggal_mulai,
        r.tanggal_akhir,
        r.batas_kembali,
        r.total_sewa,
        r.status_reservasi,
        r.alasan_penolakan,
        r.diputuskan_pada,
        r.diambil_pada,
        admin.nama AS nama_admin,
        p.id_pembayaran,
        p.referensi_qris,
        p.nominal AS total_dibayar,
        p.dibayar_pada,
        f.id_refund,
        f.nominal AS total_refund,
        f.sumber_refund,
        f.diproses_pada AS waktu_refund
    FROM reservasi AS r
    LEFT JOIN pengguna AS admin
        ON admin.id_pengguna = r.diputuskan_oleh
    LEFT JOIN pembayaran AS p
        ON p.id_reservasi = r.id_reservasi
    LEFT JOIN refund AS f
        ON f.id_pembayaran = p.id_pembayaran
    ORDER BY r.dibuat_pada DESC, r.id_reservasi DESC
";

$daftarTransaksi = $koneksi->query($sqlTransaksi)->fetch_all(MYSQLI_ASSOC);

// Ambil nama dan tarif yang disimpan saat pemesanan agar riwayat
// tetap sesuai meskipun nama atau tarif katalog kemudian berubah.
$sqlItem = "
    SELECT
        id_reservasi,
        id_paket,
        nama_item_saat_pesan,
        jumlah,
        tarif_harian_saat_pesan,
        subtotal
    FROM detail_reservasi
    ORDER BY id_reservasi, id_detail
";

$itemPerReservasi = [];
$hasilItem = $koneksi->query($sqlItem);

while ($item = $hasilItem->fetch_assoc()) {
    $itemPerReservasi[(int) $item['id_reservasi']][] = $item;
}

$jumlahTransaksi = count($daftarTransaksi);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Transaksi Sewa | CAMPORA</title>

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

        .transaksi-layout {
            display: flex;
            min-height: 100vh;
        }

        .transaksi-content {
            display: flex;
            flex: 1;
            flex-direction: column;
            min-width: 0;
        }

        .transaksi-main {
            flex: 1;
            width: 100%;
            max-width: 1600px;
            margin: 0 auto;
            padding: clamp(32px, 5vw, 76px) clamp(20px, 4vw, 64px) 88px;
        }

        .transaksi-main h1 {
            margin: 0;
            font-size: clamp(32px, 3.2vw, 48px);
            line-height: 1.15;
        }

        .transaksi-ringkasan {
            margin: 10px 0 24px;
            color: #66564c;
        }

        .transaksi-panel {
            overflow: hidden;
            border: 1px solid #e8cdbb;
            border-radius: 20px;
            background: #fffaf5;
        }

        .transaksi-filter {
            display: grid;
            grid-template-columns: minmax(0, 2fr) minmax(180px, 1fr);
            gap: 16px;
            padding: 22px 24px;
        }

        .transaksi-filter label {
            display: block;
            margin-bottom: 8px;
            font-weight: 700;
        }

        .transaksi-filter input,
        .transaksi-filter select {
            width: 100%;
            min-height: 44px;
            padding: 10px 14px;
            border: 1px solid #ceab97;
            border-radius: 12px;
            background: #fffdf9;
            color: inherit;
            font: inherit;
        }

        .transaksi-main :focus-visible {
            outline: 2px solid #90315f;
            outline-offset: 2px;
        }

        .transaksi-scroll {
            overflow-x: auto;
        }

        .transaksi-tabel {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
        }

        .transaksi-tabel > thead > tr > th,
        .transaksi-tabel > tbody > tr > td {
            padding: 15px 16px;
            vertical-align: middle;
        }

        .transaksi-tabel > thead > tr > th {
            background: #f2e6da;
            color: #453b35;
            font-size: .92rem;
            white-space: nowrap;
        }

        .transaksi-tabel > tbody > tr > td {
            border-top: 1px solid #ead9cf;
        }

        .transaksi-kode,
        .transaksi-nominal {
            white-space: nowrap;
        }

        .transaksi-kecil {
            display: block;
            margin-top: 4px;
            color: #66564c;
            font-size: .85rem;
        }

        .transaksi-status {
            display: inline-block;
            border-radius: 999px;
            padding: 5px 10px;
            background: #ece5de;
            color: #594940;
            font-size: .84rem;
            font-weight: 700;
            white-space: nowrap;
        }

        .transaksi-status.menunggu_persetujuan {
            background: #faead1;
            color: #73480b;
        }

        .transaksi-status.confirmed,
        .transaksi-status.selesai {
            background: #e1efe7;
            color: #205841;
        }

        .transaksi-status.ditolak_admin,
        .transaksi-status.cancelled {
            background: #f9e0e5;
            color: #8d2745;
        }

        .transaksi-status.diambil,
        .transaksi-status.pengembalian {
            background: #e0edf8;
            color: #264f73;
        }

        .transaksi-detail-btn {
            padding: 8px 14px;
            border: 1px solid #ddbdcc;
            border-radius: 999px;
            background: #f3e4da;
            color: #81264f;
            font: inherit;
            font-size: .88rem;
            font-weight: 700;
            cursor: pointer;
        }

        .transaksi-detail-btn:hover,
        .transaksi-detail-btn[aria-expanded="true"] {
            background: #f8dce8;
        }

        .transaksi-rincian {
            background: #fcf5ee;
        }

        .transaksi-rincian-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
            gap: 20px;
            padding: 4px 0 16px;
        }

        .transaksi-rincian h2,
        .transaksi-rincian h3 {
            margin: 0 0 10px;
            font-size: 1rem;
        }

        .transaksi-rincian dl {
            margin: 0;
        }

        .transaksi-rincian dt {
            margin-top: 8px;
            color: #66564c;
            font-size: .85rem;
        }

        .transaksi-rincian dd {
            margin: 2px 0 0;
            overflow-wrap: anywhere;
        }

        .transaksi-item {
            margin: 0;
            padding-left: 20px;
            line-height: 1.6;
        }

        .transaksi-kosong {
            color: #66564c;
            text-align: center;
        }

        @media (max-width: 760px) {
            .transaksi-layout {
                flex-direction: column;
            }

            .transaksi-main {
                padding: 24px 14px 80px;
            }

            .transaksi-filter {
                grid-template-columns: 1fr;
                padding: 16px;
            }

            .transaksi-tabel > thead > tr > th,
            .transaksi-tabel > tbody > tr > td {
                padding: 12px;
            }
        }
    </style>
</head>
<body>
<div class="campora-admin-layout transaksi-layout">
    <?php require $root . '/includes/admin/sidebar.php'; ?>

    <div class="transaksi-content">
        <main class="transaksi-main">
            <h1>Transaksi sewa</h1>

            <p class="transaksi-ringkasan" id="ringkasan-transaksi" aria-live="polite">
                <?= $jumlahTransaksi ?> transaksi
            </p>

            <section class="transaksi-panel" aria-label="Daftar transaksi sewa">
                <div class="transaksi-filter">
                    <div>
                        <label for="cari-transaksi">Cari transaksi</label>
                        <input
                            type="search"
                            id="cari-transaksi"
                            placeholder="Kode pesanan atau nama penyewa"
                            aria-controls="tabel-transaksi"
                        >
                    </div>

                    <div>
                        <label for="status-transaksi">Status pesanan</label>
                        <select id="status-transaksi" aria-controls="tabel-transaksi">
                            <option value="">Semua status</option>

                            <?php foreach ($labelStatus as $nilai => $teks): ?>
                                <option value="<?= $escape($nilai) ?>">
                                    <?= $escape($teks) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="transaksi-scroll">
                    <table class="transaksi-tabel" id="tabel-transaksi">
                        <thead>
                            <tr>
                                <th scope="col">Kode pesanan</th>
                                <th scope="col">Nama penyewa</th>
                                <th scope="col">Pengambilan</th>
                                <th scope="col">Status pesanan</th>
                                <th scope="col">Pembayaran</th>
                                <th scope="col">Aksi</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($daftarTransaksi as $transaksi): ?>
                                <?php
                                $id = (int) $transaksi['id_reservasi'];
                                $status = $transaksi['status_reservasi'];
                                $adaPembayaran = $transaksi['id_pembayaran'] !== null;
                                $adaRefund = $transaksi['id_refund'] !== null;
                                $daftarItem = $itemPerReservasi[$id] ?? [];
                                ?>

                                <tr
                                    data-transaksi
                                    data-kode="<?= $escape($transaksi['kode_booking']) ?>"
                                    data-nama="<?= $escape($transaksi['nama_kontak']) ?>"
                                    data-status="<?= $escape($status) ?>"
                                >
                                    <td>
                                        <strong class="transaksi-kode">
                                            <?= $escape($transaksi['kode_booking']) ?>
                                        </strong>
                                        <span class="transaksi-kecil">
                                            <?= $escape($tanggal($transaksi['dibuat_pada'], true)) ?>
                                        </span>
                                    </td>

                                    <td><?= $escape($transaksi['nama_kontak']) ?></td>

                                    <td><?= $escape($tanggal($transaksi['tanggal_mulai'])) ?></td>

                                    <td>
                                        <span class="transaksi-status <?= $escape($status) ?>">
                                            <?= $escape($labelStatus[$status] ?? $status) ?>
                                        </span>
                                    </td>

                                    <td class="transaksi-nominal">
                                        <?php if ($adaPembayaran): ?>
                                            <?= $rupiah($transaksi['total_dibayar']) ?>

                                            <?php if ($adaRefund): ?>
                                                <span class="transaksi-kecil">
                                                    Refund <?= $rupiah($transaksi['total_refund']) ?>
                                                </span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            Belum dibayar
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <button
                                            type="button"
                                            class="transaksi-detail-btn"
                                            aria-expanded="false"
                                            aria-controls="rincian-<?= $id ?>"
                                            aria-label="Detail pesanan <?= $escape($transaksi['kode_booking']) ?>"
                                        >Detail</button>
                                    </td>
                                </tr>

                                <tr id="rincian-<?= $id ?>" class="transaksi-rincian" hidden>
                                    <td colspan="6">
                                        <h2>
                                            Rincian <?= $escape($transaksi['kode_booking']) ?>
                                        </h2>

                                        <div class="transaksi-rincian-grid">
                                            <dl>
                                                <dt>Email penyewa</dt>
                                                <dd><?= $escape($transaksi['email_kontak']) ?></dd>

                                                <dt>Nomor telepon</dt>
                                                <dd><?= $escape($transaksi['telepon_kontak']) ?></dd>

                                                <dt>Periode sewa</dt>
                                                <dd>
                                                    <?= $escape($tanggal($transaksi['tanggal_mulai'])) ?>
                                                    –
                                                    <?= $escape($tanggal($transaksi['tanggal_akhir'])) ?>
                                                </dd>

                                                <dt>Batas pengembalian</dt>
                                                <dd>
                                                    <?= $escape($tanggal($transaksi['batas_kembali'], true)) ?> WIB
                                                </dd>

                                                <?php if ($transaksi['diambil_pada'] !== null): ?>
                                                    <dt>Waktu pengambilan aktual</dt>
                                                    <dd>
                                                        <?= $escape($tanggal($transaksi['diambil_pada'], true)) ?> WIB
                                                    </dd>
                                                <?php endif; ?>
                                            </dl>

                                            <dl>
                                                <dt>Total sewa</dt>
                                                <dd><?= $rupiah($transaksi['total_sewa']) ?></dd>

                                                <?php if ($adaPembayaran): ?>
                                                    <dt>Dibayar melalui QRIS</dt>
                                                    <dd><?= $rupiah($transaksi['total_dibayar']) ?></dd>

                                                    <dt>Referensi pembayaran</dt>
                                                    <dd><?= $escape($transaksi['referensi_qris']) ?></dd>

                                                    <dt>Waktu pembayaran</dt>
                                                    <dd>
                                                        <?= $escape($tanggal($transaksi['dibayar_pada'], true)) ?> WIB
                                                    </dd>
                                                <?php else: ?>
                                                    <dt>Pembayaran</dt>
                                                    <dd>Belum tercatat</dd>
                                                <?php endif; ?>
                                            </dl>

                                            <?php if ($transaksi['diputuskan_pada'] !== null || $adaRefund): ?>
                                                <dl>
                                                    <?php if ($transaksi['diputuskan_pada'] !== null): ?>
                                                        <dt>Diputuskan oleh</dt>
                                                        <dd><?= $escape($transaksi['nama_admin'] ?? '—') ?></dd>

                                                        <dt>Waktu keputusan</dt>
                                                        <dd>
                                                            <?= $escape($tanggal($transaksi['diputuskan_pada'], true)) ?> WIB
                                                        </dd>
                                                    <?php endif; ?>

                                                    <?php if ($transaksi['alasan_penolakan'] !== null): ?>
                                                        <dt>Alasan penolakan</dt>
                                                        <dd><?= $escape($transaksi['alasan_penolakan']) ?></dd>
                                                    <?php endif; ?>

                                                    <?php if ($adaRefund): ?>
                                                        <dt>Jumlah refund</dt>
                                                        <dd><?= $rupiah($transaksi['total_refund']) ?></dd>

                                                        <dt>Sumber refund</dt>
                                                        <dd>
                                                            <?= $escape(
                                                                $labelSumberRefund[$transaksi['sumber_refund']]
                                                                ?? $transaksi['sumber_refund']
                                                            ) ?>
                                                        </dd>

                                                        <dt>Waktu refund</dt>
                                                        <dd>
                                                            <?= $escape($tanggal($transaksi['waktu_refund'], true)) ?> WIB
                                                        </dd>
                                                    <?php endif; ?>
                                                </dl>
                                            <?php endif; ?>
                                        </div>

                                        <h3>Alat dan paket yang dipesan</h3>

                                        <?php if ($daftarItem): ?>
                                            <ul class="transaksi-item">
                                                <?php foreach ($daftarItem as $item): ?>
                                                    <li>
                                                        <?= $escape($item['nama_item_saat_pesan']) ?>
                                                        <?= $item['id_paket'] !== null ? '(paket)' : '' ?>
                                                        × <?= (int) $item['jumlah'] ?>
                                                        · <?= $rupiah($item['tarif_harian_saat_pesan']) ?>/hari
                                                        · Subtotal <?= $rupiah($item['subtotal']) ?>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php else: ?>
                                            <p>Rincian item belum tersedia.</p>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>

                            <tr id="transaksi-kosong" <?= $jumlahTransaksi > 0 ? 'hidden' : '' ?>>
                                <td colspan="6" class="transaksi-kosong">
                                    <?= $jumlahTransaksi > 0
                                        ? 'Tidak ada transaksi yang cocok dengan pencarian dan status yang dipilih.'
                                        : 'Belum ada transaksi sewa.' ?>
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
        const tabel = document.getElementById('tabel-transaksi');
        const kolomCari = document.getElementById('cari-transaksi');
        const pilihanStatus = document.getElementById('status-transaksi');
        const ringkasan = document.getElementById('ringkasan-transaksi');
        const pesanKosong = document.getElementById('transaksi-kosong');
        const daftarBaris = tabel.querySelectorAll('tr[data-transaksi]');

        function tampilkanDetail(tombol, terbuka) {
            const rincian = document.getElementById(tombol.getAttribute('aria-controls'));
            const kode = tombol.closest('tr').dataset.kode;

            rincian.hidden = !terbuka;
            tombol.setAttribute('aria-expanded', String(terbuka));
            tombol.textContent = terbuka ? 'Tutup' : 'Detail';
            tombol.setAttribute(
                'aria-label',
                terbuka ? `Tutup detail pesanan ${kode}` : `Detail pesanan ${kode}`
            );
        }

        function terapkanFilter() {
            const kataKunci = kolomCari.value.trim().toLocaleLowerCase('id');
            const status = pilihanStatus.value;
            let jumlahTampil = 0;

            for (const baris of daftarBaris) {
                const pencarian = `${baris.dataset.kode} ${baris.dataset.nama}`;
                const cocokNama = pencarian.toLocaleLowerCase('id').includes(kataKunci);
                const cocokStatus = status === '' || baris.dataset.status === status;
                const tampil = cocokNama && cocokStatus;

                baris.hidden = !tampil;

                if (tampil) {
                    jumlahTampil++;
                } else {
                    tampilkanDetail(baris.querySelector('.transaksi-detail-btn'), false);
                }
            }

            pesanKosong.hidden = jumlahTampil > 0;
            ringkasan.textContent = kataKunci || status
                ? `${jumlahTampil} dari ${daftarBaris.length} transaksi`
                : `${daftarBaris.length} transaksi`;
        }

        kolomCari.addEventListener('input', terapkanFilter);
        pilihanStatus.addEventListener('change', terapkanFilter);

        tabel.addEventListener('click', (event) => {
            const tombol = event.target.closest('.transaksi-detail-btn');

            if (tombol) {
                tampilkanDetail(tombol, tombol.getAttribute('aria-expanded') !== 'true');
            }
        });
    })();
</script>
</body>
</html>