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

$kode = $_GET['kode'] ?? null;
$pesanan = null;
$daftarItem = [];
$unitPerItem = [];
$pesanHalaman = '';

if (!is_string($kode) || trim($kode) === '' || strlen($kode) > 40) {
    http_response_code(400);
    $pesanHalaman = 'Kode pesanan tidak valid. Pilih pesanan dari antrean.';
} else {
    $kode = trim($kode);

    $stmt = $koneksi->prepare("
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
            p.referensi_qris,
            p.nominal,
            p.dibayar_pada
        FROM reservasi AS r
        INNER JOIN pembayaran AS p
            ON p.id_reservasi = r.id_reservasi
        WHERE r.kode_booking = ?
          AND r.status_reservasi = 'menunggu_persetujuan'
          AND p.status_pembayaran = 'berhasil'
    ");
    $stmt->bind_param('s', $kode);
    $stmt->execute();
    $pesanan = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$pesanan) {
        http_response_code(404);
        $pesanHalaman = 'Pesanan tidak ditemukan dalam antrean persetujuan. '
            . 'Pesanan mungkin sudah diproses.';
    }
}

if ($pesanan) {
    $idReservasi = (int) $pesanan['id_reservasi'];

    // Nama item dan tarif mengikuti data pada saat pemesanan.
    $stmt = $koneksi->prepare("
        SELECT
            id_detail,
            id_paket,
            nama_item_saat_pesan,
            jumlah,
            tarif_harian_saat_pesan,
            subtotal
        FROM detail_reservasi
        WHERE id_reservasi = ?
        ORDER BY id_detail
    ");
    $stmt->bind_param('i', $idReservasi);
    $stmt->execute();
    $daftarItem = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // Untuk paket, tiap unit fisik ditampilkan di bawah paket yang memesannya.
    $stmt = $koneksi->prepare("
        SELECT
            au.id_detail,
            a.nama_alat,
            u.kode_unit
        FROM alokasi_unit AS au
        INNER JOIN unit_alat AS u ON u.id_unit = au.id_unit
        INNER JOIN alat AS a ON a.id_alat = u.id_alat
        WHERE au.id_reservasi = ?
          AND au.dilepas_pada IS NULL
        ORDER BY au.id_detail, a.nama_alat, u.kode_unit
    ");
    $stmt->bind_param('i', $idReservasi);
    $stmt->execute();

    $hasilUnit = $stmt->get_result();

    while ($unit = $hasilUnit->fetch_assoc()) {
        $unitPerItem[(int) $unit['id_detail']][] = $unit;
    }

    $stmt->close();

    // Tanggal mulai dan hari terakhir sewa sama-sama dihitung.
    $mulai = new DateTimeImmutable($pesanan['tanggal_mulai']);
    $akhir = new DateTimeImmutable($pesanan['tanggal_akhir']);
    $durasiHari = (int) $mulai->diff($akhir)->days + 1;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Detail Pesanan | CAMPORA</title>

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

        .detail-layout {
            display: flex;
            min-height: 100vh;
        }

        .detail-content {
            display: flex;
            flex: 1;
            flex-direction: column;
            min-width: 0;
        }

        .detail-main {
            flex: 1;
            width: 100%;
            max-width: 1500px;
            margin: 0 auto;
            padding: clamp(28px, 4vw, 64px) clamp(20px, 4vw, 64px) 88px;
        }

        .detail-kembali {
            display: inline-block;
            color: #81264f;
            font-weight: 700;
            text-underline-offset: 3px;
        }

        .detail-kembali:focus-visible {
            outline: 2px solid #90315f;
            outline-offset: 4px;
        }

        .detail-main h1 {
            margin: 18px 0 8px;
            font-size: clamp(32px, 3.2vw, 48px);
            line-height: 1.15;
        }

        .detail-identitas {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
            margin: 0 0 24px;
        }

        .detail-kode {
            color: #66564c;
            overflow-wrap: anywhere;
        }

        .detail-status {
            display: inline-block;
            padding: 5px 10px;
            border-radius: 999px;
            background: #faead1;
            color: #73480b;
            font-size: .86rem;
            font-weight: 700;
        }

        .detail-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(240px, 100%), 1fr));
            gap: 16px;
        }

        .detail-card {
            min-width: 0;
            padding: 22px;
            border: 1px solid #e8cdbb;
            border-radius: 20px;
            background: #fffaf5;
        }

        .detail-card h2 {
            margin: 0 0 16px;
            font-size: 1.2rem;
        }

        .detail-card dl {
            margin: 0;
        }

        .detail-card dt {
            margin-top: 12px;
            color: #66564c;
            font-size: .9rem;
        }

        .detail-card dd {
            margin: 3px 0 0;
            overflow-wrap: anywhere;
        }

        .detail-rincian {
            margin-top: 18px;
        }

        .detail-scroll {
            overflow-x: auto;
        }

        .detail-table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
        }

        .detail-table th,
        .detail-table td {
            padding: 12px;
            vertical-align: top;
            border-bottom: 1px solid #ead9cf;
        }

        .detail-table th {
            background: #f2e6da;
            font-size: .92rem;
            white-space: nowrap;
        }

        .detail-table small {
            display: block;
            margin-top: 4px;
            color: #66564c;
        }

        .detail-table ul {
            margin: 0;
            padding-left: 18px;
        }

        .detail-total {
            margin: 18px 0 0;
            text-align: right;
        }

        .detail-pesan {
            margin-top: 18px;
            line-height: 1.5;
        }

        @media (max-width: 760px) {
            .detail-layout {
                flex-direction: column;
            }

            .detail-main {
                padding: 24px 14px 80px;
            }

            .detail-card {
                padding: 16px;
            }
        }
    </style>
</head>
<body>
<div class="detail-layout">
    <?php require $root . '/includes/admin/sidebar.php'; ?>

    <div class="detail-content">
        <main class="detail-main">
            <a class="detail-kembali" href="index.php">← Kembali ke antrean</a>

            <h1>Detail pesanan</h1>

            <?php if ($pesanan === null): ?>
                <p class="detail-card detail-pesan">
                    <?= $escape($pesanHalaman) ?>
                </p>
            <?php else: ?>
                <div class="detail-identitas">
                    <strong class="detail-kode">
                        <?= $escape($pesanan['kode_booking']) ?>
                    </strong>
                    <span class="detail-status">Menunggu persetujuan</span>
                </div>

                <div class="detail-grid">
                    <section class="detail-card">
                        <h2>Kontak penyewa</h2>
                        <dl>
                            <dt>Nama penyewa</dt>
                            <dd><?= $escape($pesanan['nama_kontak']) ?></dd>

                            <dt>Email</dt>
                            <dd><?= $escape($pesanan['email_kontak']) ?></dd>

                            <dt>Nomor telepon</dt>
                            <dd><?= $escape($pesanan['telepon_kontak']) ?></dd>

                            <dt>Pesanan dibuat</dt>
                            <dd><?= $escape($tanggal($pesanan['dibuat_pada'], true)) ?> WIB</dd>
                        </dl>
                    </section>

                    <section class="detail-card">
                        <h2>Jadwal sewa</h2>
                        <dl>
                            <dt>Tanggal pengambilan</dt>
                            <dd><?= $escape($tanggal($pesanan['tanggal_mulai'])) ?></dd>

                            <dt>Hari terakhir sewa</dt>
                            <dd><?= $escape($tanggal($pesanan['tanggal_akhir'])) ?></dd>

                            <dt>Durasi sewa</dt>
                            <dd><?= $durasiHari ?> hari</dd>

                            <dt>Batas pengembalian</dt>
                            <dd><?= $escape($tanggal($pesanan['batas_kembali'], true)) ?> WIB</dd>
                        </dl>
                    </section>

                    <section class="detail-card">
                        <h2>Pembayaran</h2>
                        <dl>
                            <dt>Metode pembayaran</dt>
                            <dd>QRIS simulasi</dd>

                            <dt>Status pembayaran</dt>
                            <dd>Berhasil</dd>

                            <dt>Referensi pembayaran</dt>
                            <dd><?= $escape($pesanan['referensi_qris']) ?></dd>

                            <dt>Waktu pembayaran</dt>
                            <dd><?= $escape($tanggal($pesanan['dibayar_pada'], true)) ?> WIB</dd>

                            <dt>Total pembayaran</dt>
                            <dd><strong><?= $rupiah($pesanan['nominal']) ?></strong></dd>
                        </dl>
                    </section>
                </div>

                <section class="detail-card detail-rincian">
                    <h2>Rincian alat dan paket</h2>

                    <div class="detail-scroll">
                        <table class="detail-table">
                            <thead>
                                <tr>
                                    <th scope="col">Item pesanan</th>
                                    <th scope="col">Jumlah</th>
                                    <th scope="col">Tarif per hari</th>
                                    <th scope="col">Subtotal</th>
                                    <th scope="col">Unit yang disiapkan</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($daftarItem as $item): ?>
                                    <?php $unitItem = $unitPerItem[(int) $item['id_detail']] ?? []; ?>
                                    <tr>
                                        <td>
                                            <strong><?= $escape($item['nama_item_saat_pesan']) ?></strong>
                                            <small><?= $item['id_paket'] === null ? 'Alat' : 'Paket' ?></small>
                                        </td>
                                        <td><?= (int) $item['jumlah'] ?></td>
                                        <td><?= $rupiah($item['tarif_harian_saat_pesan']) ?></td>
                                        <td><?= $rupiah($item['subtotal']) ?></td>
                                        <td>
                                            <?php if ($unitItem): ?>
                                                <ul>
                                                    <?php foreach ($unitItem as $unit): ?>
                                                        <li>
                                                            <?= $escape($unit['nama_alat']) ?>
                                                            · <?= $escape($unit['kode_unit']) ?>
                                                        </li>
                                                    <?php endforeach; ?>
                                                </ul>
                                            <?php else: ?>
                                                Belum ada unit yang dialokasikan.
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>

                                <?php if (!$daftarItem): ?>
                                    <tr>
                                        <td colspan="5">Rincian item belum tersedia.</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <p class="detail-total">
                        Total sewa <strong><?= $rupiah($pesanan['total_sewa']) ?></strong>
                    </p>
                </section>
            <?php endif; ?>
        </main>

        <?php require $root . '/includes/admin/footer.php'; ?>
    </div>
</div>
</body>
</html>