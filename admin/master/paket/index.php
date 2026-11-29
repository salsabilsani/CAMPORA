<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

wajibRole($koneksi, ['admin']);

function teksPaket($nilai): string
{
    return htmlspecialchars((string) $nilai, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$tambahTersedia = is_file(__DIR__ . '/tambah.php');
$editTersedia = is_file(__DIR__ . '/edit.php');
$statusTersedia = is_file(__DIR__ . '/proses_status.php');
$hapusTersedia = is_file(__DIR__ . '/hapus.php');

$_SESSION['token_aksi_paket'] ??= bin2hex(random_bytes(32));
$token = $_SESSION['token_aksi_paket'];

$pesan = $_SESSION['pesan_paket'] ?? '';
$error = $_SESSION['error_paket'] ?? '';
$terhalang = $_SESSION['hapus_paket_terhalang'] ?? null;

unset(
    $_SESSION['pesan_paket'],
    $_SESSION['error_paket'],
    $_SESSION['hapus_paket_terhalang']
);

$daftarPaket = [];
$totalAktif = 0;
$gagalMemuat = false;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $hasil = $koneksi->query("
        SELECT
            p.id_paket,
            p.nama_paket,
            p.deskripsi,
            p.tarif_harian,
            p.aktif,
            d.id_alat,
            d.jumlah,
            a.nama_alat
        FROM paket AS p
        LEFT JOIN detail_paket AS d ON d.id_paket = p.id_paket
        LEFT JOIN alat AS a ON a.id_alat = d.id_alat
        ORDER BY p.nama_paket, p.id_paket, a.nama_alat, d.id_alat
    ");

    while ($baris = $hasil->fetch_assoc()) {
        $id = (int) $baris['id_paket'];

        if (!isset($daftarPaket[$id])) {
            $aktif = (int) $baris['aktif'] === 1;

            $daftarPaket[$id] = [
                'nama'      => $baris['nama_paket'],
                'deskripsi' => $baris['deskripsi'],
                'tarif'     => $baris['tarif_harian'],
                'aktif'     => $aktif,
                'isi'       => [],
            ];

            if ($aktif) {
                $totalAktif++;
            }
        }

        if ($baris['id_alat'] !== null) {
            $daftarPaket[$id]['isi'][] = [
                'nama'   => $baris['nama_alat'],
                'jumlah' => (int) $baris['jumlah'],
            ];
        }
    }

    $hasil->free();
} catch (mysqli_sql_exception $exception) {
    error_log('CAMPORA daftar paket: ' . $exception->getMessage());
    $gagalMemuat = true;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Paket Sewa | CAMPORA</title>

    <style>
        body.campora-admin-layout {
            background: #f6efe8;
            color: #152232;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .halaman-paket,
        .halaman-paket * {
            box-sizing: border-box;
        }

        .halaman-paket {
            width: 100%;
            min-width: 0;
            max-width: 1580px;
            margin: 0 auto;
            padding: clamp(22px, 4vw, 64px);
            padding-bottom: calc(90px + env(safe-area-inset-bottom));
        }

        .paket-header,
        .paket-aksi {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
        }

        .paket-header {
            justify-content: space-between;
            gap: 16px;
            margin-bottom: 24px;
        }

        .paket-header h1 {
            margin: 0;
            font-size: clamp(32px, 4vw, 48px);
            line-height: 1.15;
            letter-spacing: -.04em;
        }

        .paket-header p,
        .paket-deskripsi {
            margin: 6px 0 0;
            color: #655852;
        }

        .paket-deskripsi {
            max-width: 32ch;
            font-size: .9em;
            overflow-wrap: anywhere;
        }

        .paket-panel {
            overflow: hidden;
            background: #fffaf5;
            border: 1px solid #e1cdbf;
            border-radius: 20px;
        }

        .paket-filter {
            display: grid;
            grid-template-columns: minmax(0, 2fr) minmax(150px, 1fr);
            gap: 16px;
            padding: 20px 24px;
        }

        .paket-field {
            display: grid;
            gap: 7px;
        }

        .paket-field label {
            font-weight: 700;
        }

        .paket-field input,
        .paket-field select {
            width: 100%;
            min-height: 44px;
            padding: 10px 12px;
            border: 1px solid #cbb5a6;
            border-radius: 12px;
            background: #fffdf9;
            color: inherit;
            font: inherit;
        }

        .paket-wrap {
            overflow-x: auto;
        }

        .paket-tabel {
            width: 100%;
            min-width: 880px;
            border-collapse: collapse;
        }

        .paket-tabel th,
        .paket-tabel td {
            padding: 15px 16px;
            text-align: left;
            vertical-align: middle;
        }

        .paket-tabel thead th {
            background: #f2e6da;
            color: #4e4141;
            font-size: 14px;
        }

        .paket-tabel tbody tr + tr {
            border-top: 1px solid #eadbd0;
        }

        .paket-isi {
            margin: 0;
            padding-left: 18px;
        }

        .paket-isi li + li {
            margin-top: 4px;
        }

        .paket-tarif {
            white-space: nowrap;
        }

        .paket-status {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 16px;
            background: #eee5df;
            color: #604d44;
            font-size: 13px;
            font-weight: 700;
        }

        .paket-status.aktif,
        .paket-pesan {
            background: #e2efe7;
            color: #245744;
        }

        .paket-aksi form {
            margin: 0;
        }

        .paket-tombol {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 40px;
            padding: 8px 14px;
            border: 1px solid transparent;
            border-radius: 999px;
            background: #f2e5dc;
            color: #812c54;
            font: inherit;
            font-size: 14px;
            font-weight: 700;
            text-decoration: none;
            white-space: nowrap;
            cursor: pointer;
        }

        .paket-tambah {
            padding: 10px 18px;
            background: #ff84ac;
            color: #152232;
        }

        .paket-ubah-status,
        .paket-hapus {
            border-color: #d7a9ba;
            background: #fffaf5;
        }

        .paket-hapus {
            width: 40px;
            padding: 8px;
            color: #982849;
        }

        .paket-tombol:disabled {
            opacity: .6;
            cursor: default;
        }

        .halaman-paket :focus-visible {
            outline: 2px solid #842e59;
            outline-offset: 2px;
        }

        .paket-pesan,
        .paket-error,
        .paket-kosong {
            margin: 0;
            padding: 18px 22px;
        }

        .paket-error {
            background: #ffe6e8;
            color: #812b40;
        }

        .paket-notifikasi {
            border-radius: 14px;
            margin-bottom: 16px;
        }

        .paket-kosong {
            color: #655852;
            text-align: center;
        }

        @media (max-width: 760px) {
            .halaman-paket {
                padding: 22px 16px calc(80px + env(safe-area-inset-bottom));
            }

            .paket-filter {
                grid-template-columns: 1fr;
                padding: 16px;
            }
        }
    </style>
</head>

<body class="campora-admin-layout">
    <?php require $root . '/includes/admin/sidebar.php'; ?>

    <main class="halaman-paket">
        <header class="paket-header">
            <div>
                <h1>Paket sewa</h1>
                <?php if (!$gagalMemuat): ?>
                    <p>
                        <?= count($daftarPaket) ?> paket · <?= $totalAktif ?> aktif ·
                        <?= count($daftarPaket) - $totalAktif ?> nonaktif
                    </p>
                <?php endif; ?>
            </div>

            <?php if ($tambahTersedia): ?>
                <a class="paket-tombol paket-tambah" href="tambah.php">+ Tambah paket</a>
            <?php else: ?>
                <button type="button" class="paket-tombol paket-tambah" disabled>
                    + Tambah paket
                </button>
            <?php endif; ?>
        </header>

        <?php if ($pesan !== ''): ?>
            <p class="paket-pesan paket-notifikasi" role="status"><?= teksPaket($pesan) ?></p>
        <?php endif; ?>

        <?php if ($error !== ''): ?>
            <p class="paket-error paket-notifikasi" role="alert"><?= teksPaket($error) ?></p>
        <?php endif; ?>

        <?php if ($terhalang): ?>
            <p class="paket-error paket-notifikasi" role="alert" id="hapus-terhalang"
               data-id="<?= (int) $terhalang['id'] ?>">
                <?= teksPaket($terhalang['pesan']) ?>
            </p>
        <?php endif; ?>

        <section class="paket-panel" aria-label="Daftar paket sewa">
            <?php if ($gagalMemuat): ?>
                <p class="paket-error" role="alert">Data paket gagal dimuat. Silakan muat ulang halaman.</p>
            <?php elseif (!$daftarPaket): ?>
                <p class="paket-kosong">Belum ada paket sewa.</p>
            <?php else: ?>
                <div class="paket-filter">
                    <div class="paket-field">
                        <label for="cari-paket">Cari paket</label>
                        <input type="search" id="cari-paket" autocomplete="off"
                               placeholder="Nama paket atau alat di dalamnya" aria-controls="tabel-paket">
                    </div>

                    <div class="paket-field">
                        <label for="filter-status-paket">Status paket</label>
                        <select id="filter-status-paket" aria-controls="tabel-paket">
                            <option value="">Semua status</option>
                            <option value="aktif">Aktif</option>
                            <option value="nonaktif">Nonaktif</option>
                        </select>
                    </div>
                </div>

                <div class="paket-wrap" role="region" aria-label="Tabel paket sewa" tabindex="0">
                    <table class="paket-tabel" id="tabel-paket">
                        <thead>
                            <tr>
                                <th scope="col">Nama paket</th>
                                <th scope="col">Isi paket</th>
                                <th scope="col">Tarif per hari</th>
                                <th scope="col">Status</th>
                                <th scope="col">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($daftarPaket as $id => $paket): ?>
                                <?php
                                $status = $paket['aktif'] ? 'aktif' : 'nonaktif';
                                $tujuan = $paket['aktif'] ? 'nonaktif' : 'aktif';
                                $aksiStatus = $paket['aktif'] ? 'Nonaktifkan' : 'Aktifkan kembali';
                                $namaAlat = array_column($paket['isi'], 'nama');
                                $teksCari = $paket['nama'] . ' ' . implode(' ', $namaAlat);
                                ?>
                                <tr data-status="<?= $status ?>" data-cari="<?= teksPaket($teksCari) ?>">
                                    <td>
                                        <strong><?= teksPaket($paket['nama']) ?></strong>
                                        <?php if ($paket['deskripsi'] !== ''): ?>
                                            <p class="paket-deskripsi"><?= teksPaket($paket['deskripsi']) ?></p>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <?php if ($paket['isi']): ?>
                                            <ul class="paket-isi">
                                                <?php foreach ($paket['isi'] as $item): ?>
                                                    <li><?= teksPaket($item['nama']) ?> × <?= $item['jumlah'] ?></li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php else: ?>
                                            Belum ada alat
                                        <?php endif; ?>
                                    </td>

                                    <td class="paket-tarif">
                                        Rp<?= number_format((float) $paket['tarif'], 0, ',', '.') ?>
                                    </td>

                                    <td>
                                        <span class="paket-status <?= $status ?>">
                                            <?= $paket['aktif'] ? 'Aktif' : 'Nonaktif' ?>
                                        </span>
                                    </td>

                                    <td>
                                        <div class="paket-aksi">
                                            <?php if ($editTersedia): ?>
                                                <a class="paket-tombol" href="edit.php?id=<?= $id ?>"
                                                   aria-label="Edit <?= teksPaket($paket['nama']) ?>">Edit</a>
                                            <?php else: ?>
                                                <button type="button" class="paket-tombol" disabled>Edit</button>
                                            <?php endif; ?>

                                            <form id="status-paket-<?= $id ?>" method="post" action="proses_status.php">
                                                <input type="hidden" name="id_paket" value="<?= $id ?>">
                                                <input type="hidden" name="status_tujuan" value="<?= $tujuan ?>">
                                                <input type="hidden" name="token" value="<?= teksPaket($token) ?>">

                                                <button type="submit" class="paket-tombol paket-ubah-status"
                                                        aria-label="<?= $aksiStatus ?> <?= teksPaket($paket['nama']) ?>"
                                                        <?= $statusTersedia ? '' : 'disabled' ?>>
                                                    <?= $aksiStatus ?>
                                                </button>
                                            </form>

                                            <form method="post" action="hapus.php" class="form-hapus-paket"
                                                  data-nama="<?= teksPaket($paket['nama']) ?>"
                                                  data-tersedia="<?= $hapusTersedia ? '1' : '0' ?>">
                                                <input type="hidden" name="id_paket" value="<?= $id ?>">
                                                <input type="hidden" name="token" value="<?= teksPaket($token) ?>">

                                                <button type="submit" class="paket-tombol paket-hapus"
                                                        aria-label="Hapus <?= teksPaket($paket['nama']) ?>"
                                                        title="Hapus paket" disabled>
                                                    <svg width="18" height="18" viewBox="0 0 24 24"
                                                         fill="none" stroke="currentColor" stroke-width="2"
                                                         stroke-linecap="round" stroke-linejoin="round"
                                                         aria-hidden="true">
                                                        <path d="M3 6h18M9 6V3h6v3"/>
                                                        <path d="M5 6l1 15h12l1-15M10 10v7M14 10v7"/>
                                                    </svg>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <p id="paket-tidak-ditemukan" class="paket-kosong" role="status" hidden>
                    Tidak ada paket yang cocok dengan pencarian dan filter ini.
                </p>
            <?php endif; ?>
        </section>

        <?php require $root . '/includes/admin/footer.php'; ?>
    </main>

    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>
        (() => {
            const pencarian = document.getElementById('cari-paket');
            const filterStatus = document.getElementById('filter-status-paket');

            if (pencarian && filterStatus) {
                const barisPaket = document.querySelectorAll('#tabel-paket tbody tr');
                const pesanKosong = document.getElementById('paket-tidak-ditemukan');

                function saringPaket() {
                    const kata = pencarian.value.trim().toLocaleLowerCase('id');
                    let jumlahTampil = 0;

                    for (const baris of barisPaket) {
                        const isi = baris.dataset.cari.toLocaleLowerCase('id');
                        const cocok = isi.includes(kata)
                            && (!filterStatus.value || baris.dataset.status === filterStatus.value);

                        baris.hidden = !cocok;
                        if (cocok) jumlahTampil++;
                    }

                    pesanKosong.hidden = jumlahTampil > 0;
                }

                pencarian.addEventListener('input', saringPaket);
                filterStatus.addEventListener('change', saringPaket);
                saringPaket();
            }

            for (const form of document.querySelectorAll('.form-hapus-paket')) {
                if (form.dataset.tersedia !== '1') continue;

                const tombol = form.querySelector('button');

                form.addEventListener('submit', async (event) => {
                    event.preventDefault();

                    const judul = `Hapus ${form.dataset.nama}?`;
                    const keterangan = 'Paket dan daftar isinya akan dihapus permanen. '
                        + 'Alat serta unit fisiknya tetap tersimpan di inventaris.';

                    let setuju;

                    if (window.Swal) {
                        const hasil = await Swal.fire({
                            icon: 'warning',
                            titleText: judul,
                            text: keterangan,
                            showCancelButton: true,
                            confirmButtonText: 'Ya, hapus paket',
                            cancelButtonText: 'Batal',
                            confirmButtonColor: '#a42449',
                            focusCancel: true
                        });
                        setuju = hasil.isConfirmed;
                    } else {
                        setuju = window.confirm(`${judul}\n\n${keterangan}`);
                    }

                    if (setuju) {
                        tombol.disabled = true;
                        form.submit();
                    }
                });

                tombol.disabled = false;
            }

            const peringatan = document.getElementById('hapus-terhalang');
            if (!peringatan) return;

            const formStatus = document.getElementById(`status-paket-${peringatan.dataset.id}`);
            const bisaNonaktif = formStatus
                && formStatus.elements.namedItem('status_tujuan').value === 'nonaktif'
                && !formStatus.querySelector('button').disabled;

            const pesan = peringatan.textContent.trim();

            if (window.Swal) {
                Swal.fire({
                    icon: 'info',
                    titleText: 'Paket tidak bisa dihapus',
                    text: pesan,
                    showCancelButton: Boolean(bisaNonaktif),
                    confirmButtonText: bisaNonaktif ? 'Nonaktifkan saja' : 'Mengerti',
                    cancelButtonText: 'Batal',
                    confirmButtonColor: '#783456',
                    focusCancel: Boolean(bisaNonaktif)
                }).then((hasil) => {
                    if (hasil.isConfirmed && bisaNonaktif) {
                        formStatus.requestSubmit();
                    }
                });
            } else if (bisaNonaktif && window.confirm(`${pesan}\n\nNonaktifkan paket ini?`)) {
                formStatus.requestSubmit();
            }
        })();
    </script>
</body>
</html>