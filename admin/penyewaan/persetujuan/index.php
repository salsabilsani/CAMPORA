<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

wajibRole($koneksi, ['admin']);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (empty($_SESSION['csrf_persetujuan'])) {
    $_SESSION['csrf_persetujuan'] = bin2hex(random_bytes(32));
}

$escape = static function ($nilai): string {
    return htmlspecialchars((string) $nilai, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$formatTanggal = static function (string $nilai, bool $denganJam = false): string {
    return (new DateTimeImmutable($nilai))->format(
        $denganJam ? 'd/m/Y H:i' : 'd/m/Y'
    );
};

$formatRupiah = static function ($nilai): string {
    return 'Rp' . number_format((float) $nilai, 0, ',', '.');
};

$sql = "
    SELECT
        r.kode_booking,
        r.nama_kontak,
        r.tanggal_mulai,
        r.batas_kembali,
        p.nominal AS total_pembayaran
    FROM reservasi AS r
    INNER JOIN pembayaran AS p
        ON p.id_reservasi = r.id_reservasi
    WHERE r.status_reservasi = 'menunggu_persetujuan'
      AND p.status_pembayaran = 'berhasil'
    ORDER BY
        r.tanggal_mulai ASC,
        p.dibayar_pada ASC,
        r.id_reservasi ASC
";

$daftarPesanan = $koneksi->query($sql)->fetch_all(MYSQLI_ASSOC);
$jumlahAntrean = count($daftarPesanan);

$prosesSetujuiSiap = is_file(__DIR__ . '/proses_setujui.php');
$prosesTolakSiap = is_file(__DIR__ . '/proses_tolak.php');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Persetujuan Pesanan | CAMPORA</title>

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

        .approval-layout {
            display: flex;
            min-height: 100vh;
        }

        .approval-content {
            display: flex;
            flex: 1;
            flex-direction: column;
            min-width: 0;
        }

        .approval-main {
            flex: 1;
            width: 100%;
            max-width: 1600px;
            margin: 0 auto;
            padding: clamp(32px, 5vw, 76px) clamp(20px, 4vw, 64px) 88px;
        }

        .approval-main h1 {
            margin: 0;
            font-size: clamp(32px, 3.2vw, 48px);
            line-height: 1.15;
        }

        .approval-summary {
            margin: 10px 0 24px;
            color: #66564c;
        }

        .approval-panel,
        .approval-dialog {
            background: #fffaf5;
            border: 1px solid #e8cdbb;
            border-radius: 20px;
        }

        .approval-panel {
            overflow: hidden;
        }

        .approval-search {
            padding: 22px 24px;
        }

        .approval-search label,
        .approval-dialog label {
            display: block;
            margin-bottom: 8px;
            font-weight: 700;
        }

        .approval-search input,
        .approval-dialog textarea {
            width: 100%;
            padding: 10px 14px;
            border: 1px solid #ceab97;
            border-radius: 12px;
            background: #fffdf9;
            color: inherit;
            font: inherit;
        }

        .approval-search input {
            max-width: 540px;
            min-height: 44px;
        }

        .approval-dialog textarea {
            min-height: 90px;
            resize: vertical;
        }

        .approval-main :focus-visible,
        .approval-dialog :focus-visible {
            outline: 2px solid #90315f;
            outline-offset: 2px;
        }

        .approval-table-wrap {
            overflow-x: auto;
        }

        .approval-table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
        }

        .approval-table th,
        .approval-table td {
            padding: 16px;
            vertical-align: middle;
        }

        .approval-table th {
            background: #f2e6da;
            font-size: .92rem;
            white-space: nowrap;
        }

        .approval-table td {
            border-top: 1px solid #ead9cf;
        }

        .approval-table .approval-empty {
            padding: 30px 20px;
            text-align: center;
            color: #66564c;
        }

        .approval-actions,
        .approval-dialog-actions {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .approval-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 8px 12px;
            border: 1px solid #ddbdcc;
            border-radius: 999px;
            background: #f3e4da;
            color: #81264f;
            font: inherit;
            font-size: .88rem;
            font-weight: 700;
            white-space: nowrap;
            text-decoration: none;
            cursor: pointer;
        }

        .approval-btn:hover {
            background: #f8dce8;
        }

        .approval-btn.setujui {
            border-color: #a9cdbb;
            background: #e4f1e9;
            color: #205841;
        }

        .approval-btn.setujui:hover {
            background: #cfe8d9;
        }

            .approval-btn.tolak {
            background: #b42332;
            border-color: #b42332;
            color: #ffffff;
        }

        .approval-btn.tolak:hover,
        .approval-btn.tolak:focus-visible {
            background: #911c29;
            border-color: #911c29;
            color: #ffffff;
        }

        .approval-dialog {
            width: min(460px, calc(100% - 32px));
            max-height: calc(100vh - 48px);
            padding: 26px;
            color: #172636;
            box-shadow: 0 16px 48px rgb(23 38 54 / 18%);
        }

        .approval-dialog::backdrop {
            background: rgb(18 29 40 / 46%);
        }

        .approval-dialog h2 {
            margin: 0 0 12px;
            font-size: 1.45rem;
        }

        .approval-dialog p {
            margin: 0 0 16px;
            line-height: 1.5;
            overflow-wrap: anywhere;
        }

        .approval-dialog .approval-info {
            margin-top: 14px;
            color: #66564c;
            font-size: .92rem;
        }

        .approval-dialog-actions {
            justify-content: flex-end;
            flex-wrap: wrap;
            margin-top: 20px;
        }

        @media (max-width: 760px) {
            .approval-layout {
                flex-direction: column;
            }

            .approval-main {
                padding: 24px 14px 80px;
            }

            .approval-table th,
            .approval-table td {
                padding: 12px;
            }
        }
    </style>
</head>
<body>
<div class="campora-admin-layout approval-layout">
    <?php require $root . '/includes/admin/sidebar.php'; ?>

    <div class="approval-content">
        <main class="approval-main">
            <h1>Persetujuan pesanan</h1>

            <p class="approval-summary">
                <?= $jumlahAntrean ?> pesanan menunggu persetujuan
            </p>

            <section class="approval-panel" aria-label="Antrean persetujuan pesanan">
                <div class="approval-search">
                    <label for="cari-pesanan">Cari pesanan</label>
                    <input
                        type="search"
                        id="cari-pesanan"
                        placeholder="Kode pesanan atau nama penyewa"
                        aria-controls="tabel-pesanan"
                    >
                </div>

                <div class="approval-table-wrap">
                    <table class="approval-table" id="tabel-pesanan">
                        <thead>
                            <tr>
                                <th scope="col">Kode pesanan</th>
                                <th scope="col">Nama penyewa</th>
                                <th scope="col">Tanggal pengambilan</th>
                                <th scope="col">Batas pengembalian</th>
                                <th scope="col">Total pembayaran</th>
                                <th scope="col">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($daftarPesanan as $pesanan): ?>
                                <tr
                                    data-kode="<?= $escape($pesanan['kode_booking']) ?>"
                                    data-nama="<?= $escape($pesanan['nama_kontak']) ?>"
                                    data-total="<?= $escape($formatRupiah($pesanan['total_pembayaran'])) ?>"
                                >
                                    <td>
                                        <strong><?= $escape($pesanan['kode_booking']) ?></strong>
                                    </td>
                                    <td><?= $escape($pesanan['nama_kontak']) ?></td>
                                    <td><?= $escape($formatTanggal($pesanan['tanggal_mulai'])) ?></td>
                                    <td><?= $escape($formatTanggal($pesanan['batas_kembali'], true)) ?></td>
                                    <td><?= $escape($formatRupiah($pesanan['total_pembayaran'])) ?></td>
                                    <td>
                                        <div class="approval-actions">
                                            <a
                                                class="approval-btn"
                                                href="detail.php?kode=<?= rawurlencode($pesanan['kode_booking']) ?>"
                                                aria-label="Detail pesanan <?= $escape($pesanan['kode_booking']) ?>"
                                            >Detail</a>

                                            <button
                                                type="button"
                                                class="approval-btn setujui"
                                                data-aksi="setujui"
                                                aria-haspopup="dialog"
                                            >Setujui</button>

                                            <button
                                                type="button"
                                                class="approval-btn tolak"
                                                data-aksi="tolak"
                                                aria-haspopup="dialog"
                                            >Tolak</button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>

                            <?php if ($jumlahAntrean === 0): ?>
                                <tr>
                                    <td colspan="6" class="approval-empty">
                                        Belum ada pesanan yang menunggu persetujuan.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <tr id="pencarian-kosong" hidden>
                                    <td colspan="6" class="approval-empty">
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

<dialog class="approval-dialog" id="dialog-setujui" aria-labelledby="judul-setujui">
    <h2 id="judul-setujui">Setujui pesanan?</h2>

    <p>
        Pesanan <strong data-info="kode"></strong> atas nama
        <strong data-info="nama"></strong> akan disetujui untuk pengambilan.
    </p>

    <form action="proses_setujui.php" method="post">
        <input type="hidden" name="kode_booking" value="">
        <input
            type="hidden"
            name="csrf_token"
            value="<?= $escape($_SESSION['csrf_persetujuan']) ?>"
        >

        <?php if (!$prosesSetujuiSiap): ?>
            <p class="approval-info">Proses persetujuan belum tersedia.</p>
        <?php endif; ?>

        <div class="approval-dialog-actions">
            <button type="button" class="approval-btn" data-tutup autofocus>
                <?= $prosesSetujuiSiap ? 'Batal' : 'Tutup' ?>
            </button>

            <?php if ($prosesSetujuiSiap): ?>
                <button type="submit" class="approval-btn setujui">
                    Ya, setujui pesanan
                </button>
            <?php endif; ?>
        </div>
    </form>
</dialog>

<dialog class="approval-dialog" id="dialog-tolak" aria-labelledby="judul-tolak">
    <h2 id="judul-tolak">Tolak pesanan?</h2>

    <p>
        Pesanan <strong data-info="kode"></strong> atas nama
        <strong data-info="nama"></strong> akan ditolak.
        Unit yang dipesan akan dilepas dan refund simulasi penuh sebesar
        <strong data-info="total"></strong> akan dicatat.
    </p>

    <form action="proses_tolak.php" method="post">
        <input type="hidden" name="kode_booking" value="">
        <input
            type="hidden"
            name="csrf_token"
            value="<?= $escape($_SESSION['csrf_persetujuan']) ?>"
        >

        <label for="alasan-penolakan">Alasan penolakan</label>
        <textarea
            id="alasan-penolakan"
            name="alasan_penolakan"
            rows="3"
            required
        ></textarea>

        <?php if (!$prosesTolakSiap): ?>
            <p class="approval-info">Proses penolakan dan refund belum tersedia.</p>
        <?php endif; ?>

        <div class="approval-dialog-actions">
            <button type="button" class="approval-btn" data-tutup>
                <?= $prosesTolakSiap ? 'Batal' : 'Tutup' ?>
            </button>

            <?php if ($prosesTolakSiap): ?>
                <button type="submit" class="approval-btn tolak">
                    Ya, tolak dan refund
                </button>
            <?php endif; ?>
        </div>
    </form>
</dialog>

<script>
    (() => {
        const tabel = document.getElementById('tabel-pesanan');
        const kolomCari = document.getElementById('cari-pesanan');
        const barisPesanan = tabel.querySelectorAll('tbody tr[data-kode]');
        const pencarianKosong = document.getElementById('pencarian-kosong');

        kolomCari.addEventListener('input', () => {
            const kataKunci = kolomCari.value.trim().toLocaleLowerCase('id');
            let jumlahCocok = 0;

            for (const baris of barisPesanan) {
                const teks = `${baris.dataset.kode} ${baris.dataset.nama}`;
                const cocok = teks.toLocaleLowerCase('id').includes(kataKunci);

                baris.hidden = !cocok;

                if (cocok) {
                    jumlahCocok++;
                }
            }

            if (pencarianKosong) {
                pencarianKosong.hidden = jumlahCocok > 0;
            }
        });

        tabel.addEventListener('click', (event) => {
            const tombol = event.target.closest('button[data-aksi]');

            if (!tombol) {
                return;
            }

            const baris = tombol.closest('tr[data-kode]');
            const dialog = document.getElementById(`dialog-${tombol.dataset.aksi}`);
            const form = dialog.querySelector('form');

            form.reset();
            form.elements.kode_booking.value = baris.dataset.kode;

            for (const elemen of dialog.querySelectorAll('[data-info]')) {
                elemen.textContent = baris.dataset[elemen.dataset.info];
            }

            dialog.showModal();
        });

        for (const tombol of document.querySelectorAll('.approval-dialog [data-tutup]')) {
            tombol.addEventListener('click', () => {
                tombol.closest('dialog').close();
            });
        }
    })();
</script>
</body>
</html>